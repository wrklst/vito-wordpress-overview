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
 * @property ?string $update_status
 * @property ?string $update_log
 * @property ?Carbon $update_started_at
 * @property ?Carbon $update_finished_at
 * @property bool $bulk_excluded
 * @property ?array{checked: int, count: int, images: list<array{id: int, missing: list<string>, post: int}>, lost?: int, lost_images?: list<array{id: int, post: int}>} $images Article images whose sizes are incomplete, and those whose file is gone.
 * @property ?Carbon $images_checked_at
 * @property ?Site $site
 */
class WordpressSite extends Model
{
    public const string PENDING = 'pending';

    public const string CHECKING = 'checking';

    public const string CHECKED = 'checked';

    public const string NOT_WORDPRESS = 'not_wordpress';

    public const string FAILED = 'failed';

    public const string UPDATING = 'updating';

    public const string UPDATE_DONE = 'done';

    public const string UPDATE_FAILED = 'failed';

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

    /**
     * How many article images lack a size the theme makes, as of the last check.
     */
    public function brokenImages(): int
    {
        return $this->isWordpress() ? (int) ($this->images['count'] ?? 0) : 0;
    }

    /**
     * How many article images have lost their file, as of the last check: no repair brings them back, a person has
     * to put the image into the article again.
     */
    public function lostImages(): int
    {
        return $this->isWordpress() ? (int) ($this->images['lost'] ?? 0) : 0;
    }

    public function isOutdated(): bool
    {
        return $this->isWordpress() && ($this->core_update_version !== null || $this->plugin_updates > 0 || $this->theme_updates > 0);
    }

    /**
     * An update that was started and has not reported back. After twenty minutes it counts as lost, so a site
     * cannot stay locked by a worker that died.
     */
    public function isUpdating(): bool
    {
        return $this->update_status === self::UPDATING
            && ($this->update_started_at === null || $this->update_started_at->gt(now()->subMinutes(20)));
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
            'update_started_at' => 'datetime',
            'update_finished_at' => 'datetime',
            'bulk_excluded' => 'boolean',
            'images' => 'array',
            'images_checked_at' => 'datetime',
        ];
    }
}
