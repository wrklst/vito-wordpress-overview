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
 *
 * A check lists at most ImageCheck::LIMIT images, so one round repairs that many. While a round leaves fewer images
 * incomplete than it found, the next round takes the next ones, until none is left or a round changed nothing.
 */
class RepairImagesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Rounds of ImageCheck::LIMIT images: a thousand images at most per press of the button. */
    public const int ROUNDS = 20;

    public int $tries = 1;

    public int $timeout = 900;

    /**
     * @param  list<int>  $ids
     */
    public function __construct(public readonly int $siteId, public readonly array $ids, public readonly int $round = 1)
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

        $before = (int) (WordpressSite::query()->where('site_id', $site->id)->first()?->images['count'] ?? 0);

        try {
            // It changes files of the site, so it is written to the logs of the server.
            $output = $site->ssh()->exec($inspector->locateWpCli($site)."\n".ImageCheck::run(ImageCheck::repairCode($this->ids))."\necho\necho '###wpo:end'", 'wordpress-images', $site->id, timeout: 840);
            $lines = trim((string) preg_replace('/###wpo:\S+/', '', $output));
            [$ok, $lines] = [str_contains($output, '###wpo:end') && $lines !== '', $lines ?: 'WordPress gave no answer.'];
        } catch (Throwable $exception) {
            [$ok, $lines] = [false, 'The images could not be repaired: '.mb_substr($exception->getMessage(), 0, 500)];
        }

        $previous = $this->round > 1 ? (string) WordpressSite::query()->where('site_id', $site->id)->value('update_log') : '';
        $log = trim($previous."\n\n".($this->round > 1 ? "Round {$this->round}:\n" : "Images repaired:\n").$lines);
        $record = $inspector->inspect($site);
        $left = $record->images['images'] ?? [];
        $after = (int) ($record->images['count'] ?? 0);

        // A round that made progress hands the images the check lists now to the next one.
        if ($ok && $left !== [] && $after < $before && $this->round < self::ROUNDS) {
            // Each round starts the clock anew, after which a site that does not report back counts as no longer busy.
            $record->update(['update_status' => WordpressSite::UPDATING, 'update_log' => self::tail($log), 'update_started_at' => now()]);
            self::dispatch($site->id, array_map('intval', array_column($left, 'id')), $this->round + 1);

            return;
        }

        if ($ok && $after > 0) {
            $log .= "\n\n{$after} ".($after === 1 ? 'image stays' : 'images stay').' incomplete: WordPress could not make their sizes. See the lines above.';
        }

        $record->update([
            'update_status' => $ok ? WordpressSite::UPDATE_DONE : WordpressSite::UPDATE_FAILED,
            'update_log' => self::tail($log),
            'update_finished_at' => now(),
        ]);
    }

    public function failed(): void
    {
        WordpressSite::query()->where('site_id', $this->siteId)->where('update_status', WordpressSite::UPDATING)
            ->update(['update_status' => WordpressSite::UPDATE_FAILED, 'update_log' => 'Repairing the images did not finish. See the logs of the server.', 'update_finished_at' => now()]);
    }

    /**
     * The end of a long log, where the last round and the outcome are.
     */
    private static function tail(string $log): string
    {
        return mb_strlen($log) > 4000 ? '…'.mb_substr($log, -3999) : $log;
    }
}
