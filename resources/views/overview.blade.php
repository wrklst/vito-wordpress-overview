@php
    use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
    use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;

    // Inside Vito's layout the page runs in a frame; every address it leads to has to stay in that mode.
    $mode = $embed ? ['embed' => 1] : [];

    // What a form comes back to: the same filter, in the same mode.
    $back = ($filter === 'all' ? [] : ['show' => $filter]) + $mode;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') === 'dark'])>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if ($checking || $updating)
        <meta http-equiv="refresh" content="6">
    @endif
    @if ($embed)
        <script>
            // Tell Vito's page around this frame that the numbers may have changed.
            window.parent !== window && window.parent.postMessage('wordpress-overview:changed', location.origin);
        </script>
        <style>body { background: transparent !important; } main { padding-top: 20px !important; max-width: 64rem !important; }</style>
    @endif
    <title>WordPress Overview · {{ config('app.name', 'VitoDeploy') }}</title>
    <script>
        // Vito keeps the chosen appearance in the browser; what the server knows of it can be out of date.
        (() => {
            let mode = '{{ $appearance ?? 'system' }}';
            try { mode = localStorage.getItem('appearance') || mode; } catch (e) {}
            let dark = mode === 'dark' || (mode !== 'light' && window.matchMedia('(prefers-color-scheme: dark)').matches);
            @if ($embed)
                // Inside Vito's page, that page decides, also when the appearance is switched while this is open.
                try {
                    const theirs = window.parent.document.documentElement;
                    dark = theirs.classList.contains('dark');
                    new MutationObserver(() => document.documentElement.classList.toggle('dark', theirs.classList.contains('dark')))
                        .observe(theirs, { attributes: true, attributeFilter: ['class'] });
                } catch (e) {}
            @endif
            document.documentElement.classList.toggle('dark', dark);
        })();
    </script>
    <style>
        :root { --bg: #fafafa; --card: #fff; --text: #18181b; --muted: #71717a; --border: #e4e4e7; --accent: #18181b; --accent-text: #fff;
            --warn-bg: #fef3c7; --warn-text: #92400e; --ok-bg: #dcfce7; --ok-text: #166534; --bad-bg: #fee2e2; --bad-text: #991b1b; --info-bg: #e0f2fe; --info-text: #075985; --row: #f4f4f5; }
        .dark { --bg: #09090b; --card: #18181b; --text: #fafafa; --muted: #a1a1aa; --border: #27272a; --accent: #fafafa; --accent-text: #18181b;
            --warn-bg: #451a03; --warn-text: #fcd34d; --ok-bg: #052e16; --ok-text: #86efac; --bad-bg: #450a0a; --bad-text: #fca5a5; --info-bg: #082f49; --info-text: #7dd3fc; --row: #1f1f23; }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 14px/1.5 ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; -webkit-font-smoothing: antialiased; }
        main { max-width: 1180px; margin: 0 auto; padding: 32px 20px 64px; }
        h1 { font-size: 24px; font-weight: 600; letter-spacing: -0.01em; margin: 0; }
        h2 { font-size: 13px; font-weight: 600; color: var(--muted); margin: 28px 0 8px; }
        p { margin: 0; }
        a { color: inherit; }
        .muted { color: var(--muted); }
        .head { display: flex; flex-wrap: wrap; gap: 16px; align-items: flex-end; justify-content: space-between; }
        .actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .btn { display: inline-flex; align-items: center; height: 34px; padding: 0 14px; border-radius: 6px; border: 1px solid var(--border); background: var(--card); color: var(--text); font: inherit; font-weight: 500; text-decoration: none; cursor: pointer; white-space: nowrap; }
        .btn:hover { background: var(--row); }
        .btn-primary { background: var(--accent); color: var(--accent-text); border-color: var(--accent); }
        .btn-primary:hover { background: var(--accent); opacity: .85; }
        .btn-small { height: 28px; padding: 0 10px; font-size: 13px; }
        .btn:focus-visible, summary:focus-visible, .tabs a:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-top: 24px; }
        .stat { background: var(--card); border: 1px solid var(--border); border-radius: 8px; padding: 12px 14px; }
        .stat b { display: block; font-size: 22px; font-weight: 600; font-variant-numeric: tabular-nums; }
        .notice { margin-top: 16px; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border); background: var(--info-bg); color: var(--info-text); }
        .tabs { display: flex; flex-wrap: wrap; gap: 4px; margin-top: 24px; }
        .tabs a { padding: 6px 12px; border-radius: 6px; text-decoration: none; font-weight: 500; color: var(--muted); }
        .tabs a[aria-current="page"] { background: var(--card); color: var(--text); border: 1px solid var(--border); }
        .card { background: var(--card); border: 1px solid var(--border); border-radius: 8px; overflow: hidden; }
        .site { border-top: 1px solid var(--border); }
        .site:first-child { border-top: 0; }
        .row { display: grid; grid-template-columns: minmax(160px, 2fr) minmax(120px, 1.2fr) repeat(4, minmax(72px, 1fr)) minmax(96px, 1fr) 112px 64px; gap: 12px; align-items: center; padding: 10px 14px; }
        .cols { font-size: 12px; font-weight: 500; color: var(--muted); border-bottom: 1px solid var(--border); background: var(--row); }
        summary { list-style: none; cursor: pointer; }
        summary::-webkit-details-marker { display: none; }
        summary:hover { background: var(--row); }
        .domain { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .num { font-variant-numeric: tabular-nums; }
        .server { overflow-wrap: anywhere; }
        .server .muted { display: block; font-size: 12px; }
        .badge { display: inline-block; padding: 1px 8px; border-radius: 999px; font-size: 12px; font-weight: 500; white-space: nowrap; }
        .warn { background: var(--warn-bg); color: var(--warn-text); }
        .ok { background: var(--ok-bg); color: var(--ok-text); }
        .bad { background: var(--bad-bg); color: var(--bad-text); }
        .info { background: var(--info-bg); color: var(--info-text); }
        .detail { padding: 4px 14px 16px; display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 16px; }
        .detail h3 { font-size: 12px; font-weight: 600; color: var(--muted); margin: 8px 0 4px; }
        .detail ul { margin: 0; padding: 0; list-style: none; }
        .detail li { display: flex; justify-content: space-between; gap: 12px; padding: 3px 0; border-bottom: 1px dashed var(--border); }
        .detail code { font: 12px ui-monospace, SFMono-Regular, Menlo, monospace; }
        .detail .images { grid-column: 1 / -1; }
        .detail .images form { margin-top: 10px; }
        .detail li form { flex: none; }
        .detail li .what { flex: 1 1 auto; min-width: 0; }
        .tools { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 8px; padding-top: 12px; border-top: 1px solid var(--border); }
        .tools .muted { flex: 1 1 240px; }
        .log { grid-column: 1 / -1; order: 5; }
        .tools { order: 6; }
        .domain .name { overflow: hidden; text-overflow: ellipsis; }
        .domain .badge { margin-left: 6px; vertical-align: 1px; }
        .log pre { margin: 4px 0 0; padding: 10px 12px; border-radius: 6px; background: var(--row); font: 12px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace; white-space: pre-wrap; overflow-wrap: anywhere; max-height: 260px; overflow: auto; }
        .btn[disabled] { opacity: .5; cursor: default; }
        .domain { display: flex; flex-wrap: wrap; align-items: center; gap: 0 6px; }
        .domain .only-narrow { flex-basis: 100%; }
        .domain .name { min-width: 0; }
        .jump { flex: none; text-decoration: none; color: var(--muted); padding: 0 4px; border-radius: 4px; }
        .jump:hover, .jump:focus-visible { color: var(--text); background: var(--row); }
        .toggle.on { color: var(--ok-text); background: var(--ok-bg); border-color: transparent; }
        .toggle.off { color: var(--warn-text); background: var(--warn-bg); border-color: transparent; }
        .empty { padding: 40px 20px; text-align: center; }
        .only-narrow { display: none; }
        @media (max-width: 860px) {
            .cols { display: none; }
            .row { grid-template-columns: 1fr auto; }
            .row > .cell { display: none; }
            .only-narrow { display: block; font-size: 12px; color: var(--muted); }
        }
    </style>
</head>
<body>
<main>
    <div class="head">
        <div>
            <h1>WordPress Overview</h1>
            <p class="muted" style="margin-top:4px">
                All WordPress installations across your servers and projects, with their core, plugin and theme versions.
                @if ($lastCheck) Last check {{ $lastCheck->diffForHumans() }}. @endif
            </p>
        </div>
        <div class="actions">
            @unless ($embed)
                <a class="btn" href="{{ Urls::servers() }}">Back to servers</a>
            @endunless
            <form method="POST" action="{{ Urls::checkAll().($embed ? '?embed=1' : '') }}">
                @csrf
                <button class="btn {{ $bulk > 0 ? '' : 'btn-primary' }}" type="submit">Check all now</button>
            </form>
            @if ($bulk > 0)
                <form method="POST" action="{{ Urls::updateAll($back) }}"
                      onsubmit="return confirm('Install all waiting updates on {{ $bulk }} {{ Str::plural('site', $bulk) }}?\n\nThe database of each site is saved on its server first. Sites you took out of this are left alone.')">
                    @csrf
                    <button class="btn btn-primary" type="submit">Update all sites ({{ $bulk }})</button>
                </form>
            @endif
            @if ($repairable > 0)
                <form method="POST" action="{{ Urls::imagesAll($back) }}"
                      onsubmit="return confirm('Make the missing image sizes on {{ $repairable }} {{ Str::plural('site', $repairable) }}?\n\nOnly files WordPress would have made itself are added; nothing is deleted.')">
                    @csrf
                    <button class="btn" type="submit">Repair images on all sites ({{ $repairable }})</button>
                </form>
            @endif
            @if ($lostSites > 0)
                <form method="POST" action="{{ Urls::lostImagesAll($back) }}"
                      onsubmit="return confirm('Delete the article images without file on {{ $lostSites }} {{ Str::plural('site', $lostSites) }} from their media libraries?\n\nThe articles that show one lose their article image. An image is only deleted when its file is gone and its address answers 404.')">
                    @csrf
                    <button class="btn" type="submit">Delete images without file on all sites ({{ $lostSites }})</button>
                </form>
            @endif
        </div>
    </div>

    @if (session('wordpress-overview.status') || $checking || $updating)
        <p class="notice" role="status">{{ session('wordpress-overview.status') ?? ($updating ? 'Sites are being updated. This page refreshes until they are done.' : 'Sites are being checked. This page refreshes until they are done.') }}</p>
    @endif

    <div class="stats">
        <div class="stat"><b>{{ $counts['wordpress'] }}</b><span class="muted">WordPress {{ Str::plural('site', $counts['wordpress']) }} on {{ $serverCount }} {{ Str::plural('server', $serverCount) }}</span></div>
        <div class="stat"><b>{{ $counts['outdated'] }}</b><span class="muted">with updates waiting</span></div>
        <div class="stat"><b>{{ $counts['core'] }}</b><span class="muted">core updates</span></div>
        <div class="stat"><b>{{ $counts['plugins'] }}</b><span class="muted">plugin updates</span></div>
        <div class="stat"><b>{{ $counts['themes'] }}</b><span class="muted">theme updates</span></div>
    </div>

    <nav class="tabs" aria-label="Filter sites">
        @foreach (['all' => 'All', 'outdated' => "Updates waiting ({$counts['outdated']})", 'current' => 'Up to date', 'problems' => "Could not be checked ({$counts['problems']})"] as $key => $label)
            <a href="{{ Urls::index(($key === 'all' ? [] : ['show' => $key]) + $mode) }}" @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($counts['unchecked'] > 0)
        <p class="muted" style="margin-top:12px">{{ $counts['unchecked'] }} new {{ Str::plural('site', $counts['unchecked']) }} {{ $counts['unchecked'] === 1 ? 'is' : 'are' }} being checked for the first time. {{ $counts['unchecked'] === 1 ? 'It appears' : 'Those that run WordPress appear' }} here when that is done; other sites are never listed.</p>
    @endif

    @if ($rows->isNotEmpty())
        <div class="card" style="margin-top:16px">
            <div class="row cols" aria-hidden="true">
                <span>Site</span><span>Server</span><span>WordPress</span><span>PHP</span><span>Plugins</span><span>Themes</span><span>Checked</span><span title="Whether &quot;Update all sites&quot; updates the site">Bulk updates</span><span></span>
            </div>
            @foreach ($rows as $row)
                @php
                    /** @var WordpressSite|null $record */
                    $record = $row['record'];
                    $site = $row['site'];
                    $outdatedPlugins = $record?->outdated('plugins') ?? [];
                    $outdatedThemes = $record?->outdated('themes') ?? [];
                    $busy = (bool) $record?->isUpdating();
                    $failedUpdate = $record?->update_status === WordpressSite::UPDATE_FAILED;
                @endphp
                {{-- A failed update stays open: it is what needs to be read. --}}
                <details class="site" @if ($failedUpdate) open @endif>
                    <summary class="row">
                        <span class="domain">
                            <span class="name" title="{{ $site->domain }}">{{ $site->domain }}</span>
                            {{-- Inside Vito's layout the page runs in a frame; the link has to leave it. --}}
                            <a class="jump" href="{{ Urls::site($site->server_id, $site->id) }}" target="_top" title="Open {{ $site->domain }} in Vito" aria-label="Open {{ $site->domain }} in Vito">↗</a>
                            @if ($record?->brokenImages() > 0)
                                <span class="badge warn" title="Article images without all the sizes the theme makes">{{ $record->brokenImages() }} {{ Str::plural('image', $record->brokenImages()) }} incomplete</span>
                            @endif
                            @if ($record?->lostImages() > 0)
                                <span class="badge warn" title="Article images whose file is no longer on the server">{{ $record->lostImages() }} {{ Str::plural('image', $record->lostImages()) }} without file</span>
                            @endif
                            <span class="only-narrow">
                                {{ $site->server->name }} ·
                                @if ($record?->isWordpress())
                                    WordPress {{ $record->wp_version }} · {{ $record->plugin_updates }} plugin, {{ $record->theme_updates }} theme updates
                                @else
                                    {{ $record === null ? 'Not checked yet' : str_replace('_', ' ', $record->status) }}
                                @endif
                            </span>
                        </span>
                        <span class="cell server" title="{{ $site->server->name }} (project {{ $site->server->project->name }})">
                            {{ $site->server->name }}
                            <span class="muted">{{ $site->server->project->name }}</span>
                        </span>
                        @if ($record?->isWordpress())
                            <span class="cell num">
                                {{ $record->wp_version }}
                                @if ($record->core_update_version)
                                    <span class="badge warn" title="{{ ucfirst((string) $record->core_update_type) }} update">→ {{ $record->core_update_version }}</span>
                                @endif
                            </span>
                            <span class="cell num">{{ $record->php_version ?? '–' }}</span>
                            <span class="cell"><span class="badge {{ $record->plugin_updates ? 'warn' : 'ok' }}">{{ $record->plugin_updates ? $record->plugin_updates.' '.Str::plural('update', $record->plugin_updates) : 'Current' }}</span></span>
                            <span class="cell"><span class="badge {{ $record->theme_updates ? 'warn' : 'ok' }}">{{ $record->theme_updates ? $record->theme_updates.' '.Str::plural('update', $record->theme_updates) : 'Current' }}</span></span>
                        @else
                            <span class="cell" style="grid-column: span 4">
                                @if ($record === null)
                                    <span class="badge info">Not checked yet</span>
                                @elseif ($record->status === WordpressSite::CHECKING)
                                    <span class="badge info">Checking…</span>
                                @elseif ($record->status === WordpressSite::FAILED)
                                    <span class="badge bad">Could not be checked</span>
                                @else
                                    <span class="badge info">Not WordPress</span>
                                @endif
                            </span>
                        @endif
                        <span class="cell muted">
                            @if ($busy) <span class="badge info">Updating…</span>
                            @elseif ($failedUpdate) <span class="badge bad">Update failed</span>
                            @elseif ($record?->status === WordpressSite::CHECKING) Checking…
                            @elseif ($record?->checked_at)
                                {{ $record->checked_at->diffForHumans(short: true) }}
                                @if ($record->isStale()) <span class="badge warn">old</span> @endif
                            @else – @endif
                        </span>
                        <span class="cell">
                            {{-- Visible in the list, not only in the detail: which sites "Update all sites" leaves alone. --}}
                            @if ($record?->isWordpress() && $row['canUpdate'])
                                <form method="POST" action="{{ Urls::bulk($site->id, $back) }}">
                                    @csrf
                                    <input type="hidden" name="exclude" value="{{ $record->bulk_excluded ? 0 : 1 }}">
                                    <button class="btn btn-small toggle {{ $record->bulk_excluded ? 'off' : 'on' }}" type="submit" aria-pressed="{{ $record->bulk_excluded ? 'false' : 'true' }}"
                                            title="{{ $record->bulk_excluded ? 'Only updated on its own. Click to include it in "Update all sites" again.' : 'Updated by "Update all sites". Click to update this site only by hand.' }}"
                                            aria-label="{{ $site->domain }}: {{ $record->bulk_excluded ? 'manual updates only, include in bulk updates' : 'included in bulk updates, switch to manual only' }}">
                                        {{ $record->bulk_excluded ? 'Manual only' : 'Included' }}
                                    </button>
                                </form>
                            @elseif ($record?->isWordpress())
                                <span class="muted">{{ $record->bulk_excluded ? 'Manual only' : 'Included' }}</span>
                            @endif
                        </span>
                        <span>
                            <form method="POST" action="{{ Urls::check($site->id, $back) }}">
                                @csrf
                                <button class="btn btn-small" type="submit" aria-label="Check {{ $site->domain }} now">Check</button>
                            </form>
                        </span>
                    </summary>
                    <div class="detail">
                        {{-- Shown whatever the check says: a site broken by an update may not be checkable either. --}}
                        @if ($record?->update_log)
                            <div class="log">
                                <h3>
                                    {{ $failedUpdate ? 'Last update failed' : 'Last update' }}
                                    @if ($record->update_finished_at) · {{ $record->update_finished_at->diffForHumans() }} @endif
                                </h3>
                                <pre>{{ $record->update_log }}</pre>
                            </div>
                        @endif
                        @if ($record?->status === WordpressSite::FAILED)
                            <div><h3>Problem</h3><p>{{ $record->error }}</p></div>
                        @elseif ($record?->isWordpress())
                            <div>
                                <h3>Plugins with updates</h3>
                                @if ($outdatedPlugins === [])
                                    <p class="muted">All {{ count($record->plugins ?? []) }} plugins are current.</p>
                                @else
                                    <ul>
                                        @foreach ($outdatedPlugins as $plugin)
                                            <li>
                                                <span class="what">{{ $plugin['title'] ?? $plugin['name'] }} @if (($plugin['status'] ?? '') !== 'active') <span class="muted">({{ $plugin['status'] ?? '' }})</span> @endif</span>
                                                <code>{{ $plugin['version'] ?? '?' }} → {{ $plugin['update_version'] ?? '?' }}</code>
                                                @if ($row['canUpdate'])
                                                    <form method="POST" action="{{ Urls::update($site->id, $back) }}">
                                                        @csrf
                                                        <input type="hidden" name="what" value="plugin"><input type="hidden" name="name" value="{{ $plugin['name'] }}">
                                                        <button class="btn btn-small" type="submit" @disabled($busy) aria-label="Update {{ $plugin['title'] ?? $plugin['name'] }} on {{ $site->domain }}">Update</button>
                                                    </form>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                            <div>
                                <h3>Themes with updates</h3>
                                @if ($outdatedThemes === [])
                                    <p class="muted">All {{ count($record->themes ?? []) }} themes are current.</p>
                                @else
                                    <ul>
                                        @foreach ($outdatedThemes as $theme)
                                            <li>
                                                <span class="what">{{ $theme['title'] ?? $theme['name'] }}</span>
                                                <code>{{ $theme['version'] ?? '?' }} → {{ $theme['update_version'] ?? '?' }}</code>
                                                @if ($row['canUpdate'])
                                                    <form method="POST" action="{{ Urls::update($site->id, $back) }}">
                                                        @csrf
                                                        <input type="hidden" name="what" value="theme"><input type="hidden" name="name" value="{{ $theme['name'] }}">
                                                        <button class="btn btn-small" type="submit" @disabled($busy) aria-label="Update {{ $theme['title'] ?? $theme['name'] }} on {{ $site->domain }}">Update</button>
                                                    </form>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                <h3 style="margin-top:14px">Site</h3>
                                @if (\App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector::webAddress($record->site_url))<p><a href="{{ $record->site_url }}" rel="noopener noreferrer" target="_blank">{{ $record->site_url }}</a></p>@endif
                                <p><a href="{{ Urls::site($site->server_id, $site->id) }}" target="_top">Open the site in Vito</a> · <a href="{{ Urls::server($site->server_id) }}" target="_top">server {{ $site->server->name }}</a></p>
                                <p class="muted">{{ count($record->plugins ?? []) }} plugins, {{ collect($record->plugins ?? [])->where('auto_update', 'on')->count() }} of them update automatically.</p>
                            </div>
                            @if ($record->brokenImages() > 0)
                                <div class="images">
                                    <h3>Article images without all their sizes</h3>
                                    <p class="muted">{{ $record->brokenImages() }} of {{ $record->images['checked'] ?? 0 }} images used as article images lack a size the theme makes. A page that shows one in that size may fail, above all a front end that reads the sizes from the API.</p>
                                    <ul>
                                        @foreach (array_slice($record->images['images'] ?? [], 0, 8) as $image)
                                            <li><span class="what">Image #{{ $image['id'] }}@if ($image['post']) · article #{{ $image['post'] }}@endif</span><code>{{ implode(', ', array_slice($image['missing'], 0, 4)) }}</code></li>
                                        @endforeach
                                    </ul>
                                    @if ($row['canUpdate'])
                                        <form method="POST" action="{{ Urls::images($site->id, $back) }}">
                                            @csrf
                                            <button class="btn btn-small btn-primary" type="submit" @disabled($busy)>Repair images</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                            @if ($record->lostImages() > 0)
                                <div class="images">
                                    <h3>Article images without their file</h3>
                                    <p class="muted">{{ $record->lostImages() }} {{ Str::plural('image', $record->lostImages()) }} used as article {{ Str::plural('image', $record->lostImages()) }} {{ $record->lostImages() === 1 ? 'has' : 'have' }} no file on the server any more, so no size can be made of {{ $record->lostImages() === 1 ? 'it' : 'them' }}. Upload the image again, or choose another one for the article; or delete {{ $record->lostImages() === 1 ? 'it' : 'them' }} from the media library, and the article shows none.</p>
                                    <ul>
                                        @foreach (array_slice($record->images['lost_images'] ?? [], 0, 8) as $image)
                                            <li><span class="what">Image #{{ $image['id'] }}@if ($image['post']) · article #{{ $image['post'] }}@endif</span></li>
                                        @endforeach
                                    </ul>
                                    @if ($row['canUpdate'])
                                        <form method="POST" action="{{ Urls::lostImages($site->id, $back) }}"
                                              onsubmit="return confirm('Delete {{ $record->lostImages() }} {{ Str::plural('image', $record->lostImages()) }} without file from the media library of {{ $site->domain }}?\n\nThe articles that show one lose their article image. An image is only deleted when its file is gone and its address answers 404.')">
                                            @csrf
                                            <button class="btn btn-small" type="submit" @disabled($busy)>Delete images without file</button>
                                        </form>
                                    @endif
                                </div>
                            @endif
                            @if ($row['canUpdate'])
                                <div class="tools">
                                    @if ($record->isOutdated())
                                        <form method="POST" action="{{ Urls::update($site->id, $back) }}"
                                              onsubmit="return confirm('Install all waiting updates on {{ $site->domain }}?\n\nThe database is saved on the server first.')">
                                            @csrf
                                            <input type="hidden" name="what" value="all">
                                            <button class="btn btn-small btn-primary" type="submit" @disabled($busy)>Update everything</button>
                                        </form>
                                    @endif
                                    @foreach (['core' => $record->core_update_version ? "WordPress to {$record->core_update_version}" : null, 'plugins' => count($outdatedPlugins) > 1 ? 'All '.count($outdatedPlugins).' plugins' : null, 'themes' => count($outdatedThemes) > 1 ? 'All '.count($outdatedThemes).' themes' : null] as $what => $label)
                                        @if ($label)
                                            <form method="POST" action="{{ Urls::update($site->id, $back) }}" @if ($what === 'core') onsubmit="return confirm('Update WordPress itself on {{ $site->domain }} to {{ $record->core_update_version }}?\n\nThe database is saved on the server first.')" @endif>
                                                @csrf
                                                <input type="hidden" name="what" value="{{ $what }}">
                                                <button class="btn btn-small" type="submit" @disabled($busy)>{{ $label }}</button>
                                            </form>
                                        @endif
                                    @endforeach
                                    <span class="muted">
                                        @if ($record->bulk_excluded) Left out of "Update all sites". @endif
                                    </span>
                                    <form method="POST" action="{{ Urls::bulk($site->id, $back) }}">
                                        @csrf
                                        <input type="hidden" name="exclude" value="{{ $record->bulk_excluded ? 0 : 1 }}">
                                        <button class="btn btn-small" type="submit">{{ $record->bulk_excluded ? 'Include in "Update all sites"' : 'Leave out of "Update all sites"' }}</button>
                                    </form>
                                </div>
                            @endif
                        @else
                            <div><p class="muted">Nothing to show yet.</p></div>
                        @endif
                    </div>
                </details>
            @endforeach
        </div>
    @else
        <div class="card empty" style="margin-top:20px">
            <p style="font-weight:600">{{ $filter === 'all' ? 'No sites that could run WordPress' : 'No sites match this filter' }}</p>
            <p class="muted" style="margin-top:4px">
                {{ $filter === 'all' ? 'Sites of the types WordPress, PHP and PHP Blank on ready servers are listed here.' : 'Choose another filter above.' }}
            </p>
        </div>
    @endif

    @if ($counts['other'] > 0 && $filter === 'all')
        <p class="muted" style="margin-top:16px">{{ $counts['other'] }} {{ Str::plural('site', $counts['other']) }} of these types {{ $counts['other'] === 1 ? 'does' : 'do' }} not run WordPress and {{ $counts['other'] === 1 ? 'is' : 'are' }} hidden.</p>
    @endif
</main>
</body>
</html>
