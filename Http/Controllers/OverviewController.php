<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\InspectSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OverviewController extends Controller
{
    public function index(Request $request): View
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->with(['server.project'])->orderBy('domain')->get();
        $records = WordpressSite::query()->whereIn('site_id', $sites->modelKeys())->get()->keyBy('site_id');

        $rows = $sites->map(fn (Site $site): array => ['site' => $site, 'record' => $records->get($site->id)]);
        $wordpress = $rows->filter(fn (array $row): bool => (bool) $row['record']?->isWordpress());

        $filter = in_array($request->query('show'), ['outdated', 'current', 'problems'], true) ? $request->query('show') : 'all';

        $visible = match ($filter) {
            'outdated' => $wordpress->filter(fn (array $row): bool => $row['record']->isOutdated()),
            'current' => $wordpress->reject(fn (array $row): bool => $row['record']->isOutdated()),
            'problems' => $rows->filter(fn (array $row): bool => $row['record']?->status === WordpressSite::FAILED),
            default => $rows->reject(fn (array $row): bool => $row['record']?->status === WordpressSite::NOT_WORDPRESS),
        };

        return view()->file(dirname(__DIR__, 2).'/resources/views/overview.blade.php', [
            'groups' => $visible->groupBy(fn (array $row): string => $row['site']->server->project->name.' / '.$row['site']->server->name)->sortKeys(),
            'filter' => $filter,
            'counts' => [
                'wordpress' => $wordpress->count(),
                'outdated' => $wordpress->filter(fn (array $row): bool => $row['record']->isOutdated())->count(),
                'core' => $wordpress->filter(fn (array $row): bool => $row['record']->core_update_version !== null)->count(),
                'plugins' => $wordpress->sum(fn (array $row): int => $row['record']->plugin_updates),
                'themes' => $wordpress->sum(fn (array $row): int => $row['record']->theme_updates),
                'problems' => $rows->filter(fn (array $row): bool => $row['record']?->status === WordpressSite::FAILED)->count(),
                'unchecked' => $rows->filter(fn (array $row): bool => $row['record'] === null)->count(),
                'other' => $rows->filter(fn (array $row): bool => $row['record']?->status === WordpressSite::NOT_WORDPRESS)->count(),
            ],
            'checking' => $rows->contains(fn (array $row): bool => $row['record']?->status === WordpressSite::CHECKING),
            'lastCheck' => $records->max('checked_at'),
        ]);
    }

    public function checkAll(Request $request): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        $sites = $this->accessibleSites($request)->get();
        $sites->each(fn (Site $site) => InspectSiteJob::start($site));

        return redirect()->to(Urls::index())->with('wordpress-overview.status', "Checking {$sites->count()} sites. This page refreshes until they are done.");
    }

    public function check(Request $request, int $site): RedirectResponse
    {
        app(SchemaManager::class)->ensureInstalled();

        InspectSiteJob::start($this->accessibleSites($request)->findOrFail($site));

        return redirect()->to(Urls::index($request->only('show')));
    }

    /**
     * The sites of all projects the user is a member of. Reading versions needs no more than read access.
     *
     * @return Builder<Site>
     */
    private function accessibleSites(Request $request): Builder
    {
        return CheckCommand::checkableSites()->whereIn('server_id', $request->user()->allServers()->select('servers.id'));
    }
}
