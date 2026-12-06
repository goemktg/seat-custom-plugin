<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Fuel page: per-corporation choices and the "added" marks.
 * No foreign key to SeAT's corporation or structure tables: SeAT rewrites those on every refresh.
 */
return new class extends Migration
{
    private const SETTINGS = 'custom_plugin_fuel_settings';
    private const SYSTEMS = 'custom_plugin_fuel_stock_systems';
    private const MARKS = 'custom_plugin_fuel_marks';

    public function up(): void
    {
        if (! Schema::hasTable(self::SETTINGS)) {
            Schema::create(self::SETTINGS, function (Blueprint $table) {
                $this->base($table);
                $table->unsignedBigInteger('corporation_id')->primary();
                // station or structure whose corporation hangars are the reserve stock
                $table->unsignedBigInteger('reserve_location_id')->nullable();
                $table->unsignedInteger('updated_by')->nullable();
                $table->timestamps();

                $table->foreign('updated_by', 'cp_fuel_settings_user_foreign')->references('id')->on('users')->nullOnDelete();
            });
        }
        if (! Schema::hasTable(self::SYSTEMS)) {
            Schema::create(self::SYSTEMS, function (Blueprint $table) {
                $this->base($table);
                $table->unsignedBigInteger('corporation_id');
                $table->unsignedInteger('system_id');
                $table->primary(['corporation_id', 'system_id'], 'cp_fuel_stock_systems_primary');
            });
        }
        if (! Schema::hasTable(self::MARKS)) {
            Schema::create(self::MARKS, function (Blueprint $table) {
                $this->base($table);
                $table->bigIncrements('id');
                $table->unsignedBigInteger('corporation_id');
                $table->unsignedBigInteger('structure_id');
                $table->unsignedInteger('marked_by')->nullable();
                // plain datetimes (UTC, set by the app): no automatic update on a later change
                $table->dateTime('marked_at');
                $table->dateTime('baseline_expires')->nullable();
                $table->timestamps();

                $table->unique(['corporation_id', 'structure_id'], 'cp_fuel_marks_corp_structure_unique');
                $table->index('marked_at', 'cp_fuel_marks_marked_at_index');
                $table->foreign('marked_by', 'cp_fuel_marks_user_foreign')->references('id')->on('users')->nullOnDelete();
            });
        }

        $this->addCheck(self::SETTINGS, 'cp_fuel_settings_location_check', '`reserve_location_id` IS NULL OR `reserve_location_id` > 0');
        $this->addCheck(self::SYSTEMS, 'cp_fuel_stock_systems_system_check', '`system_id` > 0');
        $this->addCheck(self::MARKS, 'cp_fuel_marks_structure_check', '`structure_id` > 0');
    }

    public function down(): void
    {
        Schema::dropIfExists(self::MARKS);
        Schema::dropIfExists(self::SYSTEMS);
        Schema::dropIfExists(self::SETTINGS);
    }

    private function base(Blueprint $table): void
    {
        $table->engine = 'InnoDB';
        $table->charset = 'utf8mb4';
        $table->collation = 'utf8mb4_unicode_ci';
    }

    private function addCheck(string $tableName, string $name, string $condition): void
    {
        $exists = DB::table('information_schema.table_constraints')
            ->whereRaw('constraint_schema = DATABASE()')
            ->where('table_name', DB::getTablePrefix() . $tableName)
            ->where('constraint_name', $name)
            ->exists();
        if (! $exists) {
            $table = DB::getTablePrefix() . $tableName;
            DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `$name` CHECK ($condition)");
        }
    }
};
