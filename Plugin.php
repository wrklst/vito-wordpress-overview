<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterSiteFeature;
use App\Plugins\RegisterSiteFeatureAction;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Http\Controllers\OverviewController;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\ServerFeatures\OpenOverview as OpenOverviewForServer;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\SiteFeatures\CheckNow;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\SiteFeatures\OpenOverview as OpenOverviewForSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Support\FeatureDescriptions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

class Plugin extends AbstractPlugin
{
    public const string VIEW_NAMESPACE = 'vito-wordpress-overview';

    public const string FEATURE = 'wordpress-overview';

    /** Vito from 4.4 on. */
    private const string NAVIGATION_ITEM = 'App\Plugins\RegisterNavigationItem';

    /**
     * The site types that can hold a WordPress installation. Whether one does is found out on the server.
     *
     * @var list<string>
     */
    public const array SITE_TYPES = ['wordpress', 'php-blank', 'php'];

    protected string $name = 'WordPress Overview';

    protected string $description = 'See across all servers which WordPress sites have outdated core, plugins or themes.';

    public function boot(): void
    {
        config(['wordpress-overview' => array_replace(require __DIR__.'/config.php', config('wordpress-overview', []))]);

        RegisterViews::make(self::VIEW_NAMESPACE)->path(__DIR__.'/resources/views')->register();
        RegisterCommand::make(CheckCommand::class)->register();

        $this->registerRoutes();
        $this->registerNavigation();
        $this->registerFeatures();
        $this->registerSchedule();

        // Show the current status in the description line of the feature, see FeatureDescriptions.
        Event::listen(RouteMatched::class, static fn (RouteMatched $event) => FeatureDescriptions::apply($event->route));
    }

    public function install(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function enable(): void
    {
        app(SchemaManager::class)->ensureInstalled();
    }

    public function uninstall(): void
    {
        app(SchemaManager::class)->uninstall();
    }

    /**
     * Whether Vito lists plugin entries in its own navigation (from 4.4 on). Up to 4.3 the navigation script adds the
     * entry itself.
     */
    public static function hasNativeNavigation(): bool
    {
        return class_exists(self::NAVIGATION_ITEM);
    }

    /**
     * The entry "WordPress" in Vito's main navigation, after "Sites". It leads to the overview's own page; the
     * navigation script adds the number of sites with updates and opens the overview inside Vito's layout instead.
     */
    private function registerNavigation(): void
    {
        if (! self::hasNativeNavigation() || ! config('wordpress-overview.vito_navigation', true)) {
            return;
        }

        $item = self::NAVIGATION_ITEM;

        // Vito starts its plugins anew with an empty list, but a plugin that is started twice must not fail.
        if (! array_key_exists(self::FEATURE, $item::get())) {
            $item::make(self::FEATURE)->label('WordPress')->url('/'.Urls::PREFIX)->icon('newspaper')->order(160)->register();
        }
    }

    private function registerRoutes(): void
    {
        Route::middleware(['web', 'auth', 'has-project'])
            ->prefix(Urls::PREFIX)
            ->name('wordpress-overview.')
            ->group(function (): void {
                Route::get('/', [OverviewController::class, 'index'])->name('index');
                Route::get('/summary', [OverviewController::class, 'summary'])->name('summary');
                Route::post('/check', [OverviewController::class, 'checkAll'])->name('check-all');
                Route::post('/sites/{site}/check', [OverviewController::class, 'check'])->name('check');
                Route::post('/update', [OverviewController::class, 'updateAll'])->name('update-all');
                Route::post('/sites/{site}/update', [OverviewController::class, 'update'])->name('update');
                Route::post('/sites/{site}/bulk', [OverviewController::class, 'bulk'])->name('bulk');
                Route::post('/sites/{site}/images', [OverviewController::class, 'images'])->name('images');
                Route::post('/images', [OverviewController::class, 'imagesAll'])->name('images-all');
                Route::post('/sites/{site}/lost-images', [OverviewController::class, 'lostImages'])->name('lost-images');
                Route::post('/lost-images', [OverviewController::class, 'lostImagesAll'])->name('lost-images-all');
            });

        // The navigation script is also loaded on the sign-in page (see InjectNavigation), so it is served without
        // a session. It is the same file as in the public repository.
        Route::middleware(['web'])
            ->get(Urls::PREFIX.'/assets/{stamp}/{file}', [OverviewController::class, 'asset'])
            ->where(['stamp' => '[a-f0-9]{10}', 'file' => '[a-z-]+\.js'])
            ->name('wordpress-overview.asset');

        app('router')->pushMiddlewareToGroup('web', InjectNavigation::class);

        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    /**
     * Vito refuses a feature that is registered twice, and it switches a plugin off whose start fails. The features
     * are already there when the configuration was cached while the plugin was running, so each is added only
     * where it is missing.
     */
    private function registerFeatures(): void
    {
        if (config('server.features.'.self::FEATURE) === null) {
            RegisterServerFeature::make(self::FEATURE)
                ->label('WordPress Overview')
                ->description('See which WordPress sites have outdated core, plugins or themes')
                ->register();

            RegisterServerFeatureAction::make(self::FEATURE, 'open')
                ->label('Status')
                ->handler(OpenOverviewForServer::class)
                ->register();
        }

        foreach (self::SITE_TYPES as $type) {
            if (config('site.types.'.$type.'.features.'.self::FEATURE) !== null) {
                continue;
            }

            RegisterSiteFeature::make($type, self::FEATURE)
                ->label('WordPress Overview')
                ->description('Core, plugin and theme versions of this site, if it runs WordPress')
                ->register();

            RegisterSiteFeatureAction::make($type, self::FEATURE, 'check')
                ->label('Check now')
                ->handler(CheckNow::class)
                ->register();

            RegisterSiteFeatureAction::make($type, self::FEATURE, 'open')
                ->label('Status')
                ->handler(OpenOverviewForSite::class)
                ->register();
        }
    }

    /**
     * Check every site regularly, every hour unless configured otherwise, so the overview is current without
     * anyone asking for it.
     */
    private function registerSchedule(): void
    {
        $register = static function (Schedule $schedule): void {
            $minutes = max(5, (int) config('wordpress-overview.check_interval_minutes', 60));

            // Seven minutes past, to stay clear of the jobs Vito itself starts on the hour.
            $expression = $minutes >= 60 ? '7 */'.max(1, intdiv($minutes, 60)).' * * *' : "*/{$minutes} * * * *";

            $schedule->command('wordpress-overview:check')->cron($expression)->withoutOverlapping();
        };

        app()->resolved(Schedule::class) ? $register(app(Schedule::class)) : app()->afterResolving(Schedule::class, $register);
    }
}
