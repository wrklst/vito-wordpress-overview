<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs;

use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class InspectSiteJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly int $siteId)
    {
        $this->onQueue('ssh');
    }

    /**
     * Mark a site as being checked and queue the check.
     */
    public static function start(Site $site): void
    {
        WordpressSite::query()->updateOrCreate(
            ['site_id' => $site->id],
            ['server_id' => $site->server_id, 'status' => WordpressSite::CHECKING],
        );

        self::dispatch($site->id);
    }

    public function handle(SiteInspector $inspector): void
    {
        $site = Site::query()->with('server')->find($this->siteId);

        if ($site === null) {
            WordpressSite::query()->where('site_id', $this->siteId)->delete();

            return;
        }

        $inspector->inspect($site);
    }

    public function failed(): void
    {
        WordpressSite::query()->where('site_id', $this->siteId)->where('status', WordpressSite::CHECKING)
            ->update(['status' => WordpressSite::FAILED, 'error' => 'The check did not finish. See the server logs.', 'checked_at' => now()]);
    }
}
