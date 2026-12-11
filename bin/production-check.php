<?php

// Run inside a VitoDeploy checkout whose routes and configuration are cached, as on a production instance:
// php artisan tinker --execute 'require "app/Vito/Plugins/Wrklst/VitoWordpressOverview/bin/production-check.php";'
//
// Routes added by a plugin are not part of Vito's route cache and cannot be found by name there. Version 0.1.0
// took an instance down that way, which the tests (they run without caches) could not see.

use App\Models\Server;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Plugin;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (! app()->routesAreCached() || ! app()->configurationIsCached()) {
    throw new RuntimeException('Routes and configuration have to be cached for this check.');
}

(new Plugin)->boot();

// Vito asks every action for its form on each page that lists servers or sites.
foreach (config('server.features.wordpress-overview.actions') as $action) {
    (new $action['handler'](new Server))->form()?->toArray();
}

foreach (config('site.types.php-blank.features.wordpress-overview.actions') as $action) {
    (new $action['handler'](new Site))->form()?->toArray();
}

// The sign-in page still renders, carries the navigation script, and the script is served.
$page = app(Kernel::class)->handle(Request::create('/login'));

if ($page->getStatusCode() !== 200 || ! str_contains((string) $page->getContent(), InjectNavigation::MARKER)) {
    throw new RuntimeException('The sign-in page answered '.$page->getStatusCode().' or lacks the navigation script.');
}

preg_match('/<script src="([^"]+navigation\.js)"/', (string) $page->getContent(), $match);

$script = app(Kernel::class)->handle(Request::create($match[1] ?? '/missing'));

if ($script->getStatusCode() !== 200) {
    throw new RuntimeException('The navigation script answered '.$script->getStatusCode().'.');
}

echo 'production-ok';
