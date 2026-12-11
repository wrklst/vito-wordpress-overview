<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Support;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Models\Server;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Throwable;

/**
 * The status shown inside Vito's own feature dialogs, so the versions of a site or the sites of a server can be
 * read without leaving the page.
 *
 * Vito asks for these forms on every page and API call that lists servers or sites. They must therefore never
 * fail and never be slow: one query, and any error ends in the plain link to the overview.
 */
class StatusForm
{
    public static function forSite(Site $site): DynamicForm
    {
        try {
            $record = WordpressSite::query()->where('site_id', $site->id)->first();

            return DynamicForm::make([self::field('status', ...self::describe($record)), self::link()]);
        } catch (Throwable) {
            return DynamicForm::make([self::link()]);
        }
    }

    public static function forServer(Server $server): DynamicForm
    {
        try {
            $records = WordpressSite::query()->where('server_id', $server->id)->with('site')->get()
                ->filter(fn (WordpressSite $record): bool => $record->isWordpress() && $record->site !== null)
                ->sortBy(fn (WordpressSite $record): string => $record->site->domain);

            if ($records->isEmpty()) {
                return DynamicForm::make([self::field('status', 'No WordPress sites found on this server yet', 'Sites are checked every hour. Open the overview to check now.', false), self::link()]);
            }

            // One entry per site, the ones with updates first, so everything is readable in the dialog.
            $fields = $records->sortByDesc(fn (WordpressSite $record): bool => $record->isOutdated())->take(40)
                ->map(fn (WordpressSite $record): DynamicField => self::field(
                    'site_'.$record->site_id,
                    $record->site->domain,
                    self::describe($record)[0].'. '.self::describe($record)[1],
                    $record->isOutdated(),
                ))->values()->all();

            return DynamicForm::make([...$fields, self::link()]);
        } catch (Throwable) {
            return DynamicForm::make([self::link()]);
        }
    }

    /**
     * One line on what is waiting for a site, such as "core 6.9, 3 plugins, 1 theme".
     */
    public static function summary(WordpressSite $record): string
    {
        return implode(', ', array_filter([
            $record->core_update_version ? "core {$record->core_update_version}" : null,
            $record->plugin_updates ? $record->plugin_updates.' '.($record->plugin_updates === 1 ? 'plugin' : 'plugins') : null,
            $record->theme_updates ? $record->theme_updates.' '.($record->theme_updates === 1 ? 'theme' : 'themes') : null,
        ])) ?: 'up to date';
    }

    /**
     * @return array{0: string, 1: ?string, 2: bool} Title, text and whether it is a warning.
     */
    private static function describe(?WordpressSite $record): array
    {
        if ($record === null || $record->status === WordpressSite::PENDING) {
            return ['Not checked yet', 'Use "Check now", or wait for the next hourly check.', false];
        }

        if ($record->status === WordpressSite::NOT_WORDPRESS) {
            return ['This site does not run WordPress', null, false];
        }

        if ($record->status === WordpressSite::FAILED) {
            return ['The site could not be checked', $record->error, true];
        }

        if (! $record->isWordpress()) {
            return ['The site is being checked', null, false];
        }

        $names = fn (string $kind): string => collect($record->outdated($kind))
            ->map(fn (array $item): string => ($item['title'] ?? $item['name']).' '.($item['version'] ?? '?').' → '.($item['update_version'] ?? '?'))
            ->implode(', ');

        $lines = array_filter([
            $record->core_update_version ? "Core update waiting: {$record->core_update_version}." : null,
            $record->plugin_updates ? 'Plugins: '.$names('plugins').'.' : null,
            $record->theme_updates ? 'Themes: '.$names('themes').'.' : null,
            'Checked '.($record->checked_at?->diffForHumans() ?? 'never').'.',
        ]);

        return [
            "WordPress {$record->wp_version} on PHP {$record->php_version}: ".($record->isOutdated() ? self::summary($record).' waiting' : 'up to date'),
            implode(' ', $lines),
            $record->isOutdated(),
        ];
    }

    private static function field(string $name, string $title, ?string $text, bool $warning): DynamicField
    {
        $field = DynamicField::make($name)->alert()->label($title)->description($text);

        return $warning ? $field->options(['type' => 'warning']) : $field;
    }

    private static function link(): DynamicField
    {
        return DynamicField::make('open_overview')
            ->alert()
            ->label('All WordPress sites')
            ->description('Versions and waiting updates of the WordPress sites on all your servers. ')
            ->link('Open overview', Urls::inVito());
    }
}
