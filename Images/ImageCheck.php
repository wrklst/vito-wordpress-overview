<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Images;

/**
 * Article images whose sizes are incomplete, and their repair.
 *
 * A theme can register sizes of its own ("lg") and a site that serves its pages through another program (a headless
 * front end) often expects every one of them. An image whose sizes were cut off while it was processed, or a copy of
 * an image a translation plugin made before its sizes existed, then breaks the page it is put on.
 *
 * Both run PHP inside WordPress through WP-CLI, with the theme loaded, because it is the theme that registers the
 * sizes, and without plugins, so a broken plugin cannot break them.
 */
final class ImageCheck
{
    /** At most this many images are listed, and repaired in one round. */
    public const int LIMIT = 50;

    /**
     * Sizes WordPress itself adds only to offer larger files in srcset. A theme that asks for one it lacks gets the
     * whole image instead, and front ends read the sizes of their theme, so their absence breaks nothing.
     */
    public const array OPTIONAL_SIZES = ['1536x1536', '2048x2048'];

    /**
     * PHP that prints the incomplete article images as JSON:
     * {"checked": n, "count": n, "images": [{id, missing, post}], "lost": n, "lost_images": [{id, post}]}.
     * "images" are those whose missing sizes can be made; "lost_images" those whose file is gone, which no repair
     * can bring back.
     */
    public static function checkCode(): string
    {
        $limit = self::LIMIT;
        $optional = var_export(self::OPTIONAL_SIZES, true);

        return <<<PHP
        global \$wpdb;
        \$sizes = array_diff_key(wp_get_registered_image_subsizes(), array_flip({$optional}));
        \$used = \$wpdb->get_results("SELECT meta_value AS id, MIN(post_id) AS post FROM {\$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value > 0 GROUP BY meta_value");
        \$found = []; \$lost = []; \$checked = 0;
        foreach (\$used as \$row) {
            \$id = (int) \$row->id;
            \$type = (string) get_post_mime_type(\$id);
            if (get_post_type(\$id) !== 'attachment' || ! in_array(\$type, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)) continue;
            \$checked++;
            \$meta = wp_get_attachment_metadata(\$id);
            \$sizesKnown = is_array(\$meta) && ! empty(\$meta['width']) && ! empty(\$meta['height']);
            // The file the sizes are made from, and the file pages show. An image cut in the media library keeps the
            // measures of its original in the metadata; what can be made depends on the file it is now.
            \$original = wp_get_original_image_path(\$id); \$attached = get_attached_file(\$id);
            \$file = (\$attached && file_exists(\$attached)) ? \$attached : ((\$original && file_exists(\$original)) ? \$original : null);
            if (\$file === null) {
                if (! \$sizesKnown || array_diff_key(\$sizes, \$meta['sizes'] ?? []) !== []) \$lost[] = ['id' => \$id, 'post' => (int) \$row->post];
                continue;
            }
            if (! \$sizesKnown) { \$found[] = ['id' => \$id, 'missing' => ['all'], 'post' => (int) \$row->post]; continue; }
            \$measured = wp_getimagesize(\$file);
            [\$width, \$height] = \$measured ? [(int) \$measured[0], (int) \$measured[1]] : [(int) \$meta['width'], (int) \$meta['height']];
            \$width = min(\$width, (int) \$meta['width']); \$height = min(\$height, (int) \$meta['height']);
            \$missing = [];
            foreach (\$sizes as \$name => \$size) {
                if (isset(\$meta['sizes'][\$name])) continue;
                // Only a size the image is large enough for: WordPress does not make one it would have to enlarge.
                if (image_resize_dimensions(\$width, \$height, (int) \$size['width'], (int) \$size['height'], \$size['crop'])) \$missing[] = \$name;
            }
            if (\$missing !== []) \$found[] = ['id' => \$id, 'missing' => \$missing, 'post' => (int) \$row->post];
        }
        echo wp_json_encode(['checked' => \$checked, 'count' => count(\$found), 'images' => array_slice(\$found, 0, {$limit}), 'lost' => count(\$lost), 'lost_images' => array_slice(\$lost, 0, {$limit})]);
        PHP;
    }

    /**
     * PHP that makes the missing sizes of the given images, as the media library would, and prints one line each.
     *
     * @param  list<int>  $ids
     */
    public static function repairCode(array $ids): string
    {
        $list = implode(',', array_map('intval', array_slice($ids, 0, self::LIMIT)));

        return <<<PHP
        require_once ABSPATH . 'wp-admin/includes/image.php';
        foreach ([{$list}] as \$id) {
            \$file = wp_get_original_image_path(\$id);
            if (! \$file || ! file_exists(\$file)) { echo "{\$id}: the file of the image is missing\\n"; continue; }
            \$meta = wp_get_attachment_metadata(\$id);
            // Without what WordPress knows of the image every size is made anew; with it only the missing ones.
            \$result = (is_array(\$meta) && ! empty(\$meta['width'])) ? wp_update_image_subsizes(\$id) : wp_create_image_subsizes(\$file, \$id);
            echo is_wp_error(\$result) ? "{\$id}: " . \$result->get_error_message() . "\\n" : "{\$id}: " . count(\$result['sizes'] ?? []) . " sizes\\n";
        }
        PHP;
    }

    /**
     * PHP that deletes the given images whose file is gone from the media library, as the media library would, and
     * prints one line each. The articles that showed one keep no article image (WordPress removes the reference).
     *
     * An image is only deleted when no file of it is on the server and its address answers 404 or 410: a plugin that
     * keeps the files elsewhere (S3, a CDN) is not loaded here, so a file missing on the server alone proves nothing.
     *
     * @param  list<int>  $ids
     */
    public static function deleteCode(array $ids): string
    {
        $list = implode(',', array_map('intval', array_slice($ids, 0, self::LIMIT)));

        return <<<PHP
        foreach ([{$list}] as \$id) {
            if (get_post_type(\$id) !== 'attachment') { echo "{\$id}: not an image of the media library, left alone\\n"; continue; }
            foreach (array_filter([wp_get_original_image_path(\$id), get_attached_file(\$id)]) as \$file) {
                if (file_exists(\$file)) { echo "{\$id}: its file is there, left alone\\n"; continue 2; }
            }
            \$url = (string) wp_get_attachment_url(\$id);
            \$response = \$url === '' ? null : wp_remote_head(\$url, ['timeout' => 15, 'redirection' => 3]);
            \$status = (\$response === null || is_wp_error(\$response)) ? 0 : (int) wp_remote_retrieve_response_code(\$response);
            if (! in_array(\$status, [404, 410], true)) { echo "{\$id}: its address answers " . (\$status ?: 'nothing') . ", so the image may be kept elsewhere; left alone\\n"; continue; }
            \$articles = get_posts(['post_type' => 'any', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'meta_key' => '_thumbnail_id', 'meta_value' => \$id, 'suppress_filters' => true]);
            echo wp_delete_attachment(\$id, true) ? "{\$id}: deleted; " . (\$articles === [] ? 'no article showed it' : 'articles without article image now: ' . implode(', ', \$articles)) . "\\n" : "{\$id}: WordPress did not delete it\\n";
        }
        PHP;
    }

    /**
     * Shell that runs a piece of PHP inside WordPress, after locateWpCli().
     */
    public static function run(string $code): string
    {
        $eval = 'eval "$(echo '.base64_encode($code).' | base64 -d)"';

        // A theme built on a plugin (Sage needs Acorn) does not load without it: then once more with the plugins.
        // Vito runs every command with "set -e", so a failure must not end the script either way.
        return '{ "$PHP_BIN" "$WP" --skip-plugins --no-color '.$eval.' 2>/dev/null || "$PHP_BIN" "$WP" --no-color '.$eval.' 2>/dev/null || true; }';
    }

    /**
     * @return array{checked: int, count: int, images: list<array{id: int, missing: list<string>, post: int}>, lost: int, lost_images: list<array{id: int, post: int}>}|null
     */
    public static function parse(string $section): ?array
    {
        foreach (preg_split('/\R/', $section) ?: [] as $line) {
            $data = json_decode(trim($line), true);

            if (is_array($data) && isset($data['checked'], $data['count'], $data['images']) && is_array($data['images'])) {
                $images = [];

                foreach (array_slice($data['images'], 0, self::LIMIT) as $image) {
                    if (is_array($image) && is_numeric($image['id'] ?? null)) {
                        $images[] = [
                            'id' => (int) $image['id'],
                            'missing' => array_values(array_filter(array_map('strval', (array) ($image['missing'] ?? [])), fn (string $name): bool => preg_match('/\A[\w-]{1,60}\z/', $name) === 1)),
                            'post' => (int) ($image['post'] ?? 0),
                        ];
                    }
                }

                $lost = [];

                foreach (array_slice(is_array($data['lost_images'] ?? null) ? $data['lost_images'] : [], 0, self::LIMIT) as $image) {
                    if (is_array($image) && is_numeric($image['id'] ?? null)) {
                        $lost[] = ['id' => (int) $image['id'], 'post' => (int) ($image['post'] ?? 0)];
                    }
                }

                return ['checked' => (int) $data['checked'], 'count' => (int) $data['count'], 'images' => $images, 'lost' => (int) ($data['lost'] ?? 0), 'lost_images' => $lost];
            }
        }

        return null;
    }
}
