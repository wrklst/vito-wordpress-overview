<?php

use App\Facades\SSH;
use App\Models\Project;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Console\CheckCommand;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Jobs\InspectSiteJob;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Plugin;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\ServerFeatures\OpenOverview;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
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
    wordpressRecord($this->site, ['core_update_version' => '6.9', 'core_update_type' => 'major']);

    $this->get(route('wordpress-overview.index'))
        ->assertOk()
        ->assertSee('shop.example')
        ->assertSee('6.8.1')
        ->assertSee('→ 6.9')
        ->assertSee('WooCommerce')
        ->assertSee('9.0.0 → 9.1.2')
        ->assertSee('1 update');
});

test('sites that are not wordpress are hidden and counted', function (): void {
    wordpressRecord($this->site, ['status' => WordpressSite::NOT_WORDPRESS, 'wp_version' => null, 'plugins' => null, 'plugin_updates' => 0]);

    $this->get(route('wordpress-overview.index'))
        ->assertOk()
        ->assertDontSee('shop.example')
        ->assertSee('1 site of these types does not run WordPress');
});

test('the filter shows only sites with updates waiting', function (): void {
    wordpressRecord($this->site);
    $current = Site::factory()->create(['server_id' => $this->server->id, 'type' => 'wordpress', 'domain' => 'current.example']);
    wordpressRecord($current, ['plugins' => [], 'plugin_updates' => 0]);

    $this->get(route('wordpress-overview.index', ['show' => 'outdated']))->assertSee('shop.example')->assertDontSee('current.example');
    $this->get(route('wordpress-overview.index', ['show' => 'current']))->assertSee('current.example')->assertDontSee('shop.example');
});

test('sites of projects the user is not a member of are not shown and cannot be checked', function (): void {
    Queue::fake();
    $stranger = User::factory()->create();
    $project = Project::factory()->create();
    $server = Server::factory()->create(['user_id' => $stranger->id, 'project_id' => $project->id]);
    $foreign = Site::factory()->create(['server_id' => $server->id, 'type' => 'wordpress', 'domain' => 'foreign.example']);
    wordpressRecord($foreign);

    $this->get(route('wordpress-overview.index'))->assertOk()->assertDontSee('foreign.example');
    $this->post(route('wordpress-overview.check', ['site' => $foreign->id]))->assertNotFound();

    Queue::assertNothingPushed();
});

test('guests cannot open the overview', function (): void {
    auth()->logout();

    $this->get(route('wordpress-overview.index'))->assertRedirect();
});

test('checking all sites queues one check per site and marks them as being checked', function (): void {
    Queue::fake();

    $this->post(route('wordpress-overview.check-all'))->assertRedirect(route('wordpress-overview.index'));

    Queue::assertPushed(InspectSiteJob::class, fn (InspectSiteJob $job): bool => $job->siteId === $this->site->id);
    expect(WordpressSite::query()->where('site_id', $this->site->id)->value('status'))->toBe(WordpressSite::CHECKING);
});

test('a check stores what wp-cli reports on the server', function (): void {
    $ssh = SSH::fake("###wpo:core_version\n6.8.1\n###wpo:core_updates\n[]\n###wpo:plugins\n".'[{"name":"akismet","title":"Akismet","status":"active","version":"5.3","update":"available","update_version":"5.4","auto_update":"off"}]'."\n###wpo:themes\n[]\n###wpo:url\nhttps://shop.example\n###wpo:php\n8.4.1\n###wpo:end\n");

    (new InspectSiteJob($this->site->id))->handle(app(SiteInspector::class));

    $ssh->assertExecutedContains('plugin list');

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
        ->assertHeader('X-Inertia-Location', route('wordpress-overview.index'));
});

test('a site can be checked from its features', function (): void {
    Queue::fake();

    $this->post(route('site-features.action', ['server' => $this->server, 'site' => $this->site, 'feature' => Plugin::FEATURE, 'action' => 'check']))
        ->assertSessionHas('success');

    Queue::assertPushed(InspectSiteJob::class);
});
