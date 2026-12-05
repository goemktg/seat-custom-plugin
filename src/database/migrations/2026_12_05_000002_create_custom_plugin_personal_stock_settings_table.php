<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * My Stock settings of one SeAT user: whether the system a character is in right now also counts,
 * and one corporation hangar division whose stock is taken off what is still to be acquired.
 *
 * A new table only. Safe to run again after a stopped run. down() drops the table.
 */
return new class extends Migration
{
    private const TABLE = 'custom_plugin_personal_stock_settings';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';

                $table->unsignedInteger('user_id')->primary();
                $table->boolean('include_current_system')->default(true);
                // the three hangar columns are all set or all empty
                $table->unsignedBigInteger('corp_hangar_corporation_id')->nullable();
                $table->unsignedBigInteger('corp_hangar_location_id')->nullable();
                $table->unsignedTinyInteger('corp_hangar_division')->nullable();
                $table->timestamps();

                $table->foreign('user_id', 'cp_personal_settings_user_foreign')
                    ->references('id')->on('users')->cascadeOnDelete();
            });
        }

        $name = 'cp_personal_settings_hangar_check';
        $exists = DB::table('information_schema.table_constraints')
            ->whereRaw('constraint_schema = DATABASE()')
            ->where('table_name', DB::getTablePrefix() . self::TABLE)
            ->where('constraint_name', $name)
            ->exists();
        if (! $exists) {
            $table = DB::getTablePrefix() . self::TABLE;
            DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `$name` CHECK ("
                . '(`corp_hangar_corporation_id` IS NULL AND `corp_hangar_location_id` IS NULL AND `corp_hangar_division` IS NULL)'
                . ' OR (`corp_hangar_corporation_id` IS NOT NULL AND `corp_hangar_location_id` IS NOT NULL AND `corp_hangar_division` IS NOT NULL AND `corp_hangar_division` BETWEEN 1 AND 7))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};
