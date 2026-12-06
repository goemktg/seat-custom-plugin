<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * No longer used: the setting was removed when ships began to be numbered by the number in their name.
 * The table stays so nothing is lost.
 *
 * Hangar Check: how ships in a hangar division are put in order to number them, per corporation.
 * No row means the default (type). No foreign key to SeAT's corporation table: SeAT rewrites it on every refresh.
 * MySQL before 8.0.16 does not enforce CHECK; the settings form validates the value too, and the reader
 * falls back to the default for any other value.
 */
return new class extends Migration
{
    private const TABLE = 'custom_plugin_hangar_settings';
    private const CHECK = 'cp_hangar_settings_ship_order_check';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';
                $table->unsignedBigInteger('corporation_id')->primary();
                $table->string('ship_order', 16)->default('type');
                $table->unsignedInteger('updated_by')->nullable();
                $table->timestamps();

                $table->foreign('updated_by', 'cp_hangar_settings_user_foreign')->references('id')->on('users')->nullOnDelete();
            });
        }
        $this->addCheck();
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    private function addCheck(): void
    {
        $exists = DB::table('information_schema.table_constraints')
            ->whereRaw('constraint_schema = DATABASE()')
            ->where('table_name', DB::getTablePrefix() . self::TABLE)
            ->where('constraint_name', self::CHECK)
            ->exists();
        if (! $exists) {
            $table = DB::getTablePrefix() . self::TABLE;
            DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `" . self::CHECK . "` CHECK (`ship_order` IN ('type','name','item_id'))");
        }
    }
};
