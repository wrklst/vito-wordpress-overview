<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs;

use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Images\ImageCheck;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Makes the missing sizes of the article images the last check found. Runs like an update: the site shows as busy,
 * the result is its log, and the site is checked again afterwards.
 */
class RepairImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * @param  list<int>  $ids
     */
    public function __construct(public readonly int $siteId, public readonly array $ids)
    {
        $this->onQueue('ssh');
    }

    public static function start(Site $site): bool
    {
        $record = WordpressSite::query()->where('site_id', $site->id)->first();
        $ids = array_column($record->images['images'] ?? [], 'id');

        if ($record === null || $record->isUpdating() || $ids === []) {
            return false;
        }

        $record->update(['update_status' => WordpressSite::UPDATING, 'update_log' => null, 'update_started_at' => now()]);

        self::dispatch($site->id, array_map('intval', $ids));

        return true;
    }

    public function handle(SiteInspector $inspector): void
    {
        $site = Site::query()->with('server')->find($this->siteId);

        if ($site === null) {
            return;
        }

        try {
            // It changes files of the site, so it is written to the logs of the server.
            $output = $site->ssh()->exec($inspector->locateWpCli($site)."\n".ImageCheck::run(ImageCheck::repairCode($this->ids))."\necho\necho '###wpo:end'", 'wordpress-images', $site->id, timeout: 840);
            $lines = trim((string) preg_replace('/###wpo:\S+/', '', $output));
            [$ok, $log] = [str_contains($output, '###wpo:end') && $lines !== '', "Images repaired:\n".($lines ?: 'WordPress gave no answer.')];
        } catch (Throwable $exception) {
            [$ok, $log] = [false, 'The images could not be repaired: '.mb_substr($exception->getMessage(), 0, 500)];
        }

        WordpressSite::query()->where('site_id', $site->id)->update([
            'update_status' => $ok ? WordpressSite::UPDATE_DONE : WordpressSite::UPDATE_FAILED,
            'update_log' => mb_substr($log, 0, 4000),
            'update_finished_at' => now(),
        ]);

        $inspector->inspect($site);
    }

    public function failed(): void
    {
        WordpressSite::query()->where('site_id', $this->siteId)->where('update_status', WordpressSite::UPDATING)
            ->update(['update_status' => WordpressSite::UPDATE_FAILED, 'update_log' => 'Repairing the images did not finish. See the logs of the server.', 'update_finished_at' => now()]);
    }
}
