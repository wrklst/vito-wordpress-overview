<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector;

use App\Facades\Notifier;
use App\Models\Site;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Images\ImageCheck;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Throwable;

/**
 * Asks a site on its server whether it runs WordPress and which versions of core, plugins and themes it has.
 *
 * It only reads; updates are installed by SiteUpdater. WP-CLI runs as the user of the site with plugins and themes not loaded, so a broken plugin
 * cannot break the check and no code of the site runs with more rights than the site itself has. Only the check of
 * the images loads the theme, which registers the sizes, and the plugins as well when the theme needs them.
 */
class SiteInspector
{
    private const string MARKER = '###wpo:';

    public function inspect(Site $site): WordpressSite
    {
        $record = WordpressSite::query()->firstOrNew(['site_id' => $site->id]);
        $record->server_id = $site->server_id;
        $wasChecked = $record->wp_version !== null;
        $before = $record->waiting();

        try {
            // No server log is written: with hourly checks of every site the logs would drown in them.
            $output = $site->ssh()->exec($this->script($site), timeout: 180);
            $record->fill($this->parse($output, $site));
        } catch (Throwable $exception) {
            $record->fill(['status' => WordpressSite::FAILED, 'error' => mb_substr($exception->getMessage(), 0, 1000)]);
        }

        $record->checked_at = now();
        $record->save();

        $new = array_diff_key($record->waiting(), $before);

        if ($wasChecked && $new !== [] && $record->status === WordpressSite::CHECKED && config('wordpress-overview.notify_on_new_updates', true)) {
            rescue(fn () => Notifier::send($site, new GenericNotification(
                "WordPress updates waiting on {$site->domain}: ".implode(', ', $new).'. '.Urls::index(['show' => 'outdated']),
            )), report: false);
        }

        return $record;
    }

    /**
     * The shell script that collects everything in one SSH session.
     */
    public function script(Site $site): string
    {
        $marker = self::MARKER;
        $images = ImageCheck::run(ImageCheck::checkCode());

        return <<<BASH
        {$this->locateWpCli($site)}
        # Vito starts every command with "set -e": one question WP-CLI cannot answer must not end all the others.
        set +e
        wpo() { "\$PHP_BIN" "\$WP" --skip-plugins --skip-themes --no-color "\$@" 2>/dev/null; }

        echo "{$marker}core_version"; wpo core version
        echo "{$marker}core_updates"; wpo core check-update --format=json
        echo "{$marker}plugins"; wpo plugin list --fields=name,title,status,version,update,update_version,auto_update --format=json
        echo "{$marker}themes"; wpo theme list --fields=name,title,status,version,update,update_version,auto_update --format=json
        echo "{$marker}url"; wpo option get siteurl
        echo "{$marker}php"; "\$PHP_BIN" -r 'echo PHP_VERSION;'
        echo
        echo "{$marker}images"; {$images}
        echo
        echo "{$marker}end"
        BASH;
    }

    /**
     * The address WordPress gives for itself becomes a link in the overview, and whoever runs the site decides what
     * it says. Only an address of the web is taken: "javascript:…" as a link would run in Vito, with the rights
     * of whoever clicks it.
     */
    public static function webAddress(?string $url): ?string
    {
        $url = trim((string) $url);

        return strlen($url) <= 2000 && preg_match('#\Ahttps?://[^\s<>"\'`\\\\]+\z#i', $url) === 1 ? $url : null;
    }

    /**
     * The start of every script: go to the site, make sure it is WordPress, and find WP-CLI and the PHP of the site.
     */
    public function locateWpCli(Site $site): string
    {
        $directory = escapeshellarg($site->getWebDirectoryPath());
        $php = preg_match('/^\d+\.\d+$/', (string) $site->php_version) === 1 ? "/usr/bin/php{$site->php_version}" : '';
        $pharUrl = escapeshellarg((string) config('wordpress-overview.wp_cli_url'));
        $sumUrl = escapeshellarg(config('wordpress-overview.wp_cli_url').'.sha512');
        $marker = self::MARKER;

        return <<<BASH
        cd {$directory} 2>/dev/null || { echo "{$marker}missing"; exit 0; }
        if [ ! -f wp-config.php ] && [ ! -f ../wp-config.php ]; then echo "{$marker}not_wordpress"; exit 0; fi

        WP=\$(command -v wp || true)
        if [ -z "\$WP" ]; then
            WP="\$HOME/.vito-wordpress-overview/wp-cli.phar"
            if [ ! -s "\$WP" ]; then
                # Fetched once, into a directory of the site user alone, and only kept when it is the file its
                # publisher lists the checksum of: a download that was cut off or changed on the way is not run.
                mkdir -p "\$HOME/.vito-wordpress-overview" && chmod 700 "\$HOME/.vito-wordpress-overview"
                rm -f "\$WP.part"
                curl -fsSL --proto '=https' --tlsv1.2 -o "\$WP.part" {$pharUrl} || { rm -f "\$WP.part"; echo "{$marker}no_wp_cli"; exit 0; }
                WANT=\$(curl -fsSL --proto '=https' --tlsv1.2 {$sumUrl} 2>/dev/null | tr -d '[:space:]' | cut -c1-128)
                HAVE=\$( (sha512sum "\$WP.part" 2>/dev/null || shasum -a 512 "\$WP.part") | cut -d' ' -f1)
                if [ \${#WANT} -ne 128 ] || [ "\$WANT" != "\$HAVE" ]; then rm -f "\$WP.part"; echo "{$marker}no_wp_cli"; exit 0; fi
                chmod 600 "\$WP.part" && mv "\$WP.part" "\$WP"
            fi
        fi

        PHP_BIN="{$php}"; [ -x "\$PHP_BIN" ] || PHP_BIN=\$(command -v php)
        BASH;
    }

    /**
     * Turn the output of the script into the attributes of the overview record.
     *
     * @return array<string, mixed>
     */
    public function parse(string $output, Site $site): array
    {
        $sections = $this->sections($output);

        $none = ['wp_version' => null, 'core_update_version' => null, 'core_update_type' => null, 'plugins' => null, 'themes' => null, 'plugin_updates' => 0, 'theme_updates' => 0, 'error' => null];

        foreach (['missing' => 'The directory of the site does not exist on the server.', 'no_wp_cli' => 'WP-CLI is not installed and could not be downloaded.'] as $flag => $message) {
            if (array_key_exists($flag, $sections)) {
                return [...$none, 'status' => WordpressSite::FAILED, 'error' => $message];
            }
        }

        if (array_key_exists('not_wordpress', $sections)) {
            return [...$none, 'status' => WordpressSite::NOT_WORDPRESS];
        }

        $version = trim($sections['core_version'] ?? '');

        if (! array_key_exists('end', $sections) || preg_match('/^\d+(\.\d+)+/', $version) !== 1) {
            return [...$none, 'status' => WordpressSite::FAILED, 'error' => 'WP-CLI did not report a WordPress version. Is the installation complete and its database reachable?'];
        }

        $plugins = $this->json($sections['plugins'] ?? '');
        $themes = $this->json($sections['themes'] ?? '');
        $coreUpdate = $this->newestCoreUpdate($this->json($sections['core_updates'] ?? ''));
        $outdated = static fn (array $items): int => count(array_filter($items, fn (array $item): bool => ($item['update'] ?? '') === 'available'));

        return [
            'status' => WordpressSite::CHECKED,
            'wp_version' => $version,
            'core_update_version' => $coreUpdate['version'] ?? null,
            'core_update_type' => $coreUpdate['update_type'] ?? null,
            'php_version' => trim($sections['php'] ?? '') ?: ($site->php_version ?: null),
            'site_url' => self::webAddress(trim($sections['url'] ?? '')) ?? $site->getUrl(),
            'plugins' => $plugins,
            'themes' => $themes,
            'plugin_updates' => $outdated($plugins),
            'theme_updates' => $outdated($themes),
            // A theme that cannot be loaded without its plugins tells nothing about images; what was known stays.
            ...(($images = ImageCheck::parse($sections['images'] ?? '')) === null ? [] : ['images' => $images, 'images_checked_at' => now()]),
            'error' => null,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function sections(string $output): array
    {
        $sections = [];
        $current = null;

        // WP-CLI ends its JSON without a line break, so a marker can follow on the same line.
        $output = str_replace(self::MARKER, "\n".self::MARKER, $output);

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (str_starts_with($line, self::MARKER)) {
                $current = substr($line, strlen(self::MARKER));
                $sections[$current] = '';
            } elseif ($current !== null) {
                $sections[$current] .= $line."\n";
            }
        }

        return $sections;
    }

    /**
     * WP-CLI may print notices around its JSON, so the first line that is JSON is taken.
     *
     * @return list<array<string, mixed>>
     */
    private function json(string $section): array
    {
        foreach (preg_split('/\R/', $section) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && ($line[0] === '[' || $line[0] === '{')) {
                $decoded = json_decode($line, true);

                return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
            }
        }

        return [];
    }

    /**
     * @param  list<array<string, mixed>>  $updates
     * @return array<string, mixed>|null
     */
    private function newestCoreUpdate(array $updates): ?array
    {
        usort($updates, fn (array $a, array $b): int => version_compare((string) ($b['version'] ?? '0'), (string) ($a['version'] ?? '0')));

        return $updates[0] ?? null;
    }
}
