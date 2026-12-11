<?php

namespace App\Vito\Plugins\Wrklst\VitoWordpressOverview\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class SchemaManager
{
    public const string TABLE = 'wordpress_overview_sites';

    public function ensureInstalled(): void
    {
        if (Schema::hasTable(self::TABLE)) {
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
    }

    public function uninstall(): void
    {
        if ((bool) config('wordpress-overview.drop_tables_on_uninstall', false)) {
            Schema::dropIfExists(self::TABLE);
        }
    }
}
