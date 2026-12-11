<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Support;

use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Plugin;
use Illuminate\Routing\Route;
use Throwable;

/**
 * Puts the current status into the description of the feature, the line Vito shows on the Features page of a
 * server or site, so it can be read there without opening anything.
 *
 * Vito keeps feature descriptions in its configuration, the same for every server. They are therefore replaced
 * per request, once it is known which server or site the request is about. This runs on every such request, so
 * it is one query, and any failure leaves the standard description in place.
 */
class FeatureDescriptions
{
    public static function apply(Route $route): void
    {
        try {
            $serverId = self::id($route->parameter('server'));

            if ($serverId === null) {
                return;
            }

            $records = WordpressSite::query()->where('server_id', $serverId)->get();

            config(['server.features.'.Plugin::FEATURE.'.description' => self::forServer($records->all())]);

            $siteId = self::id($route->parameter('site'));
            $record = $siteId === null ? null : $records->firstWhere('site_id', $siteId);

            if ($siteId !== null) {
                foreach (Plugin::SITE_TYPES as $type) {
                    config(["site.types.{$type}.features.".Plugin::FEATURE.'.description' => self::forSite($record)]);
                }
            }
        } catch (Throwable) {
            // The standard description stays.
        }
    }

    /**
     * @param  array<int, WordpressSite>  $records
     */
    public static function forServer(array $records): string
    {
        $wordpress = array_filter($records, fn (WordpressSite $record): bool => $record->isWordpress());

        if ($wordpress === []) {
            return 'No WordPress sites found on this server yet. Sites are checked every hour.';
        }

        $outdated = array_filter($wordpress, fn (WordpressSite $record): bool => $record->isOutdated());
        $count = count($wordpress);
        $sites = $count === 1 ? 'WordPress site' : 'WordPress sites';
        $checked = collect($wordpress)->max('checked_at')?->diffForHumans() ?? 'never';

        if ($outdated === []) {
            return ($count === 1 ? "1 {$sites}, up to date" : "{$count} {$sites}, all up to date").". Checked {$checked}.";
        }

        $list = collect($outdated)->take(5)->map(fn (WordpressSite $record): string => self::domain($record).' ('.StatusForm::summary($record).')')->implode(', ');

        return count($outdated)." of {$count} {$sites} with updates waiting: {$list}".(count($outdated) > 5 ? ' and more' : '').". Checked {$checked}.";
    }

    public static function forSite(?WordpressSite $record): string
    {
        if ($record === null || $record->status === WordpressSite::PENDING) {
            return 'Not checked yet. Sites are checked every hour; use "Check now" to check right away.';
        }

        if ($record->status === WordpressSite::NOT_WORDPRESS) {
            return 'This site does not run WordPress.';
        }

        if ($record->status === WordpressSite::FAILED) {
            return 'Could not be checked: '.$record->error;
        }

        if (! $record->isWordpress()) {
            return 'Being checked…';
        }

        $waiting = $record->isOutdated() ? 'Updates waiting: '.implode(', ', $record->waiting()).'.' : 'Up to date.';

        return "WordPress {$record->wp_version} on PHP {$record->php_version}. {$waiting} Checked ".($record->checked_at?->diffForHumans() ?? 'never').'.';
    }

    private static function domain(WordpressSite $record): string
    {
        return Site::query()->whereKey($record->site_id)->value('domain') ?? "site #{$record->site_id}";
    }

    private static function id(mixed $parameter): ?int
    {
        $id = is_object($parameter) ? ($parameter->id ?? null) : $parameter;

        return is_numeric($id) ? (int) $id : null;
    }
}
