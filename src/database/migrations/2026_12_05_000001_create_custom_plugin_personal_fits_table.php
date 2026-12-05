<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * My Stock: one line per fit a SeAT user keeps track of, with the user's own target.
 * A line is either the user's own fit (EFT and holds stored here) or a pointer to a corporation fit
 * (its content is read from that fit, so it follows changes there). Deleting the corporation fit deletes
 * the pointing lines.
 *
 * A new table only, so it takes no lock on existing data. Safe to run again after a stopped run:
 * each step is skipped when already done. down() drops the table.
 */
return new class extends Migration
{
    private const TABLE = 'custom_plugin_personal_fits';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            Schema::create(self::TABLE, function (Blueprint $table) {
                $table->engine = 'InnoDB';
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_unicode_ci';

                $table->bigIncrements('id');
                $table->unsignedInteger('user_id');
                // set: a pointer to a corporation fit, the own columns stay empty
                $table->unsignedBigInteger('corp_fit_id')->nullable();
                // own fit only. The doctrine is an empty string: a personal fit has none.
                $table->string('doctrine', 100)->nullable();
                $table->string('fit_name', 100)->nullable();
                $table->unsignedInteger('ship_type_id')->nullable();
                $table->text('eft')->nullable();
                $table->json('bays')->nullable();
                $table->json('container')->nullable();
                $table->unsignedInteger('target')->default(0);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();

                // the same corporation fit twice
                $table->unique(['user_id', 'corp_fit_id'], 'cp_personal_fits_user_corp_fit_unique');
                // an own fit is paired with a ship by hull and name; a pointer line has NULLs here, so
                // it is not covered: the app checks pointer lines against own ones under a per-user lock
                $table->unique(['user_id', 'ship_type_id', 'fit_name'], 'cp_personal_fits_user_hull_name_unique');
                $table->index('corp_fit_id', 'cp_personal_fits_corp_fit_index');

                $table->foreign('user_id', 'cp_personal_fits_user_foreign')
                    ->references('id')->on('users')->cascadeOnDelete();
                $table->foreign('corp_fit_id', 'cp_personal_fits_corp_fit_foreign')
                    ->references('id')->on('custom_plugin_doctrine_fits')->cascadeOnDelete();
            });
        }

        $this->addCheck('cp_personal_fits_shape_check',
            '(`corp_fit_id` IS NOT NULL AND `doctrine` IS NULL AND `fit_name` IS NULL AND `ship_type_id` IS NULL'
            . ' AND `eft` IS NULL AND `bays` IS NULL AND `container` IS NULL)'
            . ' OR (`corp_fit_id` IS NULL AND `doctrine` IS NOT NULL AND `fit_name` IS NOT NULL AND `ship_type_id` IS NOT NULL AND `eft` IS NOT NULL)');
        $this->addCheck('cp_personal_fits_target_check', '`target` IS NOT NULL AND `target` BETWEEN 0 AND 10000');
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }

    private function addCheck(string $name, string $condition): void
    {
        $exists = DB::table('information_schema.table_constraints')
            ->whereRaw('constraint_schema = DATABASE()')
            ->where('table_name', DB::getTablePrefix() . self::TABLE)
            ->where('constraint_name', $name)
            ->exists();
        if (! $exists) {
            $table = DB::getTablePrefix() . self::TABLE;
            DB::statement("ALTER TABLE `$table` ADD CONSTRAINT `$name` CHECK ($condition)");
        }
    }
};
