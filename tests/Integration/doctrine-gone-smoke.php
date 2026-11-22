<?php
// Boots the real SeAT 5 app with this plugin and syncs a followed doctrine that the
// doctrine site no longer has (HTTP 404, faked: no network). In-memory sqlite with the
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

use Goemktg\Seat\SeatCustomPlugin\Services\DoctrineSync\DoctrineSync;
use Goemktg\Seat\SeatCustomPlugin\Services\DoctrineSync\DoctrineSyncException;
use Illuminate\Support\Facades\DB; use Illuminate\Support\Facades\Http; use Illuminate\Support\Facades\Schema;

Schema::create('users', function ($t) { $t->increments('id'); $t->string('name'); $t->timestamps(); });
Schema::create('global_settings', function ($t) { $t->increments('id'); $t->string('name'); $t->text('value'); $t->timestamps(); });
Schema::create('invTypes', function ($t) { $t->integer('typeID')->primary(); $t->string('typeName'); });
Schema::create('custom_plugin_doctrine_stagings', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('corporation_id'); $t->unsignedBigInteger('location_id'); $t->string('name'); $t->timestamps(); });
Schema::create('custom_plugin_doctrine_sources', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('corporation_id'); $t->string('slug', 40); $t->string('name', 100); $t->boolean('following')->default(true); $t->string('upstream_status', 10)->nullable(); $t->unsignedInteger('upstream_version')->nullable(); $t->timestamp('last_checked_at')->nullable(); $t->timestamp('last_changed_at')->nullable(); $t->string('last_error', 255)->nullable(); $t->json('last_report')->nullable(); $t->unsignedInteger('created_by')->nullable(); $t->timestamps(); });
Schema::create('custom_plugin_doctrine_fits', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('corporation_id'); $t->string('doctrine', 100); $t->string('fit_name', 100); $t->unsignedInteger('ship_type_id'); $t->text('eft'); $t->json('bays')->nullable(); $t->json('container')->nullable(); $t->unsignedSmallInteger('sort_order')->default(0); $t->unsignedBigInteger('source_id')->nullable(); $t->string('sync_state', 20)->nullable(); $t->timestamp('source_missing_at')->nullable(); $t->char('source_eft_hash', 64)->nullable(); $t->unsignedBigInteger('source_shared_id')->nullable(); $t->timestamp('source_synced_at')->nullable(); $t->unsignedInteger('created_by')->nullable(); $t->unsignedInteger('updated_by')->nullable(); $t->timestamps(); $t->foreign('source_id')->references('id')->on('custom_plugin_doctrine_sources')->nullOnDelete(); });
Schema::create('custom_plugin_doctrine_fit_targets', function ($t) { $t->unsignedBigInteger('fit_id'); $t->unsignedBigInteger('staging_id'); $t->unsignedInteger('target')->default(0); $t->timestamps(); $t->primary(['fit_id', 'staging_id']); $t->foreign('fit_id')->references('id')->on('custom_plugin_doctrine_fits')->cascadeOnDelete(); });
Schema::create('custom_plugin_doctrine_fit_stock_entries', function ($t) { $t->bigIncrements('id'); $t->unsignedBigInteger('fit_id'); $t->unsignedBigInteger('staging_id'); $t->string('kind', 16); $t->integer('quantity'); $t->date('occurred_on'); $t->string('note')->nullable(); $t->unsignedInteger('created_by')->nullable(); $t->string('created_by_name')->nullable(); $t->timestamp('created_at')->useCurrent(); $t->foreign('fit_id')->references('id')->on('custom_plugin_doctrine_fits')->cascadeOnDelete(); });
Schema::create('custom_plugin_doctrine_sync_events', function ($t) { $t->bigIncrements('id'); $t->char('run_id', 26); $t->unsignedBigInteger('corporation_id'); $t->unsignedBigInteger('source_id')->nullable(); $t->unsignedBigInteger('fit_id')->nullable(); $t->string('kind', 20); $t->string('doctrine_label', 100); $t->string('fit_label', 255)->nullable(); $t->string('detail', 500)->nullable(); $t->unsignedInteger('created_by')->nullable(); $t->string('created_by_name')->nullable(); $t->timestamp('created_at')->useCurrent(); $t->foreign('source_id')->references('id')->on('custom_plugin_doctrine_sources')->nullOnDelete(); $t->foreign('fit_id')->references('id')->on('custom_plugin_doctrine_fits')->nullOnDelete(); });

$fail = 0;
function check($label, $ok, $extra = '') { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok ? '' : '  ' . $extra) . "\n"; if (!$ok) $fail++; }

$corp = 98000001; $other = 98000002;
config(['custom-plugin.doctrine-sync.url' => 'https://doctrine.example', 'custom-plugin.doctrine-sync.token' => str_repeat('t', 40)]);
DB::table('global_settings')->insert(['name' => DoctrineSync::SETTING, 'value' => json_encode(json_encode([$corp, $other]))]);
$uid = DB::table('users')->insertGetId(['name' => 'Fitter']);
DB::table('invTypes')->insert([['typeID' => 17740, 'typeName' => 'Vindicator'], ['typeID' => 22852, 'typeName' => 'Hel']]);
$staging = DB::table('custom_plugin_doctrine_stagings')->insertGetId(['corporation_id' => $corp, 'location_id' => 60003760, 'name' => 'Jita']);

$source = fn ($c, $slug, $name) => DB::table(DoctrineSync::SOURCES)->insertGetId(['corporation_id' => $c, 'slug' => $slug, 'name' => $name, 'following' => true]);
$gone = $source($corp, 'leshak-rr', 'Leshak RR testing');
$kept = $source($corp, 'armor', 'Armor');
$elsewhere = $source($other, 'leshak-rr', 'Leshak RR testing');
$fit = fn ($c, $src, $name, $state = null) => DB::table('custom_plugin_doctrine_fits')->insertGetId(['corporation_id' => $c, 'doctrine' => 'D', 'fit_name' => $name, 'ship_type_id' => 17740, 'eft' => "[Vindicator, $name]", 'source_id' => $src, 'sync_state' => $state]);
$counted = $fit($corp, $gone, 'Counted');            // required count > 0: kept
$stocked = $fit($corp, $gone, 'Stocked');            // a stock entry: kept
$zero = $fit($corp, $gone, 'Zero target');           // a target row of 0 only: deleted
$bare = $fit($corp, $gone, 'Bare');                  // nothing: deleted
$wasGone = $fit($corp, $gone, 'Left earlier', 'missing'); // already gone from the site, nothing: deleted
$hand = $fit($corp, null, 'Hand made');              // not from the site: untouched
$armor = $fit($corp, $kept, 'Armor fit');            // another followed doctrine: untouched
$otherCorp = $fit($other, $elsewhere, 'Bare');       // same doctrine, another corporation: untouched
DB::table('custom_plugin_doctrine_fit_targets')->insert([['fit_id' => $counted, 'staging_id' => $staging, 'target' => 3], ['fit_id' => $zero, 'staging_id' => $staging, 'target' => 0]]);
DB::table('custom_plugin_doctrine_fit_stock_entries')->insert(['fit_id' => $stocked, 'staging_id' => $staging, 'kind' => 'purchase', 'quantity' => 2, 'occurred_on' => '2026-11-20']);
$oldEvent = DB::table(DoctrineSync::EVENTS)->insertGetId(['run_id' => str_repeat('0', 26), 'corporation_id' => $corp, 'source_id' => $gone, 'fit_id' => $bare, 'kind' => 'added', 'doctrine_label' => 'Leshak RR testing', 'fit_label' => 'Bare (Vindicator)']);

// one fake for the whole run: Http::fake() adds stubs and the first match wins
// the doctrine list the site sends; a 404 counts as gone only when this list loads, is not empty and lacks the doctrine
$listing = fn (array $slugs) => Http::response(['doctrines' => array_map(fn ($s) => ['slug' => $s, 'name' => ucfirst($s), 'status' => 'active', 'version' => 1], $slugs)]);
$isList = fn (string $url) => str_ends_with($url, '/api/doctrines');
$gone404 = fn ($list) => fn (string $url) => $isList($url) ? $list : Http::response(['error' => 'not found'], 404);
$answer = $gone404($listing(['armor']));
Http::fake(function ($request) use (&$answer) { return $answer($request->url()); });
$sync = app(DoctrineSync::class);

// a 404 the doctrine list does not back up changes nothing (e.g. a wrong site address answering 404 to everything)
$untouched = fn () => (int) DB::table(DoctrineSync::SOURCES)->where('id', $gone)->value('following') === 1 && DB::table('custom_plugin_doctrine_fits')->where('id', $bare)->exists();
foreach (['the list fails' => Http::response('', 404), 'the list is empty' => $listing([]), 'the list still has it' => $listing(['armor', 'leshak-rr'])] as $why => $list) {
    $answer = $gone404($list);
    $m = null;
    try { $sync->apply($corp, 'leshak-rr', $uid); } catch (DoctrineSyncException $e) { $m = $e->getMessage(); }
    check("not gone when $why: still followed, nothing deleted", $untouched() && $m === 'This doctrine is no longer on the doctrine site.', (string) $m);
}
DB::table(DoctrineSync::EVENTS)->where('kind', 'failed')->delete();
DB::table(DoctrineSync::SOURCES)->where('id', $gone)->update(['last_error' => null]);
$answer = $gone404($listing(['armor']));

$message = null;
try { $sync->apply($corp, 'leshak-rr', $uid); } catch (DoctrineSyncException $e) { $message = $e->getMessage(); }
check('a gone doctrine still reports the failure', $message !== null && str_contains($message, 'no longer on the doctrine site'), (string) $message);
check('the message says it is no longer followed and what was deleted', $message !== null && str_contains($message, 'no longer followed') && str_contains($message, 'Deleted 3 fits') && str_contains($message, 'kept 2'), (string) $message);

$src = DB::table(DoctrineSync::SOURCES)->find($gone);
check('the gone doctrine is no longer followed', (int) $src->following === 0);
check('another corporation following the same doctrine still follows it', (int) DB::table(DoctrineSync::SOURCES)->where('id', $elsewhere)->value('following') === 1);
check('another followed doctrine is untouched', (int) DB::table(DoctrineSync::SOURCES)->where('id', $kept)->value('following') === 1);

$left = DB::table('custom_plugin_doctrine_fits')->pluck('sync_state', 'id')->all();
check('a fit with a required count stays, marked gone', ($left[$counted] ?? 'deleted') === 'missing', json_encode($left));
check('a fit with stock entries stays, marked gone', ($left[$stocked] ?? 'deleted') === 'missing', json_encode($left));
check('a fit with only a zero target is deleted', ! array_key_exists($zero, $left));
check('a fit with nothing is deleted', ! array_key_exists($bare, $left));
check('a fit that left the site earlier with nothing is deleted', ! array_key_exists($wasGone, $left));
check('a hand-made fit is untouched', array_key_exists($hand, $left) && $left[$hand] === null);
check('a fit of another followed doctrine is untouched', array_key_exists($armor, $left) && $left[$armor] === null);
check('the same doctrine in another corporation is untouched', array_key_exists($otherCorp, $left) && $left[$otherCorp] === null);
check('the kept fits keep their counts and stock', DB::table('custom_plugin_doctrine_fit_targets')->where('fit_id', $counted)->value('target') == 3 && DB::table('custom_plugin_doctrine_fit_stock_entries')->where('fit_id', $stocked)->count() === 1);
check('the kept fits are editable', Goemktg\Seat\SeatCustomPlugin\Models\DoctrineFit::find($counted)->siteLocked() === false);

$events = DB::table(DoctrineSync::EVENTS)->where('id', '!=', $oldEvent)->orderBy('id')->get();
$kinds = $events->countBy('kind')->all();
check('history: one failure, one stop, two kept, three deleted', ($kinds['failed'] ?? 0) === 1 && ($kinds['unfollowed'] ?? 0) === 1 && ($kinds['missing'] ?? 0) === 2 && ($kinds['deleted'] ?? 0) === 3, json_encode($kinds));
$deleted = $events->where('kind', 'deleted')->pluck('fit_label')->sort()->values()->all();
check('history names the deleted fits with their hull', $deleted === ['Bare (Vindicator)', 'Left earlier (Vindicator)', 'Zero target (Vindicator)'], json_encode($deleted));
check('history rows of deleted fits keep no dangling fit id', $events->where('kind', 'deleted')->every(fn ($e) => $e->fit_id === null));
check('older history of a deleted fit stays, without the fit id', DB::table(DoctrineSync::EVENTS)->where('id', $oldEvent)->exists() && DB::table(DoctrineSync::EVENTS)->where('id', $oldEvent)->value('fit_id') === null);
check('history records who synced', $events->every(fn ($e) => (int) $e->created_by === $uid && $e->created_by_name === 'Fitter'));

// asked again (an import of the gone doctrine): left alone, even a kept fit emptied by a move since
DB::table('custom_plugin_doctrine_fit_targets')->where('fit_id', $counted)->delete();
$before = DB::table(DoctrineSync::EVENTS)->count();
$again = null;
try { $sync->apply($corp, 'leshak-rr', $uid); } catch (DoctrineSyncException $e) { $again = $e->getMessage(); }
check('asked again: only the site\'s answer', $again === 'This doctrine is no longer on the doctrine site.', (string) $again);
check('asked again: an emptied kept fit waits for its user', DB::table('custom_plugin_doctrine_fits')->where('id', $counted)->exists());
check('asked again: no new history', DB::table(DoctrineSync::EVENTS)->count() === $before);

// a doctrine never followed (an import asking for an unknown one): nothing to leave
$never = null;
try { $sync->apply($corp, 'never-followed', $uid); } catch (DoctrineSyncException $e) { $never = $e->getMessage(); }
check('never followed: only the site\'s answer', $never === 'This doctrine is no longer on the doctrine site.', (string) $never);
check('never followed: no source row and no history', ! DB::table(DoctrineSync::SOURCES)->where('slug', 'never-followed')->exists() && DB::table(DoctrineSync::EVENTS)->count() === $before);

// the hourly sync no longer asks for it; the other doctrines fail in another way meanwhile
$answer = fn (string $url) => $isList($url) ? $listing(['armor']) : (str_contains($url, 'leshak-rr') ? Http::response(['error' => 'not found'], 404) : Http::response('', 500));
Illuminate\Support\Facades\Artisan::call('custom-plugin:doctrines:sync');
$out = Illuminate\Support\Facades\Artisan::output();
check('the hourly sync skips the gone doctrine', ! str_contains($out, "$corp leshak-rr"), $out);
check('the hourly sync still syncs the rest', str_contains($out, "$corp armor") && str_contains($out, "$other leshak-rr"), $out);

// a doctrine site that fails in another way changes nothing
$answer = fn (string $url) => Http::response('', 500);
try { $sync->apply($corp, 'armor', $uid); } catch (DoctrineSyncException) {}
check('a server error does not stop following', (int) DB::table(DoctrineSync::SOURCES)->where('id', $kept)->value('following') === 1);
check('a server error deletes nothing', DB::table('custom_plugin_doctrine_fits')->where('id', $armor)->whereNull('sync_state')->exists());

// the history page reads the new kinds as sentences
$html = '';
foreach ($events as $event) { $html .= view('custom-plugin::import._event', ['event' => $event])->render(); }
check('history page: the stop reads as a sentence', str_contains($html, 'Leshak RR testing no longer followed'), $html);
check('history page: a deleted fit reads as a sentence', str_contains($html, 'Bare (Vindicator) deleted'), $html);

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
