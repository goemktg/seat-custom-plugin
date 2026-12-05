<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Systems a SeAT user counts ships and stock in (My Stock).
 *
 * A new table only. Safe to run again after a stopped run. down() drops the table.
 */
return new class extends Migration
{
    private const TABLE = 'custom_plugin_personal_stock_systems';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';

            $table->unsignedInteger('user_id');
            $table->unsignedInteger('system_id');

            $table->primary(['user_id', 'system_id'], 'cp_personal_systems_primary');
            $table->foreign('user_id', 'cp_personal_systems_user_foreign')
                ->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
