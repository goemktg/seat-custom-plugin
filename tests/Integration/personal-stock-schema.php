<?php

/*
 * Checks the three My Stock tables against a real MySQL or MariaDB: the migrations (also run again and after a
 * stopped run), the CHECK rules, the unique keys and the cascades, and what happens to personal lines when a
 * corporation fit is deleted or moved. It stays out of phpunit because it needs a database server and
 * illuminate/database. Run it against a scratch database (it drops and creates tables):
 *
 *   DB_HOST=... DB_NAME=... DB_USER=... DB_PASS=... php tests/Integration/personal-stock-schema.php
 *
 * Exit status 0 when every check passed.
 */

declare(strict_types=1);

require getenv('AUTOLOAD') ?: __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../../src/Models/PersonalFit.php';
require __DIR__ . '/../../src/Models/PersonalStockSettings.php';

use Goemktg\Seat\SeatCustomPlugin\Models\PersonalFit;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Container\Container;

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

function refuses(callable $do, ?int $driverCode = null): bool
{
    try {
        $do();
    } catch (\Illuminate\Database\QueryException $e) {
        $code = (int) ($e->errorInfo[1] ?? 0);
        // a CHECK refusal is 4025 on MariaDB and 3819 on MySQL
        return $driverCode === null || $code === $driverCode || ($driverCode === 4025 && $code === 3819);
    }

    return false;
}

$migrations = __DIR__ . '/../../src/database/migrations/';
function migration(string $file): Migration
{
    global $migrations;

    return require $migrations . $file;
}

// a stand-in for what SeAT already has
DB::statement('SET FOREIGN_KEY_CHECKS = 0');
foreach (['custom_plugin_personal_stock_systems', 'custom_plugin_personal_stock_settings', 'custom_plugin_personal_fits', 'custom_plugin_doctrine_fit_stock_entries', 'custom_plugin_doctrine_fits', 'users'] as $t) {
    DB::statement("DROP TABLE IF EXISTS `$t`");
}
DB::statement('SET FOREIGN_KEY_CHECKS = 1');
DB::statement('CREATE TABLE users (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50)) ENGINE=InnoDB');
migration('2026_11_12_000002_create_custom_plugin_doctrine_fits_table.php')->up();

$names = ['2026_12_05_000001_create_custom_plugin_personal_fits_table.php', '2026_12_05_000002_create_custom_plugin_personal_stock_settings_table.php', '2026_12_05_000003_create_custom_plugin_personal_stock_systems_table.php'];
foreach ($names as $file) {
    migration($file)->up();
}
// run again: nothing breaks, nothing is added twice
$again = true;
try {
    foreach ($names as $file) {
        migration($file)->up();
    }
} catch (\Throwable $e) {
    $again = false;
    echo $e->getMessage() . "\n";
}
check('migrations run again without error', $again);

// a run that stopped after creating the table but before the CHECK rules
DB::statement('ALTER TABLE custom_plugin_personal_fits DROP CONSTRAINT cp_personal_fits_target_check');
migration($names[0])->up();
check('a stopped run is completed by running again', refuses(fn () => DB::table('custom_plugin_personal_fits')->insert(
    ['user_id' => 1, 'corp_fit_id' => null, 'doctrine' => '', 'fit_name' => 'x', 'ship_type_id' => 1, 'eft' => 'e', 'target' => 10001]), 4025));

$checks = DB::table('information_schema.table_constraints')->whereRaw('constraint_schema = DATABASE()')->where('constraint_type', 'CHECK')
    ->where('table_name', 'like', 'custom_plugin_personal%')->where('constraint_name', 'like', 'cp\\_%')->selectRaw('constraint_name AS cname')->pluck('cname')->all();
sort($checks);
check('the three named CHECK rules exist', $checks === ['cp_personal_fits_shape_check', 'cp_personal_fits_target_check', 'cp_personal_settings_hangar_check']);
$engines = DB::table('information_schema.tables')->whereRaw('table_schema = DATABASE()')->where('table_name', 'like', 'custom_plugin_personal%')->selectRaw('table_name AS tname, table_collation AS tcoll')->pluck('tcoll', 'tname')->all();
check('all three use utf8mb4_unicode_ci', count($engines) === 3 && count(array_unique($engines)) === 1 && str_starts_with((string) reset($engines), 'utf8mb4_unicode_ci'));

DB::table('users')->insert([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']]);
$now = now();
$fitId = DB::table('custom_plugin_doctrine_fits')->insertGetId(['corporation_id' => 7, 'doctrine' => 'D', 'fit_name' => 'Corp A', 'ship_type_id' => 47271, 'eft' => '[Leshak, Corp A]', 'created_at' => $now, 'updated_at' => $now]);
$fit2Id = DB::table('custom_plugin_doctrine_fits')->insertGetId(['corporation_id' => 7, 'doctrine' => 'D', 'fit_name' => 'Corp B', 'ship_type_id' => 47271, 'eft' => '[Leshak, Corp B]', 'created_at' => $now, 'updated_at' => $now]);

$own = fn (int $user, string $name, int $hull = 47271, int $target = 1): array => ['user_id' => $user, 'corp_fit_id' => null, 'doctrine' => '', 'fit_name' => $name, 'ship_type_id' => $hull, 'eft' => "[x, $name]", 'target' => $target, 'created_at' => $now, 'updated_at' => $now];
$link = fn (int $user, int $fit, int $target = 1): array => ['user_id' => $user, 'corp_fit_id' => $fit, 'target' => $target, 'created_at' => $now, 'updated_at' => $now];
$fits = fn () => DB::table('custom_plugin_personal_fits');

check('an own fit is stored', ! refuses(fn () => $fits()->insert($own(1, 'Mine'))));
check('a pointer line is stored', ! refuses(fn () => $fits()->insert($link(1, $fitId, 3))));
check('a pointer line may not carry own columns', refuses(fn () => $fits()->insert($link(1, $fit2Id) + ['fit_name' => 'x']), 4025));
check('an own fit needs a name, hull and EFT', refuses(fn () => $fits()->insert(['user_id' => 2, 'corp_fit_id' => null, 'doctrine' => '', 'fit_name' => null, 'ship_type_id' => 1, 'eft' => 'e', 'created_at' => $now, 'updated_at' => $now]), 4025));
check('a line with neither side is refused', refuses(fn () => $fits()->insert(['user_id' => 2, 'created_at' => $now, 'updated_at' => $now]), 4025));
check('a target above 10000 is refused', refuses(fn () => $fits()->insert($own(2, 'Big', 47271, 10001)), 4025));
check('a target of 10000 is accepted', ! refuses(fn () => $fits()->insert($own(2, 'Max', 47271, 10000))));
check('the same corporation fit twice is refused', refuses(fn () => $fits()->insert($link(1, $fitId)), 1062));
check('another user may point at the same fit', ! refuses(fn () => $fits()->insert($link(2, $fitId, 9))));
check('the same hull and name twice is refused', refuses(fn () => $fits()->insert($own(1, 'Mine')), 1062));
check('the same hull and name differing by case is refused (collation)', refuses(fn () => $fits()->insert($own(1, 'MINE')), 1062));
check('the same name on another hull is accepted', ! refuses(fn () => $fits()->insert($own(1, 'Mine', 11993))));
check('the same name of another user is accepted', ! refuses(fn () => $fits()->insert($own(2, 'Mine'))));
check('a line of an unknown corporation fit is refused', refuses(fn () => $fits()->insert($link(2, 999999)), 1452));
check('a line of an unknown user is refused', refuses(fn () => $fits()->insert($own(99, 'Ghost')), 1452));

$counts = PersonalFit::pointingAt($fitId);
check('pointingAt counts lines and users', $counts === ['lines' => 2, 'users' => 2]);

// settings
$settings = fn () => DB::table('custom_plugin_personal_stock_settings');
check('settings with no hangar are accepted', ! refuses(fn () => $settings()->insert(['user_id' => 1, 'created_at' => $now, 'updated_at' => $now])));
check('settings with a whole hangar are accepted', ! refuses(fn () => $settings()->insert(['user_id' => 2, 'corp_hangar_corporation_id' => 7, 'corp_hangar_location_id' => 60003760, 'corp_hangar_division' => 7, 'created_at' => $now, 'updated_at' => $now])));
check('a hangar missing its division is refused', refuses(fn () => $settings()->where('user_id', 1)->update(['corp_hangar_corporation_id' => 7, 'corp_hangar_location_id' => 1]), 4025));
check('a division above 7 is refused', refuses(fn () => $settings()->where('user_id', 2)->update(['corp_hangar_division' => 8]), 4025));
check('a division alone is refused', refuses(fn () => $settings()->where('user_id', 1)->update(['corp_hangar_division' => 3]), 4025));
\Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings::save(1, false, 7, 60003760, 2);
check('save() writes and overwrites the settings', ($r = $settings()->where('user_id', 1)->first()) && (int) $r->corp_hangar_division === 2 && (int) $r->include_current_system === 0);
\Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings::save(1, true, null, null, null);
check('save() can clear the hangar', ($r = $settings()->where('user_id', 1)->first()) && $r->corp_hangar_division === null && (int) $r->include_current_system === 1);

// systems
$systems = fn () => DB::table('custom_plugin_personal_stock_systems');
\Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings::addSystem(1, 30000142);
\Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings::addSystem(1, 30000142);
\Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings::addSystem(2, 30000142);
check('a system is stored once per user', $systems()->where('user_id', 1)->count() === 1 && $systems()->count() === 2);
check('settings read back', \Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings::for(1)['systems'] === [30000142]);

// a corporation fit moved to another: the lines follow
$fits()->insert($link(1, $fit2Id, 5));   // user 1 already has the target fit
$r = PersonalFit::followMove($fitId, $fit2Id);
check('followMove moves user 2 and drops user 1 (who has both)', $r === ['moved' => 1, 'dropped' => 1]);
check('user 2 now points at the new fit with the same target', (int) $fits()->where('user_id', 2)->where('corp_fit_id', $fit2Id)->value('target') === 9);
check('user 1 keeps the target of the line they had', (int) $fits()->where('user_id', 1)->where('corp_fit_id', $fit2Id)->value('target') === 5);
check('no line points at the old fit', PersonalFit::pointingAt($fitId)['lines'] === 0);

// deleting a corporation fit deletes the lines pointing at it
DB::table('custom_plugin_doctrine_fits')->where('id', $fit2Id)->delete();
check('deleting a corporation fit deletes the lines pointing at it', $fits()->where('corp_fit_id', $fit2Id)->count() === 0);
check('own lines stay', $fits()->whereNull('corp_fit_id')->count() === 4);

// deleting a user deletes their lines, settings and systems
DB::table('users')->where('id', 1)->delete();
check('deleting a user deletes their fits, settings and systems', $fits()->where('user_id', 1)->count() === 0
    && $settings()->where('user_id', 1)->count() === 0 && $systems()->where('user_id', 1)->count() === 0);
check("another user's data stays", $fits()->where('user_id', 2)->count() === 2 && $systems()->where('user_id', 2)->count() === 1);

// down() drops the tables, in an order the foreign keys allow
foreach (array_reverse($names) as $file) {
    migration($file)->down();
}
check('down() drops all three tables', DB::table('information_schema.tables')->whereRaw('table_schema = DATABASE()')->where('table_name', 'like', 'custom_plugin_personal%')->count() === 0);

echo $failed === 0 ? "all checks passed\n" : "$failed check(s) failed\n";
exit($failed === 0 ? 0 : 1);
