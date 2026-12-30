<?php

use App\Enums\UserRole;
use App\Facades\Notifier;
use App\Facades\SSH;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Project;
use App\Models\Server;
use App\Models\ServerLog;
use App\Models\Site;
use App\Models\User;
use App\Plugins\RegisterNavigationItem;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Http\Middleware\InjectNavigation;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Images\ImageCheck;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\DeleteLostImagesJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\InspectSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\RepairImagesJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\UpdateSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Plugin;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\ServerFeatures\OpenOverview;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Updater\SiteUpdater;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Urls;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    SchemaManager::forget();
    $this->actingAs($this->user);
    $plugin = new Plugin;
    $plugin->install();
    $plugin->boot();
    $this->site->update(['type' => 'php-blank', 'domain' => 'shop.example']);
});

function wordpressRecord(Site $site, array $attributes = []): WordpressSite
{
    return WordpressSite::query()->create(array_merge([
        'site_id' => $site->id,
        'server_id' => $site->server_id,
        'status' => WordpressSite::CHECKED,
        'wp_version' => '6.8.1',
        'php_version' => '8.4.1',
        'site_url' => 'https://'.$site->domain,
        'plugins' => [['name' => 'woocommerce', 'title' => 'WooCommerce', 'status' => 'active', 'version' => '9.0.0', 'update' => 'available', 'update_version' => '9.1.2', 'auto_update' => 'off']],
        'themes' => [],
        'plugin_updates' => 1,
        'theme_updates' => 0,
        'checked_at' => now(),
    ], $attributes));
}

test('the overview lists wordpress sites with their waiting updates', function (): void {
    $this->server->update(['name' => 'wordpress-production-arm-3']);
    wordpressRecord($this->site, ['core_update_version' => '6.9', 'core_update_type' => 'major']);

    $this->get(Urls::index())
        ->assertOk()
        // Servers can differ in the last letter only: the whole name has to be there, also on hover.
        ->assertSee('title="wordpress-production-arm-3 (project ', false)
        ->assertSee('shop.example')
        ->assertSee('6.8.1')
        ->assertSee('→ 6.9')
        ->assertSee('WooCommerce')
        ->assertSee('9.0.0 → 9.1.2')
        ->assertSee('1 update');
});

test('sites that are not wordpress are hidden and counted', function (): void {
    wordpressRecord($this->site, ['status' => WordpressSite::NOT_WORDPRESS, 'wp_version' => null, 'plugins' => null, 'plugin_updates' => 0]);

    $this->get(Urls::index())
        ->assertOk()
        ->assertDontSee('shop.example')
        ->assertSee('1 site of these types does not run WordPress');
});

test('the filter shows only sites with updates waiting', function (): void {
    wordpressRecord($this->site);
    $current = Site::factory()->create(['server_id' => $this->server->id, 'type' => 'wordpress', 'domain' => 'current.example']);
    wordpressRecord($current, ['plugins' => [], 'plugin_updates' => 0]);

    $this->get(Urls::index(['show' => 'outdated']))->assertSee('shop.example')->assertDontSee('current.example');
    $this->get(Urls::index(['show' => 'current']))->assertSee('current.example')->assertDontSee('shop.example');
});

test('sites of projects the user is not a member of are not shown and cannot be checked', function (): void {
    Queue::fake();
    $stranger = User::factory()->create();
    $project = Project::factory()->create();
    $server = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => $project->id]);
    $foreign = Site::factory()->create(['server_id' => $server->id, 'type' => 'wordpress', 'domain' => 'foreign.example']);
    wordpressRecord($foreign);

    $this->get(Urls::index())->assertOk()->assertDontSee('foreign.example');
    $this->post(Urls::check($foreign->id))->assertNotFound();

    Queue::assertNotPushed(InspectSiteJob::class, fn (InspectSiteJob $job): bool => $job->siteId === $foreign->id);
});

test('guests cannot open the overview', function (): void {
    auth()->logout();

    $this->get(Urls::index())->assertRedirect();
});

test('checking all sites queues one check per site and marks them as being checked', function (): void {
    Queue::fake();

    $this->post(Urls::checkAll())->assertRedirect(Urls::index());

    Queue::assertPushed(InspectSiteJob::class, fn (InspectSiteJob $job): bool => $job->siteId === $this->site->id);
    expect(WordpressSite::query()->where('site_id', $this->site->id)->value('status'))->toBe(WordpressSite::CHECKING);
});

test('a check stores what wp-cli reports on the server', function (): void {
    $ssh = SSH::fake("###wpo:core_version\n6.8.1\n###wpo:core_updates\n[]\n###wpo:plugins\n".'[{"name":"akismet","title":"Akismet","status":"active","version":"5.3","update":"available","update_version":"5.4","auto_update":"off"}]'."\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.4.1\n###wpo:end\n");

    (new InspectSiteJob($this->site->id))->handle(app(SiteInspector::class));

    $ssh->assertExecutedContains('plugin list');
    expect(ServerLog::query()->count())->toBe(0);

    expect(WordpressSite::query()->where('site_id', $this->site->id)->sole())
        ->status->toBe(WordpressSite::CHECKED)
        ->wp_version->toBe('6.8.1')
        ->core_update_version->toBeNull()
        ->plugin_updates->toBe(1)
        ->checked_at->not->toBeNull();
});

test('a server that cannot be reached is recorded as a failed check', function (): void {
    SSH::fake()->connectionWillFail();

    (new InspectSiteJob($this->site->id))->handle(app(SiteInspector::class));

    expect(WordpressSite::query()->where('site_id', $this->site->id)->sole())
        ->status->toBe(WordpressSite::FAILED)
        ->error->not->toBeEmpty();
});

test('the daily command queues every checkable site and forgets deleted ones', function (): void {
    Queue::fake();
    Site::factory()->create(['server_id' => $this->server->id, 'type' => 'laravel', 'domain' => 'app.example']);
    WordpressSite::query()->create(['site_id' => 999999, 'server_id' => $this->server->id, 'status' => WordpressSite::CHECKED]);

    // Vito registers plugin commands when it boots the plugin; a test has to do that itself.
    app(Kernel::class)->registerCommand(app(CheckCommand::class));

    $this->artisan('wordpress-overview:check')->assertSuccessful();

    Queue::assertPushed(InspectSiteJob::class, 1);
    expect(WordpressSite::query()->where('site_id', 999999)->exists())->toBeFalse();
});

test('the server feature opens the overview', function (): void {
    expect((new OpenOverview($this->server))->active())->toBeTrue();

    $this->withHeader('X-Inertia', 'true')
        ->post(route('server-features.action', ['server' => $this->server, 'feature' => Plugin::FEATURE, 'action' => 'open']))
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', Urls::inVito());

    expect(Urls::inVito())->toEndWith('/servers?wordpress-overview=1');
});

test('a site can be checked from its features', function (): void {
    Queue::fake();

    $this->post(route('site-features.action', ['server' => $this->server, 'site' => $this->site, 'feature' => Plugin::FEATURE, 'action' => 'check']))
        ->assertSessionHas('success');

    Queue::assertPushed(InspectSiteJob::class);
});

test('vito can list servers and sites over the api with the plugin enabled', function (): void {
    Sanctum::actingAs($this->user, ['read', 'write']);
    $parameters = ['project' => $this->server->project_id, 'server' => $this->server->id];

    $this->getJson(route('api.projects.servers', ['project' => $this->server->project_id]))->assertOk();
    $this->getJson(route('api.projects.servers.show', $parameters))->assertOk()->assertJsonPath('features.'.Plugin::FEATURE.'.actions.open.active', true);
    $this->getJson(route('api.projects.servers.sites.show', [...$parameters, 'site' => $this->site->id]))->assertOk();
});

test('no address of the plugin is resolved by route name', function (): void {
    // Vito caches routes in production. Routes added by a plugin cannot be found by name there, and a failing
    // lookup inside an action form breaks every page that lists servers.
    $files = collect(File::allFiles(dirname(__DIR__, 2)))
        ->reject(fn ($file): bool => str_contains($file->getPathname(), '/tests/') || str_contains($file->getPathname(), '/vendor/'))
        ->filter(fn ($file): bool => in_array($file->getExtension(), ['php'], true));

    foreach ($files as $file) {
        expect($file->getContents())->not->toContain("route('wordpress-overview")->not->toContain('->route(');
    }
});

test('the status of a site is shown in its features inside vito', function (): void {
    wordpressRecord($this->site, ['core_update_version' => '6.9']);
    Sanctum::actingAs($this->user, ['read']);

    $form = $this->getJson(route('api.projects.servers.sites.show', ['project' => $this->server->project_id, 'server' => $this->server->id, 'site' => $this->site->id]))
        ->assertOk()->json('features.'.Plugin::FEATURE.'.actions.open.form');

    expect($form[0]['label'])->toBe('WordPress 6.8.1 on PHP 8.4.1: core 6.9, 1 plugin waiting')
        ->and($form[0]['description'])->toContain('WooCommerce 9.0.0 → 9.1.2')
        ->and($form[0]['options'])->toBe(['type' => 'warning'])
        ->and($form[1]['link']['url'])->toBe(Urls::inVito());
});

test('the features of a server summarise its wordpress sites', function (): void {
    wordpressRecord($this->site);
    Sanctum::actingAs($this->user, ['read']);

    $feature = $this->getJson(route('api.projects.servers.show', ['project' => $this->server->project_id, 'server' => $this->server->id]))
        ->assertOk()->json('features.'.Plugin::FEATURE);

    expect($feature['description'])->toStartWith('1 of 1 WordPress site with updates waiting: shop.example (1 plugin). Checked')
        ->and($feature['actions']['open']['form'][0]['label'])->toBe('shop.example')
        ->and($feature['actions']['open']['form'][0]['description'])->toContain('WordPress 6.8.1 on PHP 8.4.1')->toContain('WooCommerce 9.0.0 → 9.1.2');
});

test('the features page of a site shows its status without opening anything', function (): void {
    wordpressRecord($this->site, ['plugins' => [], 'plugin_updates' => 0]);

    $this->get(route('site-features', ['server' => $this->server, 'site' => $this->site]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('features.'.Plugin::FEATURE.'.description', fn (string $text): bool => str_starts_with($text, 'WordPress 6.8.1 on PHP 8.4.1. Up to date. Checked')));
});

test('the features page of a server shows the status of its sites without opening anything', function (): void {
    wordpressRecord($this->site, ['plugins' => [], 'plugin_updates' => 0]);

    $this->get(route('server-features', ['server' => $this->server]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('features.'.Plugin::FEATURE.'.description', fn (string $text): bool => str_starts_with($text, '1 WordPress site, up to date. Checked')));
});

test('vito still lists servers when the table of the plugin is missing', function (): void {
    Schema::drop('wordpress_overview_sites');
    Sanctum::actingAs($this->user, ['read']);

    $this->getJson(route('api.projects.servers', ['project' => $this->server->project_id]))->assertOk();
    $this->getJson(route('api.projects.servers.sites.show', ['project' => $this->server->project_id, 'server' => $this->server->id, 'site' => $this->site->id]))->assertOk();
});

test('the project is notified about updates that were not waiting at the last check, but not at the first check', function (): void {
    Notifier::shouldReceive('send')->once()->withArgs(fn ($site, $notification): bool => $site->is($this->site)
        && str_contains($notification->rawText(), 'shop.example: Akismet 5.4')
        && ! str_contains($notification->rawText(), 'WooCommerce'));

    $output = fn (string $plugins): string => "###wpo:core_version\n6.8.1\n###wpo:core_updates\n[]\n###wpo:plugins\n{$plugins}\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.4.1\n###wpo:end\n";
    $woo = '{"name":"woocommerce","title":"WooCommerce","version":"9.0.0","update":"available","update_version":"9.1.2"}';

    SSH::fake($output("[{$woo}]"));
    app(SiteInspector::class)->inspect($this->site);

    SSH::fake($output("[{$woo},".'{"name":"akismet","title":"Akismet","version":"5.3","update":"available","update_version":"5.4"}]'));
    app(SiteInspector::class)->inspect($this->site);
});

test('all sites are checked every hour', function (): void {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains($event->command ?? '', 'wordpress-overview:check'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('7 */1 * * *');
});

test('the overview is one list across servers that names the server of every site and puts outdated sites first', function (): void {
    wordpressRecord($this->site, ['plugins' => [], 'plugin_updates' => 0]);
    $other = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->server->project_id, 'name' => 'second-server']);
    $outdated = Site::factory()->create(['server_id' => $other->id, 'type' => 'wordpress', 'domain' => 'zebra.example']);
    wordpressRecord($outdated);

    $this->get(Urls::index())
        ->assertOk()
        ->assertSee('second-server')
        ->assertSee($this->server->name)
        ->assertSee('on 2 servers')
        ->assertSeeInOrder(['zebra.example', 'shop.example']);
});

test('vito pages load the navigation script, also the sign-in page', function (): void {
    $this->get('/servers')->assertOk()
        ->assertSee(InjectNavigation::MARKER, false)
        ->assertSee(Urls::asset('navigation.js'), false)
        ->assertInertia(fn ($page) => $page->component('servers/index'));

    auth()->logout();

    $this->get('/login')->assertOk()->assertSee(InjectNavigation::MARKER, false);
});

test('from vito 4.4 on the entry is in vito\'s own navigation, and the script only adds to it', function (): void {
    $page = $this->get('/servers')->assertOk()->assertSee('data-page="/'.Urls::PREFIX.'"', false);

    if (! Plugin::hasNativeNavigation()) {
        $page->assertDontSee('data-native', false);

        return;
    }

    $page->assertSee('data-native', false);
    $item = RegisterNavigationItem::get()[Plugin::FEATURE];
    expect($item)->toMatchArray(['label' => 'WordPress', 'url' => '/'.Urls::PREFIX, 'icon' => 'newspaper', 'order' => 160, 'location' => 'main']);

    // Started again, it neither fails nor adds a second entry.
    (new Plugin)->boot();
    expect(array_keys(RegisterNavigationItem::get()))->toBe([Plugin::FEATURE]);

    // Switched off, there is no entry.
    config([RegisterNavigationItem::CONFIG_KEY => [], 'wordpress-overview.vito_navigation' => false]);
    (new Plugin)->boot();
    expect(RegisterNavigationItem::get())->toBe([]);
});

test('the navigation script is served and is the file of the plugin', function (): void {
    auth()->logout();

    $response = $this->get(Urls::asset('navigation.js'))->assertOk();

    expect($response->headers->get('Content-Type'))->toStartWith('text/javascript')
        ->and($response->baseResponse->getFile()->getPathname())->toBe(dirname(__DIR__, 2).'/resources/assets/navigation.js');

    $this->get('/'.Urls::PREFIX.'/assets/0123456789/..%2Fconfig.php')->assertNotFound();
    $this->get('/'.Urls::PREFIX.'/assets/0123456789/missing.js')->assertNotFound();
});

test('in-app navigations, api answers and the overview itself are left untouched', function (): void {
    $this->get(Urls::index())->assertOk()->assertDontSee(InjectNavigation::MARKER, false);
    $this->getJson(Urls::summary())->assertOk()->assertDontSee(InjectNavigation::MARKER, false);

    $inertia = $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => app(HandleInertiaRequests::class)->version(request())])->get('/servers');

    expect($inertia->getContent())->not->toContain(InjectNavigation::MARKER);
});

test('the navigation script can be switched off', function (): void {
    config(['wordpress-overview.vito_navigation' => false]);

    $this->get('/servers')->assertOk()->assertDontSee(InjectNavigation::MARKER, false);

    expect(Urls::inVito())->toBe(Urls::index());
});

test('a failure while adding the navigation script never costs vito its page', function (): void {
    // An address that cannot be built is the kind of failure that took an instance down with version 0.1.0.
    $middleware = new InjectNavigation;
    $page = new Response('<html><head></head><body>Vito</body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);

    app()->bind('url', fn () => throw new RuntimeException('no addresses today'));

    $response = $middleware->handle(Request::create('/servers'), fn () => $page);

    expect($response->getContent())->toBe('<html><head></head><body>Vito</body></html>');
});

test('the summary counts the wordpress sites of the user and those with updates waiting', function (): void {
    wordpressRecord($this->site);

    $this->getJson(Urls::summary())->assertOk()->assertExactJson(['wordpress' => 1, 'outdated' => 1]);

    auth()->logout();

    $this->getJson(Urls::summary())->assertUnauthorized();
});

test('inside vito the overview keeps every address in the embedded mode', function (): void {
    wordpressRecord($this->site);

    $this->get(Urls::index(['embed' => 1]))->assertOk()
        ->assertDontSee('Back to servers')
        ->assertSee(e(Urls::check($this->site->id, ['embed' => 1])), false)
        ->assertSee(e(Urls::index(['show' => 'outdated', 'embed' => 1])), false);

    Queue::fake();

    $this->post(Urls::checkAll().'?embed=1')->assertRedirect(Urls::index(['embed' => 1]));
});

test('starting again with the features already in the configuration does not fail', function (): void {
    // Vito switches a plugin off when its start throws. The features are already in the configuration when it was
    // cached while the plugin was running.
    (new Plugin)->boot();

    expect(config('server.features.'.Plugin::FEATURE.'.actions'))->toHaveKey('open')
        ->and(config('site.types.php-blank.features.'.Plugin::FEATURE.'.actions'))->toHaveKeys(['check', 'open']);
});

test('inside vito the overview takes its appearance from the page around it', function (): void {
    $this->get(Urls::index(['embed' => 1]))->assertOk()->assertSee('window.parent.document.documentElement', false);
    $this->get(Urls::index())->assertOk()->assertDontSee('window.parent.document.documentElement', false)->assertSee("localStorage.getItem('appearance')", false);
});

function outdatedRecord(Site $site, array $attributes = []): WordpressSite
{
    return wordpressRecord($site, array_merge([
        'core_update_version' => '6.9',
        'core_update_type' => 'minor',
        'themes' => [['name' => 'twentytwentyfive', 'title' => 'Twenty Twenty-Five', 'version' => '1.2', 'update' => 'available', 'update_version' => '1.3']],
        'theme_updates' => 1,
    ], $attributes));
}

test('a single plugin update is queued and the site is shown as being updated', function (): void {
    Queue::fake();
    outdatedRecord($this->site);

    $this->post(Urls::update($this->site->id), ['what' => 'plugin', 'name' => 'woocommerce'])->assertRedirect(Urls::index());

    Queue::assertPushed(UpdateSiteJob::class, fn (UpdateSiteJob $job): bool => $job->siteId === $this->site->id
        && $job->plan === ['core' => false, 'plugins' => ['woocommerce'], 'themes' => []]);

    expect(WordpressSite::query()->first()->isUpdating())->toBeTrue();

    $this->get(Urls::index())->assertOk()->assertSee('Updating…')->assertSee('http-equiv="refresh"', false);

    // A second start while it runs is refused.
    $this->post(Urls::update($this->site->id), ['what' => 'all']);
    Queue::assertPushed(UpdateSiteJob::class, 1);
});

test('only what the last check found waiting is ever passed on', function (): void {
    Queue::fake();
    outdatedRecord($this->site);

    $this->post(Urls::update($this->site->id), ['what' => 'plugin', 'name' => 'akismet; rm -rf /'])->assertRedirect();
    $this->post(Urls::update($this->site->id), ['what' => 'plugin', 'name' => 'not-installed'])->assertRedirect();
    $this->post(Urls::update($this->site->id), ['what' => 'everything'])->assertStatus(422);

    Queue::assertNothingPushed();

    $this->post(Urls::update($this->site->id), ['what' => 'all']);

    Queue::assertPushed(UpdateSiteJob::class, fn (UpdateSiteJob $job): bool => $job->plan === ['core' => true, 'plugins' => ['woocommerce'], 'themes' => ['twentytwentyfive']]);
});

test('updating takes write access to the project, reading does not', function (): void {
    Queue::fake();
    outdatedRecord($this->site);

    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);

    $this->get(Urls::index())->assertOk()->assertSee('shop.example')->assertDontSee('Update everything')->assertDontSee('Update all sites (')->assertDontSee('aria-pressed', false);
    $this->post(Urls::update($this->site->id), ['what' => 'all'])->assertForbidden();
    $this->post(Urls::bulk($this->site->id), ['exclude' => 1])->assertForbidden();
    $this->post(Urls::updateAll())->assertRedirect();

    Queue::assertNothingPushed();
    expect(WordpressSite::query()->first()->bulk_excluded)->toBeFalse();
});

test('update all sites updates every outdated site except those left out of it', function (): void {
    Queue::fake();
    outdatedRecord($this->site);

    $manual = Site::factory()->create(['server_id' => $this->server->id, 'type' => 'php-blank', 'domain' => 'manual.example']);
    outdatedRecord($manual);
    $current = Site::factory()->create(['server_id' => $this->server->id, 'type' => 'php-blank', 'domain' => 'current.example']);
    wordpressRecord($current, ['plugins' => [], 'plugin_updates' => 0]);

    $this->post(Urls::bulk($manual->id), ['exclude' => 1])->assertRedirect(Urls::index());

    $this->get(Urls::index())->assertOk()->assertSee('Update all sites (1)')->assertSee('Bulk updates')->assertSee('Manual only')->assertSee('Included')->assertSee('Include in "Update all sites"');

    $this->post(Urls::updateAll())->assertRedirect(Urls::index());

    Queue::assertPushed(UpdateSiteJob::class, 1);
    Queue::assertPushed(UpdateSiteJob::class, fn (UpdateSiteJob $job): bool => $job->siteId === $this->site->id && $job->plan['core'] === true);

    // Left out of the bulk update, the site can still be updated on its own, and be put back.
    $this->post(Urls::update($manual->id), ['what' => 'all']);
    Queue::assertPushed(UpdateSiteJob::class, 2);

    $this->post(Urls::bulk($manual->id), ['exclude' => 0]);
    expect(WordpressSite::query()->where('site_id', $manual->id)->first()->bulk_excluded)->toBeFalse();
});

test('an update saves the database first, installs what was planned and reads the site again', function (): void {
    outdatedRecord($this->site);

    $ssh = SSH::fake("###wpo:backup\n/home/vito/.vito-wordpress-overview/backups/shop.example-20261211-190000.sql.gz\n###wpo:step:plugins\nSuccess: Updated 1 of 1 plugins.\n###wpo:step:core\nSuccess: WordPress updated successfully.\n\n###wpo:http:200:200\n###wpo:end\n");

    $plan = ['core' => true, 'plugins' => ['woocommerce'], 'themes' => []];
    (new UpdateSiteJob($this->site->id, $plan))->handle(app(SiteUpdater::class));

    $ssh->assertExecutedContains("plugin update 'woocommerce'");
    $ssh->assertExecutedContains('core update-db');
    $ssh->assertExecutedContains('db export');

    $record = WordpressSite::query()->first();

    expect($record->update_status)->toBe(WordpressSite::UPDATE_DONE)
        ->and($record->update_log)->toContain('Database saved on the server before the update:')->toContain('Updated 1 of 1 plugins')->toContain('The site answers with status 200.')
        ->and($record->isUpdating())->toBeFalse()
        ->and($record->checked_at->diffInSeconds(now()))->toBeLessThan(5);

    $script = app(SiteUpdater::class)->script($this->site, $plan);
    $file = tempnam(sys_get_temp_dir(), 'wpo');
    file_put_contents($file, $script);
    exec('bash -n '.escapeshellarg($file).' 2>&1', $lines, $status);
    unlink($file);

    expect($status)->toBe(0, implode("\n", $lines))->and($script)->not->toContain('theme update');
});

test('a site that stops answering after an update is reported as failed and the project is notified', function (): void {
    outdatedRecord($this->site);
    Notifier::shouldReceive('send')->once();
    SSH::fake("###wpo:backup\n/home/vito/b.sql.gz\n###wpo:step:plugins\nSuccess: Updated 1 of 1 plugins.\n###wpo:http:200:500\n###wpo:end\n");

    app(SiteUpdater::class)->update($this->site, ['core' => false, 'plugins' => ['woocommerce'], 'themes' => []]);

    $record = WordpressSite::query()->first();

    expect($record->update_status)->toBe(WordpressSite::UPDATE_FAILED)->and($record->update_log)->toContain('with status 200 before the update and with 500 after it');

    $this->get(Urls::index())->assertOk()->assertSee('Update failed')->assertSee('Last update failed');
});

test('nothing is updated when the database could not be saved, a failed step or a cut-off run count as failed', function (): void {
    $updater = app(SiteUpdater::class);

    expect($updater->parse("###wpo:backup\nThe database could not be saved, so nothing was updated.\n###wpo:failed\n###wpo:end\n"))->toMatchArray([0 => false])
        ->and($updater->parse("###wpo:step:plugins\nError: No plugins updated.\n###wpo:step-failed:plugins\n###wpo:http:200:200\n###wpo:failed\n###wpo:end\n")[0])->toBeFalse()
        ->and($updater->parse("###wpo:step:plugins\nSuccess")[0])->toBeFalse()
        ->and($updater->parse("###wpo:not_wordpress\n"))->toBe([false, 'The site does not run WordPress.'])
        ->and($updater->parse("###wpo:step:themes\nSuccess: Updated 1 of 1 themes.###wpo:http:301:200\n###wpo:end\n")[0])->toBeTrue()
        // A site that did not answer before is not blamed on the update.
        ->and($updater->parse("###wpo:step:themes\nSuccess\n###wpo:http:000:000\n###wpo:end\n")[0])->toBeTrue();
});

test('an update that got lost does not lock the site for good', function (): void {
    Queue::fake();
    outdatedRecord($this->site, ['update_status' => WordpressSite::UPDATING, 'update_started_at' => now()->subMinutes(30)]);

    $this->post(Urls::update($this->site->id), ['what' => 'core']);

    Queue::assertPushed(UpdateSiteJob::class, 1);

    (new UpdateSiteJob($this->site->id, ['core' => true, 'plugins' => [], 'themes' => []]))->failed();

    expect(WordpressSite::query()->first()->update_status)->toBe(WordpressSite::UPDATE_FAILED);
});

test('a table of an earlier version gets the columns for updates', function (): void {
    Schema::table(SchemaManager::TABLE, fn ($table) => $table->dropColumn(['update_status', 'update_log', 'update_started_at', 'update_finished_at', 'bulk_excluded']));
    SchemaManager::forget();

    $this->get(Urls::index())->assertOk();

    expect(Schema::hasColumns(SchemaManager::TABLE, ['update_status', 'bulk_excluded']))->toBeTrue();
});

test('every site links to its page in vito, also out of the frame inside vito', function (): void {
    wordpressRecord($this->site);

    foreach ([[], ['embed' => 1]] as $mode) {
        $this->get(Urls::index($mode))->assertOk()
            ->assertSee('href="'.Urls::site($this->server->id, $this->site->id).'" target="_top"', false)
            ->assertSee('Open the site in Vito');
    }

    expect(Urls::site(3, 4))->toEndWith('/servers/3/sites/4');
});

test('a site that was never checked is checked when the overview is opened, and not listed before it is known to run wordpress', function (): void {
    Queue::fake();

    $this->get(Urls::index())
        ->assertOk()
        ->assertDontSee('shop.example')
        ->assertSee('1 new site is being checked for the first time');

    Queue::assertPushed(InspectSiteJob::class, fn (InspectSiteJob $job): bool => $job->siteId === $this->site->id);
    expect(WordpressSite::query()->where('site_id', $this->site->id)->value('status'))->toBe(WordpressSite::CHECKING);

    // Opening the page again does not queue it a second time.
    $this->get(Urls::index())->assertOk()->assertDontSee('shop.example');
    Queue::assertPushed(InspectSiteJob::class, 1);

    // A WordPress site that is being checked again stays in the list.
    WordpressSite::query()->where('site_id', $this->site->id)->update(['wp_version' => '6.8.1']);
    $this->get(Urls::index())->assertOk()->assertSee('shop.example');
});

test('article images without all the sizes of the theme are found, shown and repaired', function (): void {
    $images = '{"checked":120,"count":2,"images":[{"id":41407,"missing":["lg","1536x1536"],"post":40860},{"id":41888,"missing":["all"],"post":41928},{"id":"x"}]}';
    $ssh = SSH::fake("###wpo:core_version\n6.9\n###wpo:core_updates\n[]\n###wpo:plugins\n[]\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.5.1\n###wpo:images\nlibpng warning: iCCP\n{$images}\n###wpo:end\n");

    app(SiteInspector::class)->inspect($this->site);
    $record = WordpressSite::query()->firstOrFail();

    // The check loads the theme, which registers the sizes, but no plugin.
    $ssh->assertExecutedContains('"$PHP_BIN" "$WP" --skip-plugins --no-color eval "$(echo ');
    expect($record->brokenImages())->toBe(2)->and(array_column($record->images['images'], 'id'))->toBe([41407, 41888]);

    $this->get(Urls::index())->assertOk()->assertSee('2 images incomplete')->assertSee('2 of 120 images used as article images')
        ->assertSee('Image #41407 · article #40860')->assertSee('lg, 1536x1536')->assertSee(Urls::images($this->site->id));

    Queue::fake();
    $this->post(Urls::images($this->site->id))->assertRedirect()->assertSessionHas('wordpress-overview.status');
    Queue::assertPushed(RepairImagesJob::class, fn (RepairImagesJob $job): bool => $job->ids === [41407, 41888]);
    expect($record->refresh()->isUpdating())->toBeTrue();

    // Not twice at the same time.
    $this->post(Urls::images($this->site->id));
    Queue::assertPushed(RepairImagesJob::class, 1);

    // A check whose theme could not be loaded leaves what was known.
    SSH::fake("###wpo:core_version\n6.9\n###wpo:core_updates\n[]\n###wpo:plugins\n[]\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.5.1\n###wpo:images\n\n###wpo:end\n");
    app(SiteInspector::class)->inspect($this->site);
    expect(WordpressSite::query()->first()->brokenImages())->toBe(2);
});

test('the repair makes the missing sizes of the listed images and checks the site again', function (): void {
    wordpressRecord($this->site, ['images' => ['checked' => 3, 'count' => 1, 'images' => [['id' => 41407, 'missing' => ['lg'], 'post' => 40860]]]]);
    $ssh = SSH::fake("41407: 7 sizes\n\n###wpo:end\n");

    (new RepairImagesJob($this->site->id, [41407]))->handle(app(SiteInspector::class));

    $code = (string) collect($ssh->getExecutedCommands())->first(fn (string $command): bool => str_contains($command, 'eval'));
    preg_match('/echo ([A-Za-z0-9+\/=]+) \| base64 -d/', $code, $match);
    expect(base64_decode($match[1]))->toContain('foreach ([41407] as $id)')->toContain('wp_update_image_subsizes($id)')
        ->and(WordpressSite::query()->first())->update_status->toBe(WordpressSite::UPDATE_DONE)->update_log->toContain('41407: 7 sizes');
});

test('the repair goes on with the next images while a round makes progress, and says what stays', function (): void {
    Queue::fake();
    wordpressRecord($this->site, ['update_status' => WordpressSite::UPDATING, 'update_started_at' => now(), 'images' => ['checked' => 90, 'count' => 60, 'images' => [['id' => 1, 'missing' => ['lg'], 'post' => 2]]]]);
    $sections = "###wpo:core_version\n6.9\n###wpo:core_updates\n[]\n###wpo:plugins\n[]\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.5.1\n";

    // The check after the round lists the ten that are left: they are the next round.
    SSH::fake("1: 7 sizes\n{$sections}###wpo:images\n".'{"checked":90,"count":10,"images":[{"id":9,"missing":["lg"],"post":8}]}'."\n###wpo:end\n");
    (new RepairImagesJob($this->site->id, [1]))->handle(app(SiteInspector::class));

    Queue::assertPushed(RepairImagesJob::class, fn (RepairImagesJob $job): bool => $job->ids === [9] && $job->round === 2);
    expect(WordpressSite::query()->first())->isUpdating()->toBeTrue()->update_log->toContain('1: 7 sizes');

    // A round that changes nothing ends it, and the log says how many WordPress could not make.
    SSH::fake("9: 4 sizes\n{$sections}###wpo:images\n".'{"checked":90,"count":10,"images":[{"id":9,"missing":["lg"],"post":8}]}'."\n###wpo:end\n");
    (new RepairImagesJob($this->site->id, [9], 2))->handle(app(SiteInspector::class));

    Queue::assertPushed(RepairImagesJob::class, 1);
    expect(WordpressSite::query()->first())->update_status->toBe(WordpressSite::UPDATE_DONE)
        ->update_log->toContain('1: 7 sizes')->toContain("Round 2:\n9: 4 sizes")->toContain('10 images stay incomplete');
});

test('article images whose file is gone are shown apart and not offered for repair', function (): void {
    $images = '{"checked":11,"count":0,"images":[],"lost":3,"lost_images":[{"id":1564,"post":5296},{"id":1570,"post":5290},{"id":"x"}]}';
    SSH::fake("###wpo:core_version\n6.9\n###wpo:core_updates\n[]\n###wpo:plugins\n[]\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.5.1\n###wpo:images\n{$images}\n###wpo:end\n");

    app(SiteInspector::class)->inspect($this->site);
    $record = WordpressSite::query()->firstOrFail();

    expect($record->brokenImages())->toBe(0)->and($record->lostImages())->toBe(3)
        ->and(array_column($record->images['lost_images'], 'id'))->toBe([1564, 1570]);
    $this->get(Urls::index())->assertOk()->assertSee('3 images without file')->assertSee('Image #1564 · article #5296')
        ->assertSee('Upload the image again')->assertDontSee('Repair images');
});

test('the check of the images is safe from vitos set -e and falls back to the plugins a theme needs', function (): void {
    $ssh = SSH::fake("###wpo:core_version\n6.9\n###wpo:end\n");
    app(SiteInspector::class)->inspect($this->site);

    $script = (string) collect($ssh->getExecutedCommands())->first();
    expect($script)->toContain("set +e\n")
        ->and(ImageCheck::run('echo 1;'))->toContain('--skip-plugins --no-color eval')->toContain('|| "$PHP_BIN" "$WP" --no-color eval')->toEndWith('|| true; }');

    // The sizes WordPress adds only for srcset are no reason to call an image incomplete; what is measured is the
    // file pages show, not the measures in the metadata, which an image cut in the media library keeps.
    expect(ImageCheck::checkCode())->toContain("'1536x1536'")->toContain("'2048x2048'")->toContain('array_diff_key(wp_get_registered_image_subsizes()')
        ->toContain('wp_getimagesize($file)')->toContain('get_attached_file($id)');
});

test('the images of all sites are repaired with one button, leaving out busy sites and those without images to repair', function (): void {
    Queue::fake();
    $images = ['checked' => 30, 'count' => 4, 'images' => [['id' => 7, 'missing' => ['lg'], 'post' => 8]]];
    wordpressRecord($this->site, ['images' => $images]);
    $busy = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'busy.example', 'type' => 'wordpress']);
    wordpressRecord($busy, ['images' => $images, 'update_status' => WordpressSite::UPDATING, 'update_started_at' => now()]);
    $fine = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'fine.example', 'type' => 'wordpress']);
    wordpressRecord($fine, ['images' => ['checked' => 30, 'count' => 0, 'images' => [], 'lost' => 2, 'lost_images' => []]]);

    $this->get(Urls::index())->assertOk()->assertSee('Repair images on all sites (1)')->assertSee(Urls::imagesAll());

    $this->post(Urls::imagesAll())->assertRedirect()->assertSessionHas('wordpress-overview.status', 'Repairing the images of 1 site. This page refreshes until that is done.');
    Queue::assertPushed(RepairImagesJob::class, 1);
    Queue::assertPushed(RepairImagesJob::class, fn (RepairImagesJob $job): bool => $job->siteId === $this->site->id && $job->ids === [7]);

    // Now busy itself, nothing is left to start.
    $this->post(Urls::imagesAll())->assertSessionHas('wordpress-overview.status', 'No site has images that can be repaired from here.');
    $this->get(Urls::index())->assertDontSee('Repair images on all sites');
});

test('images without file are deleted per site or on all sites, only when the file is gone and the address answers 404', function (): void {
    Queue::fake();
    $lost = ['checked' => 11, 'count' => 0, 'images' => [], 'lost' => 2, 'lost_images' => [['id' => 1564, 'post' => 5296], ['id' => 4926, 'post' => 365]]];
    wordpressRecord($this->site, ['images' => $lost]);
    $other = Site::factory()->create(['server_id' => $this->server->id, 'domain' => 'other.example', 'type' => 'wordpress']);
    wordpressRecord($other, ['images' => $lost]);

    $this->get(Urls::index())->assertOk()->assertSee('Delete images without file on all sites (2)')->assertSee(Urls::lostImages($this->site->id));

    $this->post(Urls::lostImages($this->site->id))->assertSessionHas('wordpress-overview.status', 'The images without file of shop.example are being deleted. This page refreshes until that is done.');
    Queue::assertPushed(DeleteLostImagesJob::class, fn (DeleteLostImagesJob $job): bool => $job->siteId === $this->site->id && $job->ids === [1564, 4926]);

    // The site that is busy now is left out of the button for all sites.
    $this->post(Urls::lostImagesAll())->assertSessionHas('wordpress-overview.status', 'Deleting the images without file on 1 site. This page refreshes until that is done.');
    Queue::assertPushed(DeleteLostImagesJob::class, 2);
    Queue::assertPushed(DeleteLostImagesJob::class, fn (DeleteLostImagesJob $job): bool => $job->siteId === $other->id);

    $code = ImageCheck::deleteCode([1564, 4926]);
    expect($code)->toContain('foreach ([1564,4926] as $id)')->toContain('wp_delete_attachment($id, true)')
        ->toContain('if (file_exists($file))')->toContain('in_array($status, [404, 410], true)');
});

test('deleting images without file reports per image and checks the site again', function (): void {
    wordpressRecord($this->site, ['update_status' => WordpressSite::UPDATING, 'update_started_at' => now(), 'images' => ['checked' => 11, 'count' => 0, 'images' => [], 'lost' => 1, 'lost_images' => [['id' => 1564, 'post' => 5296]]]]);
    $ssh = SSH::fake("1564: deleted; articles without article image now: 5296\n\n###wpo:end\n");

    (new DeleteLostImagesJob($this->site->id, [1564]))->handle(app(SiteInspector::class));

    $ssh->assertExecutedContains('--skip-plugins --no-color eval');
    expect(WordpressSite::query()->first())->update_status->toBe(WordpressSite::UPDATE_DONE)
        ->update_log->toContain('1564: deleted; articles without article image now: 5296');
});

test('repairing images takes write access to the project', function (): void {
    Queue::fake();
    wordpressRecord($this->site, ['images' => ['checked' => 3, 'count' => 1, 'images' => [['id' => 5, 'missing' => ['lg'], 'post' => 6]]]]);

    $member = User::factory()->create();
    $this->server->project->users()->create(['user_id' => $member->id, 'role' => UserRole::USER]);
    $member->update(['current_project_id' => $this->server->project_id]);
    $this->actingAs($member);

    $this->get(Urls::index())->assertOk()->assertSee('1 image incomplete')->assertDontSee('Repair images');
    $this->post(Urls::images($this->site->id))->assertForbidden();
    $this->post(Urls::lostImages($this->site->id))->assertForbidden();
    $this->post(Urls::lostImagesAll())->assertSessionHas('wordpress-overview.status', 'No site has images without file that can be deleted from here.');
    $this->post(Urls::imagesAll())->assertSessionHas('wordpress-overview.status', 'No site has images that can be repaired from here.');
    Queue::assertNothingPushed();
});

test('the code that runs inside wordpress is valid php', function (): void {
    foreach ([ImageCheck::checkCode(), ImageCheck::repairCode([1, 2]), ImageCheck::deleteCode([1, 2])] as $code) {
        $file = tempnam(sys_get_temp_dir(), 'wpo');
        file_put_contents($file, "<?php\n".$code);
        exec('php -l '.escapeshellarg($file).' 2>&1', $output, $status);
        unlink($file);
        expect($status)->toBe(0, implode("\n", $output));
    }
});
