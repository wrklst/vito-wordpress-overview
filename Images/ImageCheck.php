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
    /** At most this many images are listed and repaired at a time. */
    public const int LIMIT = 50;

    /**
     * PHP that prints the incomplete article images as JSON: {"checked": n, "count": n, "images": [{id, missing, post}]}.
     */
    public static function checkCode(): string
    {
        $limit = self::LIMIT;

        return <<<PHP
        global \$wpdb;
        \$sizes = wp_get_registered_image_subsizes();
        \$used = \$wpdb->get_results("SELECT meta_value AS id, MIN(post_id) AS post FROM {\$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value > 0 GROUP BY meta_value");
        \$found = []; \$checked = 0;
        foreach (\$used as \$row) {
            \$id = (int) \$row->id;
            \$type = (string) get_post_mime_type(\$id);
            if (get_post_type(\$id) !== 'attachment' || ! in_array(\$type, ['image/jpeg', 'image/png', 'image/webp', 'image/avif'], true)) continue;
            \$checked++;
            \$meta = wp_get_attachment_metadata(\$id);
            if (! is_array(\$meta) || empty(\$meta['width']) || empty(\$meta['height'])) { \$found[] = ['id' => \$id, 'missing' => ['all'], 'post' => (int) \$row->post]; continue; }
            \$missing = [];
            foreach (\$sizes as \$name => \$size) {
                if (isset(\$meta['sizes'][\$name])) continue;
                // Only a size the image is large enough for: WordPress does not make one it would have to enlarge.
                if (image_resize_dimensions((int) \$meta['width'], (int) \$meta['height'], (int) \$size['width'], (int) \$size['height'], (bool) \$size['crop'])) \$missing[] = \$name;
            }
            if (\$missing !== []) \$found[] = ['id' => \$id, 'missing' => \$missing, 'post' => (int) \$row->post];
        }
        echo wp_json_encode(['checked' => \$checked, 'count' => count(\$found), 'images' => array_slice(\$found, 0, {$limit})]);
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
     * Shell that runs a piece of PHP inside WordPress, after locateWpCli().
     */
    public static function run(string $code): string
    {
        return '"$PHP_BIN" "$WP" --skip-plugins --no-color eval "$(echo '.base64_encode($code).' | base64 -d)" 2>/dev/null';
    }

    /**
     * @return array{checked: int, count: int, images: list<array{id: int, missing: list<string>, post: int}>}|null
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

                return ['checked' => (int) $data['checked'], 'count' => (int) $data['count'], 'images' => $images];
            }
        }

        return null;
    }
}
