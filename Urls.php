<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview;

/**
 * The addresses of the plugin's pages.
 *
 * They are built from paths, never from route names: Vito caches its routes in production, and routes a plugin
 * adds afterwards cannot be found by name there. Resolving one by name would fail on every page that lists
 * servers or sites, because Vito asks every plugin action for its form.
 */
class Urls
{
    public const string PREFIX = 'wordpress-overview';

    /**
     * @param  array<string, mixed>  $query
     */
    public static function index(array $query = []): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return url('/'.self::PREFIX).($query === [] ? '' : '?'.http_build_query($query));
    }

    public static function checkAll(): string
    {
        return url('/'.self::PREFIX.'/check');
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function check(int $siteId, array $query = []): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return url('/'.self::PREFIX."/sites/{$siteId}/check").($query === [] ? '' : '?'.http_build_query($query));
    }

    public static function servers(): string
    {
        return url('/servers');
    }
}
