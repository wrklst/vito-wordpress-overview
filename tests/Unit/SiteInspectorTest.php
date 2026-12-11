<?php

use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Inspector\SiteInspector;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models\WordpressSite;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    (new Plugin)->boot();
});

function wpoOutput(array $sections): string
{
    return collect($sections)->map(fn (string $body, string $name): string => "###wpo:{$name}\n{$body}")->implode("\n")."\n###wpo:end\n";
}

test('versions and waiting updates are read from the output of wp-cli', function (): void {
    $attributes = (new SiteInspector)->parse(wpoOutput([
        'core_version' => '6.8.1',
        'core_updates' => 'PHP Notice: something a plugin printed'."\n".'[{"version":"6.8.3","update_type":"minor"},{"version":"6.9","update_type":"major"}]',
        'plugins' => '[{"name":"woocommerce","title":"WooCommerce","status":"active","version":"9.0.0","update":"available","update_version":"9.1.2","auto_update":"off"},{"name":"akismet","title":"Akismet","status":"inactive","version":"5.3","update":"none","update_version":"","auto_update":"on"}]',
        'themes' => '[{"name":"storefront","title":"Storefront","status":"active","version":"4.5","update":"available","update_version":"4.6","auto_update":"off"}]',
        'url' => 'https://shop.example',
        'php' => '8.4.1',
    ]), $this->site);

    expect($attributes)
        ->status->toBe(WordpressSite::CHECKED)
        ->wp_version->toBe('6.8.1')
        ->core_update_version->toBe('6.9')
        ->core_update_type->toBe('major')
        ->php_version->toBe('8.4.1')
        ->site_url->toBe('https://shop.example')
        ->plugin_updates->toBe(1)
        ->theme_updates->toBe(1)
        ->and($attributes['plugins'])->toHaveCount(2);
});

test('sections are told apart when wp-cli ends its output without a line break', function (): void {
    $attributes = (new SiteInspector)->parse(
        "###wpo:core_version\n6.8.1\n###wpo:core_updates\n[]###wpo:plugins\n".'[{"name":"akismet","update":"available","update_version":"5.4","version":"5.3"}]'."###wpo:themes\n[]###wpo:url\nhttps://shop.example\n###wpo:php\n8.4.1\n###wpo:end\n",
        $this->site,
    );

    expect($attributes)->status->toBe(WordpressSite::CHECKED)->plugin_updates->toBe(1)->site_url->toBe('https://shop.example');
});

test('a site without wordpress is recognised as such', function (): void {
    expect((new SiteInspector)->parse("###wpo:not_wordpress\n", $this->site)['status'])->toBe(WordpressSite::NOT_WORDPRESS);
});

test('output without a wordpress version counts as a failed check', function (string $output): void {
    $attributes = (new SiteInspector)->parse($output, $this->site);

    expect($attributes['status'])->toBe(WordpressSite::FAILED)->and($attributes['error'])->not->toBeEmpty();
})->with([
    'database unreachable' => [wpoOutput(['core_version' => 'Error: Error establishing a database connection.'])],
    'cut off' => ["###wpo:core_version\n6.8.1\n"],
    'directory missing' => ["###wpo:missing\n"],
    'no wp-cli' => ["###wpo:no_wp_cli\n"],
]);

test('the script runs wp-cli read-only, without loading plugins or themes, in the directory of the site', function (): void {
    $this->site->update(['path' => '/home/vito/shop.example', 'web_directory' => 'public', 'php_version' => '8.4']);

    $script = (new SiteInspector)->script($this->site->refresh());

    expect($script)
        ->toContain("cd '/home/vito/shop.example/public'")
        ->toContain('--skip-plugins --skip-themes')
        ->toContain('/usr/bin/php8.4')
        ->not->toContain(' update ')
        ->not->toContain('sudo');
});
