<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs;

use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Updater\SiteUpdater;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class UpdateSiteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * @param  array{core: bool, plugins: list<string>, themes: list<string>}  $plan
     */
    public function __construct(public readonly int $siteId, public readonly array $plan)
    {
        $this->onQueue('ssh');
    }

    /**
     * Mark a site as being updated and queue the update. A site that is being updated is not started again.
     *
     * @param  array{core: bool, plugins: list<string>, themes: list<string>}  $plan
     */
    public static function start(Site $site, array $plan): bool
    {
        $record = WordpressSite::query()->where('site_id', $site->id)->first();

        if ($record === null || $record->isUpdating()) {
            return false;
        }

        $record->update(['update_status' => WordpressSite::UPDATING, 'update_log' => null, 'update_started_at' => now()]);

        self::dispatch($site->id, $plan);

        return true;
    }

    public function handle(SiteUpdater $updater): void
    {
        $site = Site::query()->with('server')->find($this->siteId);

        if ($site === null) {
            WordpressSite::query()->where('site_id', $this->siteId)->delete();

            return;
        }

        $updater->update($site, $this->plan);
    }

    public function failed(): void
    {
        WordpressSite::query()->where('site_id', $this->siteId)->where('update_status', WordpressSite::UPDATING)
            ->update(['update_status' => WordpressSite::UPDATE_FAILED, 'update_log' => 'The update did not finish. See the logs of the server; the site may be partly updated.', 'update_finished_at' => now()]);
    }
}
