<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\DeleteLostImagesJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\InspectSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\RepairImagesJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\UpdateSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Updater\SiteUpdater;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OverviewController extends Controller
{
    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->with(['server.project'])->orderBy('domain')->get();
        $records = WordpressSite::query()->whereIn('site_id', $sites->modelKeys())->get()->keyBy('site_id');

        // A site nobody looked at yet is looked at now, so it is not listed here for an hour as if it were WordPress.
        $new = $sites->reject(fn (Site $site): bool => $records->has($site->id));

        if ($new->isNotEmpty()) {
            $new->each(fn (Site $site) => InspectSiteJob::start($site));
            $records = WordpressSite::query()->whereIn('site_id', $sites->modelKeys())->get()->keyBy('site_id');
        }

        $rows = $sites->map(fn (Site $site): array => $this->row($request, $site, $records->get($site->id)));
        $wordpress = $rows->filter(fn (array $row): bool => (bool) $row['record']?->isWordpress());
        // Whether such a site is WordPress is not known before its first check is through.
        $unknown = fn (array $row): bool => $row['record'] === null
            || ($row['record']->wp_version === null && in_array($row['record']->status, [WordpressSite::PENDING, WordpressSite::CHECKING], true));

        $filter = in_array($request->query('show'), ['outdated', 'current', 'problems'], true) ? $request->query('show') : 'all';

        $visible = match ($filter) {
            'outdated' => $wordpress->filter(fn (array $row): bool => $row['record']->isOutdated()),
            'current' => $wordpress->reject(fn (array $row): bool => $row['record']->isOutdated()),
            'problems' => $rows->filter(fn (array $row): bool => $row['record']?->status === WordpressSite::FAILED),
            default => $rows->reject(fn (array $row): bool => $row['record']?->status === WordpressSite::NOT_WORDPRESS || $unknown($row)),
        };

        return view()->file(dirname(__DIR__, 2).'/resources/views/overview.blade.php', [
            // One list of all installations: those with updates waiting first, then by domain.
            'rows' => $visible->sortBy(fn (array $row): array => [$this->hasUpdatesWaiting($row) ? 0 : 1, $row['site']->domain])->values(),
            'serverCount' => $wordpress->pluck('site.server_id')->unique()->count(),
            'filter' => $filter,
            'counts' => [
                'wordpress' => $wordpress->count(),
                'outdated' => $wordpress->filter(fn (array $row): bool => $row['record']->isOutdated())->count(),
                'core' => $wordpress->filter(fn (array $row): bool => $row['record']->core_update_version !== null)->count(),
                'plugins' => $wordpress->sum(fn (array $row): int => $row['record']->plugin_updates),
                'themes' => $wordpress->sum(fn (array $row): int => $row['record']->theme_updates),
                'problems' => $rows->filter(fn (array $row): bool => $row['record']?->status === WordpressSite::FAILED)->count(),
                'unchecked' => $rows->filter($unknown)->count(),
                'other' => $rows->filter(fn (array $row): bool => $row['record']?->status === WordpressSite::NOT_WORDPRESS)->count(),
            ],
            'embed' => $request->boolean('embed'),
            'checking' => $rows->contains(fn (array $row): bool => $row['record']?->status === WordpressSite::CHECKING),
            'updating' => $rows->contains(fn (array $row): bool => (bool) $row['record']?->isUpdating()),
            'bulk' => $rows->filter(fn (array $row): bool => $this->inBulk($row))->count(),
            'repairable' => $rows->filter(fn (array $row): bool => $this->hasRepairableImages($row))->count(),
            'lostSites' => $rows->filter(fn (array $row): bool => $this->hasLostImages($row))->count(),
            'lastCheck' => $records->max('checked_at'),
        ]);
    }

    public function checkAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->get();
        $sites->each(fn (Site $site) => InspectSiteJob::start($site));

        return redirect()->to(Urls::index($request->only('embed')))->with('wordpress-overview.status', "Checking {$sites->count()} sites. This page refreshes until they are done.");
    }

    public function check(Request $request, int $site): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        InspectSiteJob::start($this->accessibleSites($request)->findOrFail($site));

        return redirect()->to(Urls::index($request->only('show', 'embed')));
    }

    /**
     * Install waiting updates of one site: everything, the core, all plugins or themes, or a single one.
     */
    public function update(Request $request, SiteUpdater $updater, int $site): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $site = $this->updatableSite($request, $site);
        $what = $request->input('what');

        abort_unless(in_array($what, ['all', 'core', 'plugins', 'themes', 'plugin', 'theme'], true), 422);

        $record = WordpressSite::query()->where('site_id', $site->id)->first();
        $plan = $record?->isWordpress() ? $updater->plan($record, $what, $request->string('name')->toString()) : null;

        $message = match (true) {
            $plan === null || $updater->isEmpty($plan) => "Nothing of that is waiting on {$site->domain}. Check the site to see its current state.",
            ! UpdateSiteJob::start($site, $plan) => "{$site->domain} is already being updated.",
            default => "Updating {$site->domain}. This page refreshes until it is done.",
        };

        return redirect()->to(Urls::index($request->only('show', 'embed')))->with('wordpress-overview.status', $message);
    }

    /**
     * Install everything that is waiting on every site the user may change, except the sites taken out of this.
     */
    public function updateAll(Request $request, SiteUpdater $updater): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->with(['server.project'])->get();
        $records = WordpressSite::query()->whereIn('site_id', $sites->modelKeys())->get()->keyBy('site_id');

        $started = $sites
            ->filter(fn (Site $site): bool => $this->inBulk($this->row($request, $site, $records->get($site->id))))
            ->filter(fn (Site $site): bool => UpdateSiteJob::start($site, $updater->plan($records->get($site->id), 'all')))
            ->count();

        return redirect()->to(Urls::index($request->only('show', 'embed')))->with(
            'wordpress-overview.status',
            $started === 0 ? 'No site has updates waiting that can be installed from here.' : "Updating {$started} ".Str::plural('site', $started).'. This page refreshes until they are done.',
        );
    }

    /**
     * Take a site out of "Update all sites", or put it back.
     */
    public function bulk(Request $request, int $site): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $site = $this->updatableSite($request, $site);

        WordpressSite::query()->updateOrCreate(
            ['site_id' => $site->id],
            ['server_id' => $site->server_id, 'bulk_excluded' => $request->boolean('exclude')],
        );

        return redirect()->to(Urls::index($request->only('show', 'embed')));
    }

    /**
     * The numbers for the entry in Vito's navigation.
     */
    public function summary(Request $request): JsonResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $records = WordpressSite::query()->whereIn('site_id', $this->accessibleSites($request)->select('sites.id'))->get()
            ->filter(fn (WordpressSite $record): bool => $record->isWordpress());

        return response()->json([
            'wordpress' => $records->count(),
            'outdated' => $records->filter(fn (WordpressSite $record): bool => $record->isOutdated())->count(),
        ]);
    }

    public function asset(string $stamp, string $file): BinaryFileResponse
    {
        $path = dirname(__DIR__, 2).'/resources/assets/'.basename($file);

        abort_unless(is_file($path), 404);

        return response()->file($path, ['Content-Type' => 'text/javascript; charset=UTF-8', 'Cache-Control' => 'public, max-age=31536000, immutable']);
    }

    /**
     * A site together with what the last check found; a site that was never checked has no record.
     *
     * @return array{site: Site, record: ?WordpressSite, canUpdate: bool}
     */
    private function row(Request $request, Site $site, ?WordpressSite $record): array
    {
        return ['site' => $site, 'record' => $record, 'canUpdate' => $this->canUpdate($request, $site)];
    }

    /**
     * Installing updates changes a site, so it takes what Vito asks for changing the site itself.
     */
    private function canUpdate(Request $request, Site $site): bool
    {
        return (bool) $request->user()?->can('update', [$site, $site->server]);
    }

    /**
     * Make the missing sizes of the article images the last check found.
     */
    public function images(Request $request, int $site): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $site = $this->updatableSite($request, $site);
        $started = RepairImagesJob::start($site);

        return redirect()->to(Urls::index($request->only('show', 'embed')))->with('wordpress-overview.status', $started
            ? "The images of {$site->domain} are being repaired. This page refreshes until that is done."
            : "Nothing was started on {$site->domain}: it is busy, or the last check found no image to repair.");
    }

    /**
     * Make the missing sizes of the article images on every site the user may change where the last check found some.
     * Unlike updates this leaves no site out: it only adds files WordPress would have made itself.
     */
    public function imagesAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->with(['server.project'])->get();
        $records = WordpressSite::query()->whereIn('site_id', $sites->modelKeys())->get()->keyBy('site_id');

        $started = $sites
            ->filter(fn (Site $site): bool => $this->hasRepairableImages($this->row($request, $site, $records->get($site->id))))
            ->filter(fn (Site $site): bool => RepairImagesJob::start($site))
            ->count();

        return redirect()->to(Urls::index($request->only('show', 'embed')))->with(
            'wordpress-overview.status',
            $started === 0 ? 'No site has images that can be repaired from here.' : "Repairing the images of {$started} ".Str::plural('site', $started).'. This page refreshes until that is done.',
        );
    }

    /**
     * Delete the article images the last check found without their file from the media library of one site.
     */
    public function lostImages(Request $request, int $site): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $site = $this->updatableSite($request, $site);
        $started = DeleteLostImagesJob::start($site);

        return redirect()->to(Urls::index($request->only('show', 'embed')))->with('wordpress-overview.status', $started
            ? "The images without file of {$site->domain} are being deleted. This page refreshes until that is done."
            : "Nothing was started on {$site->domain}: it is busy, or the last check found no image without file.");
    }

    /**
     * The same on every site the user may change where the last check found such images.
     */
    public function lostImagesAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->with(['server.project'])->get();
        $records = WordpressSite::query()->whereIn('site_id', $sites->modelKeys())->get()->keyBy('site_id');

        $started = $sites
            ->filter(fn (Site $site): bool => $this->hasLostImages($this->row($request, $site, $records->get($site->id))))
            ->filter(fn (Site $site): bool => DeleteLostImagesJob::start($site))
            ->count();

        return redirect()->to(Urls::index($request->only('show', 'embed')))->with(
            'wordpress-overview.status',
            $started === 0 ? 'No site has images without file that can be deleted from here.' : "Deleting the images without file on {$started} ".Str::plural('site', $started).'. This page refreshes until that is done.',
        );
    }

    /**
     * @param  array{site: Site, record: ?WordpressSite, canUpdate: bool}  $row
     */
    private function hasLostImages(array $row): bool
    {
        return $row['canUpdate'] && $row['record'] !== null && $row['record']->lostImages() > 0 && ! $row['record']->isUpdating();
    }

    /**
     * Whether "Repair images on all sites" would repair this one.
     *
     * @param  array{site: Site, record: ?WordpressSite, canUpdate: bool}  $row
     */
    private function hasRepairableImages(array $row): bool
    {
        return $row['canUpdate'] && $row['record'] !== null && $row['record']->brokenImages() > 0 && ! $row['record']->isUpdating();
    }

    private function updatableSite(Request $request, int $id): Site
    {
        $site = $this->accessibleSites($request)->with('server.project')->findOrFail($id);

        abort_unless($this->canUpdate($request, $site), 403);

        return $site;
    }

    /**
     * Whether "Update all sites" would update this one.
     *
     * @param  array{site: Site, record: ?WordpressSite, canUpdate: bool}  $row
     */
    private function inBulk(array $row): bool
    {
        return $row['canUpdate'] && $row['record'] !== null && $row['record']->isOutdated()
            && ! $row['record']->bulk_excluded && ! $row['record']->isUpdating();
    }

    /**
     * @param  array{site: Site, record: ?WordpressSite, canUpdate: bool}  $row
     */
    private function hasUpdatesWaiting(array $row): bool
    {
        return $row['record'] !== null && $row['record']->isOutdated();
    }

    /**
     * The sites of all projects the user is a member of. Reading versions needs no more than read access; updates
     * are checked on top of this, see canUpdate().
     *
     * @return Builder<Site>
     */
    private function accessibleSites(Request $request): Builder
    {
        return CheckCommand::checkableSites()->whereIn('server_id', $request->user()->allServers()->select('servers.id'));
    }
}
