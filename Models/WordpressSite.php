<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Models;

use App\Models\Site;
use App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database\SchemaManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What the last check found out about one Vito site.
 *
 * @property int $id
 * @property int $site_id
 * @property int $server_id
 * @property string $status
 * @property ?string $wp_version
 * @property ?string $core_update_version
 * @property ?string $core_update_type
 * @property ?string $php_version
 * @property ?string $site_url
 * @property int $plugin_updates
 * @property int $theme_updates
 * @property ?array<int, array<string, mixed>> $plugins
 * @property ?array<int, array<string, mixed>> $themes
 * @property ?string $error
 * @property ?Carbon $checked_at
 * @property ?Site $site
 */
class WordpressSite extends Model
{
    public const string PENDING = 'pending';

    public const string CHECKING = 'checking';

    public const string CHECKED = 'checked';

    public const string NOT_WORDPRESS = 'not_wordpress';

    public const string FAILED = 'failed';

    protected $table = SchemaManager::TABLE;

    protected $guarded = [];

    /**
     * @return BelongsTo<Site, $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isWordpress(): bool
    {
        return $this->wp_version !== null && $this->status !== self::NOT_WORDPRESS;
    }

    public function isOutdated(): bool
    {
        return $this->isWordpress() && ($this->core_update_version !== null || $this->plugin_updates > 0 || $this->theme_updates > 0);
    }

    public function isStale(): bool
    {
        return $this->checked_at === null || $this->checked_at->lt(now()->subHours((int) config('wordpress-overview.stale_after_hours', 6)));
    }

    /**
     * The plugins or themes that have an update waiting.
     *
     * @return list<array<string, mixed>>
     */
    public function outdated(string $kind): array
    {
        return array_values(array_filter($this->{$kind} ?? [], fn (array $item): bool => ($item['update'] ?? '') === 'available'));
    }

    /**
     * Everything that is waiting, as keys that tell one waiting update from another.
     *
     * @return array<string, string> Key => description, such as "plugin:woocommerce:9.1.2" => "WooCommerce 9.1.2".
     */
    public function waiting(): array
    {
        $waiting = $this->core_update_version ? ["core:{$this->core_update_version}" => "WordPress {$this->core_update_version}"] : [];

        foreach (['plugin' => 'plugins', 'theme' => 'themes'] as $kind => $attribute) {
            foreach ($this->outdated($attribute) as $item) {
                $waiting["{$kind}:{$item['name']}:".($item['update_version'] ?? '')] = ($item['title'] ?? $item['name']).' '.($item['update_version'] ?? '');
            }
        }

        return $waiting;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'plugins' => 'array',
            'themes' => 'array',
            'plugin_updates' => 'integer',
            'theme_updates' => 'integer',
            'checked_at' => 'datetime',
        ];
    }
}
