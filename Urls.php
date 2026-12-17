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

    /**
     * @param  array<string, mixed>  $query
     */
    public static function update(int $siteId, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/sites/{$siteId}/update"), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function updateAll(array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX.'/update'), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function bulk(int $siteId, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/sites/{$siteId}/bulk"), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private static function withQuery(string $url, array $query): string
    {
        $query = array_filter($query, fn (mixed $value): bool => $value !== null && $value !== '');

        return $url.($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function images(int $siteId, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/sites/{$siteId}/images"), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function imagesAll(array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX.'/images'), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function lostImages(int $siteId, array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX."/sites/{$siteId}/lost-images"), $query);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    public static function lostImagesAll(array $query = []): string
    {
        return self::withQuery(url('/'.self::PREFIX.'/lost-images'), $query);
    }

    /**
     * The overview inside Vito's layout, where the navigation script is switched on; its own page otherwise.
     */
    public static function inVito(): string
    {
        return config('wordpress-overview.vito_navigation', true) ? url('/servers?wordpress-overview=1') : self::index();
    }

    public static function summary(): string
    {
        return url('/'.self::PREFIX.'/summary');
    }

    /**
     * The address of a static file of the plugin. It carries a stamp of the file, so browsers fetch a new version
     * after an update and keep the current one otherwise.
     */
    public static function asset(string $file): string
    {
        $path = __DIR__.'/resources/assets/'.$file;

        return url('/'.self::PREFIX.'/assets/'.substr(md5((string) @filemtime($path).$file), 0, 10).'/'.$file);
    }

    /**
     * The page of a site in Vito.
     */
    public static function site(int $serverId, int $siteId): string
    {
        return url("/servers/{$serverId}/sites/{$siteId}");
    }

    public static function server(int $serverId): string
    {
        return url("/servers/{$serverId}");
    }

    public static function servers(): string
    {
        return url('/servers');
    }
}
