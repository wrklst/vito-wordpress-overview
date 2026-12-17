<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SchemaManager
{
    public const string TABLE = 'wordpress_overview_sites';

    /** Checked once per process: this runs on every request of the plugin. */
    private static bool $ready = false;

    public function ensureInstalled(): void
    {
        if (self::$ready) {
            return;
        }

        if (Schema::hasTable(self::TABLE)) {
            $this->addMissingColumns();
            self::$ready = true;

            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('site_id')->unique();
            $table->unsignedBigInteger('server_id')->index();
            $table->string('status')->default('pending')->index();
            $table->string('wp_version')->nullable();
            $table->string('core_update_version')->nullable();
            $table->string('core_update_type')->nullable();
            $table->string('php_version')->nullable();
            $table->string('site_url')->nullable();
            $table->unsignedInteger('plugin_updates')->default(0);
            $table->unsignedInteger('theme_updates')->default(0);
            $table->longText('plugins')->nullable();
            $table->longText('themes')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        $this->addMissingColumns();
        self::$ready = true;
    }

    /**
     * Columns that came with later versions. A plugin has no migrations Vito would run on an update, so the table
     * is brought up to date here.
     */
    private function addMissingColumns(): void
    {
        $missing = array_diff(['update_status', 'update_log', 'update_started_at', 'update_finished_at', 'bulk_excluded', 'images', 'images_checked_at'], Schema::getColumnListing(self::TABLE));

        if ($missing === []) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) use ($missing): void {
            foreach ($missing as $column) {
                match ($column) {
                    'update_status' => $table->string('update_status')->nullable(),
                    'update_log' => $table->text('update_log')->nullable(),
                    'update_started_at' => $table->timestamp('update_started_at')->nullable(),
                    'update_finished_at' => $table->timestamp('update_finished_at')->nullable(),
                    'bulk_excluded' => $table->boolean('bulk_excluded')->default(false),
                    'images' => $table->text('images')->nullable(),
                    'images_checked_at' => $table->timestamp('images_checked_at')->nullable(),
                };
            }
        });
    }

    public static function forget(): void
    {
        self::$ready = false;
    }

    public function uninstall(): void
    {
        if ((bool) config('wordpress-overview.drop_tables_on_uninstall', false)) {
            Schema::dropIfExists(self::TABLE);
            self::$ready = false;
        }
    }
}
