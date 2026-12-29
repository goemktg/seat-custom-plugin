<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * When SeAT last refreshed the assets or industry jobs of a character or corporation, one row each.
 * No foreign key to SeAT's tables: SeAT rewrites them.
 */
return new class extends Migration
{
    private const TABLE = 'custom_plugin_industry_refreshes';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }
        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_unicode_ci';
            $table->string('owner_kind', 11);
            $table->unsignedBigInteger('owner_id');
            $table->string('source', 6);
            $table->unsignedBigInteger('refreshed_at');
            $table->primary(['owner_kind', 'owner_id', 'source'], 'cp_industry_refreshes_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
