<?php

/*
 * Checks the Fuel tables against a real MySQL or MariaDB and runs FuelService on stand-ins for the SeAT tables it
 * reads: the migration (also run again and after a stopped run), the CHECK rules, keys and cascades, the fuel
 * numbers read from assets, the "added" mark and the settings save. It stays out of phpunit because it needs a
 * database server and illuminate/database. Run it against a scratch database (it drops and creates tables):
 *
 *   DB_HOST=... DB_NAME=... DB_USER=... DB_PASS=... AUTOLOAD=.../vendor/autoload.php php tests/Integration/fuel-schema.php
 *
 * Exit status 0 when every check passed.
 */

declare(strict_types=1);

require getenv('AUTOLOAD') ?: __DIR__ . '/../../vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    $prefix = 'Goemktg\\Seat\\SeatCustomPlugin\\';
    if (str_starts_with($class, $prefix)) {
        $file = __DIR__ . '/../../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

use Goemktg\Seat\SeatCustomPlugin\Services\Fuel\FuelService;
use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

$capsule = new Capsule();
$capsule->addConnection([
    'driver' => 'mysql', 'host' => getenv('DB_HOST') ?: '127.0.0.1', 'database' => getenv('DB_NAME') ?: 'seat',
    'username' => getenv('DB_USER') ?: 'root', 'password' => getenv('DB_PASS') ?: '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();
$app = new Container();
$app->instance('db', $capsule->getDatabaseManager());
$app->instance('db.schema', $capsule->getConnection()->getSchemaBuilder());
Facade::setFacadeApplication($app);
class_alias(\Illuminate\Support\Facades\DB::class, 'DB');
if (! function_exists('now')) {
    function now(): \Illuminate\Support\Carbon
    {
        return \Illuminate\Support\Carbon::now();
    }
}

$failed = 0;
function check(string $what, bool $ok): void
{
    global $failed;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
}
function refuses(callable $do): bool
{
    try {
        $do();
    } catch (\Illuminate\Database\QueryException) {
        return true;
    }

    return false;
}

$file = __DIR__ . '/../../src/database/migrations/2026_12_06_000001_create_custom_plugin_fuel_tables.php';
/** @var Migration $migration */
$migration = require $file;
$days = require __DIR__ . '/../../src/database/migrations/2026_12_06_000002_add_days_to_custom_plugin_fuel_settings.php';

DB::statement('SET FOREIGN_KEY_CHECKS = 0');
foreach (['custom_plugin_fuel_marks', 'custom_plugin_fuel_stock_systems', 'custom_plugin_fuel_settings', 'users', 'corporation_structures', 'corporation_assets',
    'character_assets', 'universe_structures', 'universe_stations', 'staStations', 'solar_systems'] as $t) {
    DB::statement("DROP TABLE IF EXISTS `$t`");
}
DB::statement('SET FOREIGN_KEY_CHECKS = 1');
DB::statement('CREATE TABLE users (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50)) ENGINE=InnoDB');
DB::statement('CREATE TABLE corporation_structures (structure_id BIGINT UNSIGNED PRIMARY KEY, corporation_id BIGINT UNSIGNED, type_id INT, system_id INT, fuel_expires DATETIME NULL, updated_at DATETIME)');
DB::statement('CREATE TABLE corporation_assets (item_id BIGINT UNSIGNED PRIMARY KEY, corporation_id BIGINT UNSIGNED, type_id INT, quantity BIGINT, location_id BIGINT UNSIGNED, location_flag VARCHAR(40), is_singleton TINYINT, updated_at DATETIME)');
DB::statement('CREATE TABLE character_assets (item_id BIGINT UNSIGNED PRIMARY KEY, character_id BIGINT UNSIGNED, type_id INT, quantity BIGINT, location_id BIGINT UNSIGNED, location_type VARCHAR(20), location_flag VARCHAR(40), is_singleton TINYINT, updated_at DATETIME)');
DB::statement('CREATE TABLE universe_structures (structure_id BIGINT UNSIGNED PRIMARY KEY, name VARCHAR(255), solar_system_id INT)');
DB::statement('CREATE TABLE universe_stations (station_id BIGINT UNSIGNED PRIMARY KEY, name VARCHAR(255), system_id INT)');
DB::statement('CREATE TABLE staStations (stationID BIGINT UNSIGNED PRIMARY KEY, stationName VARCHAR(255), solarSystemID INT)');
DB::statement('CREATE TABLE solar_systems (system_id INT PRIMARY KEY, name VARCHAR(100))');

$migration->up();
$days->up();
$migration->up();
$days->up();
check('the migrations run again without error', true);
check('days default to 61', (function (): bool {
    DB::table('custom_plugin_fuel_settings')->insert(['corporation_id' => 9]);
    $r = DB::table('custom_plugin_fuel_settings')->where('corporation_id', 9)->first();
    DB::table('custom_plugin_fuel_settings')->where('corporation_id', 9)->delete();
    return (int) $r->drill_days === 61 && (int) $r->structure_days === 61;
})());
foreach ([['drill_days', 0], ['drill_days', 366], ['structure_days', 0], ['structure_days', 366]] as [$col, $val]) {
    check("$col of $val is refused", refuses(fn () => DB::table('custom_plugin_fuel_settings')->insert(['corporation_id' => 9, $col => $val])));
}
check('1 and 365 are accepted', ! refuses(fn () => DB::table('custom_plugin_fuel_settings')->insert(['corporation_id' => 9, 'drill_days' => 1, 'structure_days' => 365])));
DB::table('custom_plugin_fuel_settings')->where('corporation_id', 9)->delete();
$days->down();
check('down removes both columns', ! Schema::hasColumn('custom_plugin_fuel_settings', 'drill_days') && ! Schema::hasColumn('custom_plugin_fuel_settings', 'structure_days'));
$days->down();
DB::table('custom_plugin_fuel_settings')->insert(['corporation_id' => 9]);
$days->up();
check('up after down fills existing rows with 61', (int) DB::table('custom_plugin_fuel_settings')->where('corporation_id', 9)->value('drill_days') === 61);
DB::table('custom_plugin_fuel_settings')->where('corporation_id', 9)->delete();
DB::statement('ALTER TABLE custom_plugin_fuel_settings DROP COLUMN structure_days');
$days->up();
check('a stopped run of the days migration is completed', Schema::hasColumn('custom_plugin_fuel_settings', 'structure_days'));
DB::statement('ALTER TABLE custom_plugin_fuel_marks DROP CONSTRAINT cp_fuel_marks_structure_check');
$migration->up();
check('a stopped run is completed by running again', refuses(fn () => DB::table('custom_plugin_fuel_marks')
    ->insert(['corporation_id' => 1, 'structure_id' => 0, 'marked_at' => '2026-01-01 00:00:00'])));
check('a reserve place of 0 is refused', refuses(fn () => DB::table('custom_plugin_fuel_settings')
    ->insert(['corporation_id' => 1, 'reserve_location_id' => 0])));
check('a system of 0 is refused', refuses(fn () => DB::table('custom_plugin_fuel_stock_systems')->insert(['corporation_id' => 1, 'system_id' => 0])));
$coll = DB::table('information_schema.tables')->whereRaw('table_schema = DATABASE()')->where('table_name', 'like', 'custom_plugin_fuel%')
    ->selectRaw('table_collation AS c')->pluck('c')->all();
check('all three use utf8mb4_unicode_ci', count($coll) === 3 && count(array_unique($coll)) === 1 && str_starts_with((string) $coll[0], 'utf8mb4_unicode_ci'));

DB::table('users')->insert([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
DB::table('custom_plugin_fuel_settings')->insert(['corporation_id' => 5, 'updated_by' => 2]);
DB::table('users')->where('id', 2)->delete();
check('deleting the user keeps the settings and clears the name', DB::table('custom_plugin_fuel_settings')->where('corporation_id', 5)->value('updated_by') === null);
DB::table('custom_plugin_fuel_settings')->where('corporation_id', 5)->delete();

// --- the service, on stand-in SeAT rows
$NOW = 1_800_000_000;
$at = static fn (int $t): string => gmdate('Y-m-d H:i:s', $t);
$corp = 77;
DB::table('solar_systems')->insert([['system_id' => 100, 'name' => 'Alpha'], ['system_id' => 200, 'name' => 'Beta']]);
DB::table('staStations')->insert(['stationID' => 60000001, 'stationName' => 'Alpha Station', 'solarSystemID' => 100]);
DB::table('universe_structures')->insert([
    ['structure_id' => 9001, 'name' => 'Drill One', 'solar_system_id' => 100], ['structure_id' => 9002, 'name' => 'Astra', 'solar_system_id' => 100],
    ['structure_id' => 9003, 'name' => 'Beta Drill', 'solar_system_id' => 200]]);
DB::table('corporation_structures')->insert([
    ['structure_id' => 9001, 'corporation_id' => $corp, 'type_id' => 81826, 'system_id' => 100, 'fuel_expires' => $at($NOW + 3 * 86400), 'updated_at' => $at($NOW - 600)],
    ['structure_id' => 9002, 'corporation_id' => $corp, 'type_id' => 35832, 'system_id' => 100, 'fuel_expires' => $at($NOW + 100 * 3600), 'updated_at' => $at($NOW - 600)],
    ['structure_id' => 9003, 'corporation_id' => $corp, 'type_id' => 81826, 'system_id' => 200, 'fuel_expires' => $at($NOW + 61 * 86400), 'updated_at' => $at($NOW - 600)],
    ['structure_id' => 9999, 'corporation_id' => 78, 'type_id' => 81826, 'system_id' => 100, 'fuel_expires' => $at($NOW + 86400), 'updated_at' => $at($NOW - 600)]]);
$asset = static fn (int $id, int $corpId, int $type, int $qty, int $loc, string $flag, int $single = 0): array => ['item_id' => $id, 'corporation_id' => $corpId, 'type_id' => $type,
    'quantity' => $qty, 'location_id' => $loc, 'location_flag' => $flag, 'is_singleton' => $single, 'updated_at' => $at($NOW - 300)];
DB::table('corporation_assets')->insert([
    $asset(1, $corp, 4051, 1000, 9002, 'StructureFuel'),                 // astra fuel bay
    $asset(2, $corp, 4246, 500, 9002, 'StructureFuel'),
    $asset(10, $corp, 27, 1, 60000001, 'OfficeFolder', 1),                 // office at Alpha Station
    $asset(11, $corp, 4051, 4000, 10, 'CorpSAG1'),                         // hangar fuel blocks
    $asset(12, $corp, 3, 1, 10, 'CorpSAG2', 1),                            // a container
    $asset(13, $corp, 81143, 100000, 12, 'Unlocked'),                      // gas inside it
    $asset(14, $corp, 4051, 999, 10, 'Deliveries'),                        // not a hangar division
    $asset(15, 78, 4051, 555, 60000001, 'CorpSAG1')]);                    // another corporation
DB::table('character_assets')->insert([
    ['item_id' => 21, 'character_id' => 301, 'type_id' => 4051, 'quantity' => 2000, 'location_id' => 200, 'location_type' => 'solar_system', 'location_flag' => 'Hangar', 'is_singleton' => 0, 'updated_at' => $at($NOW)],
    ['item_id' => 22, 'character_id' => 999, 'type_id' => 4051, 'quantity' => 7777, 'location_id' => 200, 'location_type' => 'solar_system', 'location_flag' => 'Hangar', 'is_singleton' => 0, 'updated_at' => $at($NOW)]]);

$svc = new FuelService(new Locations());
$svc->saveSettings($corp, 60000001, [100], 1);
$v = $svc->view($corp, [301], true, $NOW);
$by = array_column($v['rows'], null, 'system');
check('two systems of this corporation, the other corporation left out', array_keys($by) === ['Alpha', 'Beta']);
check('the structures of a system are sorted by time left', array_column($by['Alpha']['details'], 'name') === ['Drill One', 'Astra']);
$drill = $by['Alpha']['details'][0];
check('a drill 3 days out needs most of a refill', $drill['needsResupply'] && $drill['blocksToAdd'] === (int) ceil(7500 * (58 / 61)));
$astra = $by['Alpha']['details'][1];
check('a structure takes its burn rate from the fuel bay (all block types summed)', $astra['burnPerHour'] > 0 && $astra['current'] === 1500);
check('corporation hangar stock counts division flags and containers only', $by['Alpha']['blocks']['current'] === 4000 && $by['Alpha']['gas']['current'] === 100000);
check('Alpha reads the corporation hangars, Beta the viewer\'s characters', $by['Alpha']['source'] === 'corporation' && $by['Beta']['source'] === 'you' && $by['Beta']['blocks']['current'] === 2000);
check('the reserve is the hangars at the chosen place', $v['reserve'] !== null && $v['reserve']['blocks']['current'] === 4000);
$noAssets = $svc->view($corp, [301], false, $NOW);
check('without the asset permission no hangar stock and no burn rate', $noAssets['rows'][0]['blocks'] === null && $noAssets['reserve'] === null
    && $noAssets['rows'][0]['details'][1]['burnUnknown'] === true);

check('the mark is refused for a structure with plenty of fuel', $svc->mark($corp, 9003, 1, $NOW) !== null);
check('the mark is taken for a due structure', $svc->mark($corp, 9001, 1, $NOW) === null);
$first = DB::table('custom_plugin_fuel_marks')->where('structure_id', 9001)->first();
DB::table('corporation_structures')->where('structure_id', 9001)->update(['fuel_expires' => $at($NOW + 4 * 86400)]);
$svc->mark($corp, 9001, 2, $NOW + 60);
check('a second click keeps the first baseline and only one row', DB::table('custom_plugin_fuel_marks')->where('structure_id', 9001)->count() === 1
    && DB::table('custom_plugin_fuel_marks')->where('structure_id', 9001)->value('baseline_expires') === $first->baseline_expires);
$v2 = $svc->view($corp, [301], true, $NOW + 120);
check('a later expiry of an hour or more settles the mark', array_column($v2['rows'], null, 'system')['Alpha']['details'][0]['mark'] === null
    && DB::table('custom_plugin_fuel_marks')->where('structure_id', 9001)->count() === 0);
DB::table('custom_plugin_fuel_marks')->insert(['corporation_id' => $corp, 'structure_id' => 9002, 'marked_at' => $at($NOW - 49 * 3600), 'baseline_expires' => null]);
$svc->view($corp, [301], true, $NOW);
check('a mark older than two days is cleared when the page opens', DB::table('custom_plugin_fuel_marks')->where('structure_id', 9002)->count() === 0);

$svc->saveSettings($corp, null, [200, 100, 200], 1);
check('saving the settings replaces the list and drops duplicates', $svc->settings($corp) == ['reserveLocationId' => null, 'systems' => [100, 200], 'drillDays' => 61, 'structureDays' => 61]);
$beforeDrill = array_column($svc->view($corp, [], true, $NOW)['rows'], null, 'system')['Alpha']['details'];
$svc->saveSettings($corp, null, [100], 1, 30, 90);
check('the days are saved and read back', $svc->settings($corp)['drillDays'] === 30 && $svc->settings($corp)['structureDays'] === 90);
$afterRow = array_column($svc->view($corp, [], true, $NOW)['rows'], null, 'system')['Alpha'];
$byId = array_column($afterRow['details'], null, 'structureId');
$beforeById = array_column($beforeDrill, null, 'structureId');
check('fewer drill days ask for less fuel', $byId[9001]['blocksToAdd'] < $beforeById[9001]['blocksToAdd'] && $byId[9001]['blocksToAdd'] === (int) ceil(7500 * (30 - $byId[9001]['remainingDays']) / 61));
check('more structure days ask for more fuel', $byId[9002]['target'] > $beforeById[9002]['target'] || $beforeById[9002]['burnUnknown']);
check('a day count out of range is not saved', (function () use ($svc, $corp): bool {
    try {
        $svc->saveSettings($corp, null, [100], 1, 0, 90);
    } catch (\InvalidArgumentException) {
        return $svc->settings($corp)['drillDays'] === 30;
    }
    return false;
})());

echo $failed === 0 ? "all passed\n" : "$failed FAILED\n";
exit($failed === 0 ? 0 : 1);
