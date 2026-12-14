<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Updater;

use App\Facades\Notifier;
use App\Models\Site;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use Throwable;

/**
 * Installs waiting updates of one site with WP-CLI, as the user of the site.
 *
 * Before anything is changed the database is saved on the server, and the site is asked for its front page before
 * and after: a site that answered and now fails is reported as a failed update. Nothing is rolled back by itself.
 */
class SiteUpdater
{
    public const string MARKER = '###wpo:';

    public function __construct(private readonly SiteInspector $inspector) {}

    /**
     * What of the wanted updates is actually waiting, according to the last check. Nothing else is ever passed to
     * the server.
     *
     * @param  'all'|'core'|'plugins'|'themes'|'plugin'|'theme'  $what
     * @return array{core: bool, plugins: list<string>, themes: list<string>}
     */
    public function plan(WordpressSite $record, string $what, ?string $name = null): array
    {
        $names = fn (string $kind): array => array_values(array_filter(
            array_map(fn (array $item): string => (string) ($item['name'] ?? ''), $record->outdated($kind)),
            // A name that starts with a dash would be read as an option by WP-CLI.
            fn (string $item): bool => preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $item) === 1,
        ));

        $only = fn (array $waiting): array => array_values(array_intersect($waiting, [(string) $name]));

        return [
            'core' => in_array($what, ['all', 'core'], true) && $record->core_update_version !== null,
            'plugins' => match ($what) {
                'all', 'plugins' => $names('plugins'),
                'plugin' => $only($names('plugins')),
                default => [],
            },
            'themes' => match ($what) {
                'all', 'themes' => $names('themes'),
                'theme' => $only($names('themes')),
                default => [],
            },
        ];
    }

    /**
     * @param  array{core: bool, plugins: list<string>, themes: list<string>}  $plan
     */
    public function isEmpty(array $plan): bool
    {
        return ! $plan['core'] && $plan['plugins'] === [] && $plan['themes'] === [];
    }

    /**
     * @param  array{core: bool, plugins: list<string>, themes: list<string>}  $plan
     */
    public function update(Site $site, array $plan): WordpressSite
    {
        $record = WordpressSite::query()->firstOrNew(['site_id' => $site->id]);
        $record->server_id = $site->server_id;

        try {
            // Unlike the checks, an update is written to the logs of the server: it changes the site.
            $output = $site->ssh()->exec($this->script($site, $plan), 'wordpress-update', $site->id, timeout: 840);
            [$ok, $log] = $this->parse($output);
        } catch (Throwable $exception) {
            [$ok, $log] = [false, 'The update could not be run: '.mb_substr($exception->getMessage(), 0, 500)];
        }

        $record->fill([
            'update_status' => $ok ? WordpressSite::UPDATE_DONE : WordpressSite::UPDATE_FAILED,
            'update_log' => mb_substr($log, 0, 4000),
            'update_finished_at' => now(),
        ])->save();

        if (! $ok) {
            rescue(fn () => Notifier::send($site, new GenericNotification("WordPress update failed on {$site->domain}: ".mb_substr($log, 0, 300))), report: false);
        }

        // What is waiting now is read again, so the overview shows the result and not the plan.
        return $this->inspector->inspect($site);
    }

    /**
     * @param  array{core: bool, plugins: list<string>, themes: list<string>}  $plan
     */
    public function script(Site $site, array $plan): string
    {
        $marker = self::MARKER;
        $backup = config('wordpress-overview.backup_before_update', true) ? '1' : '0';
        $keep = max(1, (int) config('wordpress-overview.backups_to_keep', 3));
        $label = escapeshellarg(preg_replace('/[^A-Za-z0-9.-]/', '-', $site->domain) ?: 'site');
        $list = fn (array $names): string => implode(' ', array_map('escapeshellarg', $names));

        $steps = [];

        if ($plan['plugins'] !== []) {
            $steps[] = "step plugins plugin update {$list($plan['plugins'])}";
        }

        if ($plan['themes'] !== []) {
            $steps[] = "step themes theme update {$list($plan['themes'])}";
        }

        if ($plan['core']) {
            // Core last, and its database changes right after it.
            $steps[] = 'step core core update';
            $steps[] = 'step core-database core update-db';
        }

        $steps = implode("\n", $steps);

        return <<<BASH
        {$this->inspector->locateWpCli($site)}

        # With plugins and themes loaded, as in the dashboard: commercial plugins announce their updates only then.
        # A site that does not start that way is updated without them.
        MODE=""
        "\$PHP_BIN" "\$WP" --no-color option get siteurl >/dev/null 2>&1 || MODE="--skip-plugins --skip-themes"
        wpu() { "\$PHP_BIN" "\$WP" \$MODE --no-color "\$@" 2>&1; }

        URL=\$(wpu option get home | tail -n 1)
        answer() { curl -s -o /dev/null -m 30 -L -w '%{http_code}' "\$URL" 2>/dev/null || true; }
        BEFORE=\$(answer)

        if [ "{$backup}" = "1" ]; then
            DIR="\$HOME/.vito-wordpress-overview/backups"
            mkdir -p "\$DIR" && chmod 700 "\$HOME/.vito-wordpress-overview" "\$DIR"
            FILE="\$DIR/"{$label}"-\$(date +%Y%m%d-%H%M%S).sql.gz"
            echo "{$marker}backup"
            ( set -o pipefail; umask 077; "\$PHP_BIN" "\$WP" --skip-plugins --skip-themes --no-color db export - 2>/dev/null | gzip > "\$FILE" )
            if [ \$? -ne 0 ] || [ "\$(wc -c < "\$FILE" 2>/dev/null || echo 0)" -lt 200 ]; then
                rm -f "\$FILE"
                echo "The database could not be saved, so nothing was updated."
                echo "{$marker}failed"
                echo "{$marker}end"
                exit 0
            fi
            echo "\$FILE"
            ls -1t "\$DIR"/{$label}-*.sql.gz 2>/dev/null | tail -n +\$(({$keep} + 1)) | xargs -r rm -f
        fi

        FAILED=0
        step() {
            name="\$1"; shift
            echo "{$marker}step:\$name"
            wpu "\$@" || { FAILED=1; echo "{$marker}step-failed:\$name"; }
        }

        {$steps}

        # Caches hold pages and objects of the old versions.
        wpu cache flush >/dev/null 2>&1 || true
        [ -d "\$HOME/cache-purge" ] && echo ALL >> "\$HOME/cache-purge/queue"

        AFTER=\$(answer)
        echo
        echo "{$marker}http:\$BEFORE:\$AFTER"
        [ "\$FAILED" = "1" ] && echo "{$marker}failed"
        echo "{$marker}end"
        BASH;
    }

    /**
     * Whether the update went through, and what to show about it.
     *
     * @return array{0: bool, 1: string}
     */
    public function parse(string $output): array
    {
        $output = str_replace(self::MARKER, "\n".self::MARKER, $output);
        $lines = [];
        $failed = false;
        $ended = false;
        $answers = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = rtrim($line);

            if (! str_starts_with($line, self::MARKER)) {
                // WP-CLI narrates every download; what counts are its tables, results and errors.
                if (trim($line) !== '' && preg_match('/^(Downloading |Unpacking |Installing the latest|Removing the old version|Enabling Maintenance|Disabling Maintenance|Cleaning up files|No old files were removed|Using cached file)/', $line) !== 1) {
                    $lines[] = $line;
                }

                continue;
            }

            $flag = substr($line, strlen(self::MARKER));

            match (true) {
                $flag === 'end' => $ended = true,
                $flag === 'failed' => $failed = true,
                $flag === 'backup' => $lines[] = 'Database saved on the server before the update:',
                str_starts_with($flag, 'step-failed:') => $lines[] = '✗ '.substr($flag, 12).' failed.',
                str_starts_with($flag, 'step:') => $lines[] = '— '.substr($flag, 5),
                str_starts_with($flag, 'http:') => $answers = explode(':', substr($flag, 5)) + [1 => ''],
                default => null,
            };
        }

        foreach (['missing' => 'The directory of the site does not exist on the server.', 'not_wordpress' => 'The site does not run WordPress.', 'no_wp_cli' => 'WP-CLI is not installed and could not be downloaded.'] as $flag => $message) {
            if (str_contains($output, self::MARKER.$flag)) {
                return [false, $message];
            }
        }

        if (! $ended) {
            $failed = true;
            $lines[] = 'The update did not run to its end.';
        }

        if ($answers !== null) {
            [$before, $after] = [(int) $answers[0], (int) $answers[1]];
            $works = fn (int $status): bool => $status >= 200 && $status < 500;

            if ($works($before) && ! $works($after)) {
                $failed = true;
                $lines[] = "The site answered with status {$before} before the update and with ".($after ?: 'nothing').' after it. It needs attention now.';
            } elseif ($works($after)) {
                $lines[] = "The site answers with status {$after}.";
            }
        }

        return [! $failed, implode("\n", $lines)];
    }
}
