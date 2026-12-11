<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Console;

use App\Enums\ServerStatus;
use App\Enums\SiteStatus;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\InspectSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Plugin;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

class CheckCommand extends Command
{
    protected $signature = 'wordpress-overview:check {--site= : Only check the site with this ID}';

    protected $description = 'Queue a check of the WordPress versions of all sites (runs every hour by default)';

    public function handle(): int
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = self::checkableSites()->when($this->option('site'), fn (Builder $query, string $id) => $query->whereKey($id))->get();

        $sites->each(fn (Site $site) => InspectSiteJob::start($site));

        // Sites that were deleted in Vito leave the overview.
        WordpressSite::query()->whereNotIn('site_id', Site::query()->select('id'))->delete();

        $this->info("Queued the check of {$sites->count()} sites.");

        return self::SUCCESS;
    }

    /**
     * The sites that can be asked: of a type that can hold WordPress, installed, on a server that is reachable.
     *
     * @return Builder<Site>
     */
    public static function checkableSites(): Builder
    {
        return Site::query()
            ->whereIn('type', Plugin::SITE_TYPES)
            ->where('status', SiteStatus::READY)
            ->whereHas('server', fn (Builder $query) => $query->where('status', ServerStatus::READY));
    }
}
