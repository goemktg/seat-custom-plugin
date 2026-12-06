<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Fuel page: days of fuel to fill to, per corporation. The default 61 equals FuelRules::TARGET_DAYS.
 * The CHECKs go on after the columns exist, so rows already there are checked too.
 * MySQL before 8.0.16 does not enforce CHECK; the settings form validates the range as well.
 */
return new class extends Migration
{
    private const SETTINGS = 'custom_plugin_fuel_settings';
    private const DRILL = 'cp_fuel_settings_drill_days_check';
    private const STRUCTURE = 'cp_fuel_settings_structure_days_check';

    public function up(): void
    {
        if (! Schema::hasTable(self::SETTINGS)) {
            return;
        }
        foreach (['drill_days', 'structure_days'] as $column) {
            if (! Schema::hasColumn(self::SETTINGS, $column)) {
                Schema::table(self::SETTINGS, function (Blueprint $table) use ($column) {
                    $table->unsignedSmallInteger($column)->default(61);
                });
            }
        }
        $this->addCheck(self::DRILL, '`drill_days` BETWEEN 1 AND 365');
        $this->addCheck(self::STRUCTURE, '`structure_days` BETWEEN 1 AND 365');
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::SETTINGS)) {
            return;
        }
        $this->dropCheck(self::DRILL);
        $this->dropCheck(self::STRUCTURE);
        $columns = array_values(array_filter(['drill_days', 'structure_days'], static fn (string $c): bool => Schema::hasColumn(self::SETTINGS, $c)));
        if ($columns !== []) {
            Schema::table(self::SETTINGS, function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }

    private function exists(string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->whereRaw('constraint_schema = DATABASE()')
            ->where('table_name', DB::getTablePrefix() . self::SETTINGS)
            ->where('constraint_name', $name)
            ->exists();
    }

    private function addCheck(string $name, string $condition): void
    {
        if (! $this->exists($name)) {
            $table = DB::getTablePrefix() . self::SETTINGS;
            DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `$name` CHECK ($condition)");
        }
    }

    private function dropCheck(string $name): void
    {
        if ($this->exists($name)) {
            $table = DB::getTablePrefix() . self::SETTINGS;
            // MariaDB drops a CHECK as a constraint; MySQL 8.0.16+ has its own CHECK clause
            $clause = str_contains((string) DB::selectOne('SELECT VERSION() AS v')->v, 'MariaDB') ? 'DROP CONSTRAINT' : 'DROP CHECK';
            DB::statement("ALTER TABLE `$table` $clause `$name`");
        }
    }
};
