<?php
// Boots the real SeAT 5 app with this plugin and runs Hangar Check's report over corporation assets made up here:
// the still-to-get list and the ship numbers read from ship names. In-memory sqlite with the
// few tables used, created here because the stock ledger migration needs MySQL.
// Not part of the PHPUnit suite; run it inside the SeAT image (see README).
putenv('CACHE_DRIVER=array'); putenv('SESSION_DRIVER=array'); putenv('DB_CONNECTION=sqlite'); putenv('DB_DATABASE=:memory:');
putenv('APP_KEY=base64:' . base64_encode(random_bytes(32))); putenv('APP_ENV=testing'); putenv('APP_DEBUG=true');
foreach (['CACHE_DRIVER','SESSION_DRIVER','DB_CONNECTION','DB_DATABASE','APP_KEY','APP_ENV','APP_DEBUG'] as $k) { $_ENV[$k] = $_SERVER[$k] = getenv($k); }
require '/var/www/seat/vendor/autoload.php';
spl_autoload_register(function ($c) { $p = 'Goemktg\\Seat\\SeatCustomPlugin\\'; if (str_starts_with($c, $p)) { $f = '/plugin/src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php'; if (is_file($f)) require $f; } });
$app = require '/var/www/seat/bootstrap/app.php';
$app->booting(fn () => $app->register(Goemktg\Seat\SeatCustomPlugin\SeatCustomPluginServiceProvider::class));
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();


use Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport;
use Goemktg\Seat\SeatCustomPlugin\Models\DoctrineStaging;
use Goemktg\Seat\SeatCustomPlugin\Services\HangarCheckService;
use Illuminate\Support\Facades\DB; use Illuminate\Support\Facades\Schema;

Schema::create('invGroups', function ($t) { $t->integer('groupID')->primary(); $t->integer('categoryID'); });
Schema::create('invTypes', function ($t) { $t->integer('typeID')->primary(); $t->integer('groupID'); $t->string('typeName'); $t->boolean('published')->default(true); });
Schema::create('dgmTypeAttributes', function ($t) { $t->integer('typeID'); $t->integer('attributeID'); $t->integer('valueInt')->nullable(); $t->double('valueFloat')->nullable(); });
Schema::create('corporation_assets', function ($t) { $t->unsignedBigInteger('item_id')->primary(); $t->unsignedBigInteger('corporation_id'); $t->integer('type_id'); $t->integer('quantity'); $t->unsignedBigInteger('location_id'); $t->string('location_type', 20)->default('item'); $t->string('location_flag', 40); $t->boolean('is_singleton'); $t->string('name')->nullable(); $t->timestamp('updated_at')->nullable(); });
Schema::create('custom_plugin_doctrine_stagings', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('corporation_id'); $t->unsignedBigInteger('location_id'); $t->string('name'); $t->timestamps(); });
Schema::create('custom_plugin_doctrine_sources', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('corporation_id'); $t->string('slug', 40); $t->string('name', 100); $t->boolean('following')->default(true); $t->string('upstream_status', 10)->nullable(); $t->unsignedInteger('upstream_version')->nullable(); $t->timestamp('last_checked_at')->nullable(); $t->timestamp('last_changed_at')->nullable(); $t->string('last_error', 255)->nullable(); $t->json('last_report')->nullable(); $t->unsignedInteger('created_by')->nullable(); $t->timestamps(); });
Schema::create('custom_plugin_doctrine_fits', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('corporation_id'); $t->string('doctrine', 100); $t->string('fit_name', 100); $t->unsignedInteger('ship_type_id'); $t->text('eft'); $t->json('bays')->nullable(); $t->json('container')->nullable(); $t->unsignedSmallInteger('sort_order')->default(0); $t->unsignedBigInteger('source_id')->nullable(); $t->string('sync_state', 20)->nullable(); $t->timestamp('source_missing_at')->nullable(); $t->char('source_eft_hash', 64)->nullable(); $t->unsignedBigInteger('source_shared_id')->nullable(); $t->timestamp('source_synced_at')->nullable(); $t->unsignedInteger('created_by')->nullable(); $t->unsignedInteger('updated_by')->nullable(); $t->timestamps(); $t->foreign('source_id')->references('id')->on('custom_plugin_doctrine_sources')->nullOnDelete(); });
Schema::create('custom_plugin_doctrine_fit_targets', function ($t) { $t->unsignedBigInteger('fit_id'); $t->unsignedBigInteger('staging_id'); $t->unsignedInteger('target')->default(0); $t->timestamps(); $t->primary(['fit_id', 'staging_id']); $t->foreign('fit_id')->references('id')->on('custom_plugin_doctrine_fits')->cascadeOnDelete(); });

$fail = 0;
function check($label, $ok, $extra = '') { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok ? '' : '  ' . $extra) . "\n"; if (!$ok) $fail++; }

DB::table('invGroups')->insert([['groupID' => 10, 'categoryID' => 6], ['groupID' => 20, 'categoryID' => 7], ['groupID' => 90, 'categoryID' => 2], ['groupID' => 30, 'categoryID' => 8]]);
DB::table('invTypes')->insert([
    ['typeID' => 1000, 'groupID' => 10, 'typeName' => 'Tengu'], ['typeID' => 2000, 'groupID' => 20, 'typeName' => 'Damage Control II'],
    ['typeID' => 2001, 'groupID' => 20, 'typeName' => 'Large Shield Extender II'], ['typeID' => 3467, 'groupID' => 90, 'typeName' => 'Container'], ['typeID' => 4000, 'groupID' => 30, 'typeName' => 'Test Crystal'],
]);

$corp = 98000001; $loc = 60003760; $now = now()->toDateTimeString();
$staging = DB::table('custom_plugin_doctrine_stagings')->insertGetId(['corporation_id' => $corp, 'location_id' => $loc, 'name' => 'Test staging']);
$fit = DB::table('custom_plugin_doctrine_fits')->insertGetId(['corporation_id' => $corp, 'doctrine' => 'D', 'fit_name' => 'Legion D', 'ship_type_id' => 1000,
    'eft' => "[Tengu, Legion D]\n\nDamage Control II\n\nLarge Shield Extender II\n"]);
DB::table('custom_plugin_doctrine_fit_targets')->insert(['fit_id' => $fit, 'staging_id' => $staging, 'target' => 5]);

$asset = function (int $id, int $type, int $qty, int $parent, string $flag, bool $single, ?string $name = null, string $locType = 'item') use ($corp, $now) {
    DB::table('corporation_assets')->insert(['item_id' => $id, 'corporation_id' => $corp, 'type_id' => $type, 'quantity' => $qty, 'location_id' => $parent,
        'location_type' => $locType, 'location_flag' => $flag, 'is_singleton' => $single, 'name' => $name, 'updated_at' => $now]);
};
$asset(900, 27, 1, $loc, 'OfficeFolder', true, null, 'station');
// three assembled ships named after the fit: ready, lacking the extender, lacking both
$asset(11, 1000, 1, 900, 'CorpSAG1', true, 'Legion D | 1'); $asset(111, 2000, 1, 11, 'LoSlot0', true); $asset(112, 2001, 1, 11, 'MedSlot0', true);
// eight crystals loaded one by one in the ready ship's module slot: not modules to remove
for ($i = 0; $i < 8; $i++) { $asset(190 + $i, 4000, 1, 11, 'HiSlot0', true); }
$asset(12, 1000, 1, 900, 'CorpSAG1', true, 'Legion D | 2'); $asset(121, 2000, 1, 12, 'LoSlot0', true);
$asset(13, 1000, 1, 900, 'CorpSAG3', true, 'Legion D|2');
// loose parts: a stack in another division, and one inside a container
$asset(21, 2001, 4, 900, 'CorpSAG2', false);
$asset(50, 3467, 1, 900, 'CorpSAG7', true); $asset(51, 2000, 1, 50, 'Unlocked', false);

$result = $app->make(HangarCheckService::class)->report(DoctrineStaging::find($staging));
$report = $result['report'];

// need: 2 missing ships (hull, DCU, extender each) + lacking parts (extender 2, DCU 1) = hull 2, DCU 3, extender 4; stock: extender 4, DCU 1
check('still to get is the hull and the DCU, loose parts taken off', $result['toGet'] === [1000 => 2, 2000 => 2], json_encode($result['toGet']));
check('copy text is one "name quantity" line per item', $result['copyText'] === "Tengu 2\nDamage Control II 2", $result['copyText']);
check('single-item crystals loaded in a slot do not make the ship wrong', ! in_array(11, array_map(fn ($p) => $p['ship']->itemId, $report->problems), true) && ! in_array(4000, array_keys($result['toGet']), true));
check('ready ship is not a problem; two are', array_map(fn ($p) => $p['ship']->itemId, $report->problems) === [12, 13]);
check('problems carry the number from the ship name', array_map(fn ($p) => $p['number'], $report->problems) === [2, 2], json_encode(array_map(fn ($p) => $p['number'], $report->problems)));
check('the same number in two divisions is a duplicate', $report->problems[0]['duplicate'] === ['number' => 2, 'count' => 2, 'divisions' => [1 => 1, 3 => 1]], json_encode($report->problems[0]['duplicate']));
check('the fit row lists the duplicate number', count($report->fits[0]['duplicates']) === 1 && $report->fits[0]['named'] === 3);
check('names cover everything listed', isset($result['names'][1000], $result['names'][2000]));

DB::table('corporation_assets')->where('corporation_id', $corp)->where('item_id', 900)->delete();
$none = $app->make(HangarCheckService::class)->report(DoctrineStaging::find($staging));
check('no office: nothing listed and nothing thrown', $none['hasOffice'] === false && $none['toGet'] !== null);

// the views: the fix list row shows number, division, staging and the item id; the page compiles
$html = view('custom-plugin::hangar._problems', ['groups' => $report->problemGroups(), 'key' => 'k', 'label' => 'ships to fix',
    'names' => $result['names'], 'stagingName' => 'Test staging', 'showDoctrine' => true])->render();
check('row shows division and the number from the name', str_contains($html, 'Div 1 · #2') && str_contains($html, 'Div 3 · #2'), $html);
check('row says the number comes from the name', str_contains($html, 'Number from the ship name'));
check('duplicate badge, places and fit heading', str_contains($html, 'Duplicate #2 (2 ships)') && str_contains($html, 'Found in: Div 1, Div 3') && str_contains($html, '1 duplicate number'), $html);
check('the old place-in-division head and sort note are gone', ! str_contains($html, ' of 2') && ! str_contains($html, 'In-game hangar sort'));
check('fit heading folds its ships and sums up the divisions', str_contains($html, 'class="cp-fit"') && str_contains($html, 'data-cp-fit=') && str_contains($html, 'Div 1: 1') && str_contains($html, 'Div 3: 1') && str_contains($html, 'items to add'), $html);
$unnumbered = view('custom-plugin::hangar._problems', ['groups' => HangarReport::build([new \Goemktg\Seat\SeatCustomPlugin\Conformance\ShipSnapshot(1, 1000, '<b>Legion D</b>', 1, ['low' => [], 'mid' => [], 'high' => [], 'rig' => []], [], [], [])],
    [\Goemktg\Seat\SeatCustomPlugin\Conformance\FitCompiler::compile(id: 1, doctrine: 'D', name: '<b>Legion D</b>', shipTypeId: 1000, order: 0, eft: "[Tengu, <b>Legion D</b>]\n\nDamage Control II\n", bays: [], container: [], lookup: fn (array $n) => ['Damage Control II' => ['id' => 2000, 'name' => 'Damage Control II']])], [], new \Goemktg\Seat\SeatCustomPlugin\Conformance\FitMatcher(), fn () => true)->problemGroups(),
    'key' => 'k', 'label' => 'x', 'names' => $result['names'], 'showDoctrine' => true])->render();
check('a ship without a number says so, and the name is escaped', str_contains($unnumbered, 'no number') && ! str_contains($unnumbered, '<b>Legion D</b>') && str_contains($unnumbered, '&lt;b&gt;'), $unnumbered);
$compiled = app('blade.compiler')->compileString(file_get_contents('/plugin/src/resources/views/hangar/show.blade.php'));
$tmp = tempnam(sys_get_temp_dir(), 'bl'); file_put_contents($tmp, $compiled);
exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $out, $code); unlink($tmp);
check('show.blade.php compiles to valid php', $code === 0, implode(' ', $out));
check('no ship-order form is left on the page', ! str_contains($compiled, 'Number ships by') && ! str_contains($compiled, 'hangar.settings'));
check('card has the four tabs and the shared list box', str_contains($compiled, 'cp-short-add') && str_contains($compiled, 'cp-short-remove') && str_contains($compiled, 'cp-short-fit') && str_contains($compiled, '_short_list'));
check('the old All ships together fold is gone', ! str_contains($compiled, 'All ships together') && ! str_contains($compiled, 'cp-shopping'));
$list = view('custom-plugin::hangar._short_list', ['id' => 'x', 'text' => "A 1\nB 2", 'label' => 'l'])->render();
check('list box renders with a copy button', str_contains($list, 'cp-short-copy') && str_contains($list, 'A 1'));

$stockView = app('blade.compiler')->compileString(file_get_contents('/plugin/src/resources/views/my-stock/index.blade.php'));
$tmp = tempnam(sys_get_temp_dir(), 'bl'); file_put_contents($tmp, $stockView);
exec('php -l ' . escapeshellarg($tmp) . ' 2>&1', $out2, $code2); unlink($tmp);
check('my-stock index compiles to valid php and has the capital hulls list', $code2 === 0 && str_contains($stockView, 'cp-cap-all') && str_contains($stockView, 'cp-cap-table'), implode(' ', $out2));

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
