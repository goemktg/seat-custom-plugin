<?php
// Boots the real SeAT 5 app with this plugin, builds the database with SeAT's own migrations on a scratch
// MySQL or MariaDB (it must be empty: the tables are created and filled with made-up rows), and drives the two
// industry addresses through the HTTP kernel with SeAT's api.request and api.auth middleware in front.
// With OUT=<dir> it also writes every response the industry planner reads, one file per address and page.
// Not part of the PHPUnit suite; run it inside the SeAT image (see README).
foreach (['CACHE_DRIVER' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'null', 'DB_CONNECTION' => 'mysql',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'APP_ENV' => 'testing', 'APP_DEBUG' => 'true'] as $k => $v) {
    putenv("$k=$v"); $_ENV[$k] = $_SERVER[$k] = $v;
}
require '/var/www/seat/vendor/autoload.php';
spl_autoload_register(function ($c) { $p = 'Goemktg\\Seat\\SeatCustomPlugin\\'; if (str_starts_with($c, $p)) { $f = '/plugin/src/' . str_replace('\\', '/', substr($c, strlen($p))) . '.php'; if (is_file($f)) require $f; } });
$app = require '/var/www/seat/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->booting(fn () => $app->register(Goemktg\Seat\SeatCustomPlugin\SeatCustomPluginServiceProvider::class));
$console = $app->make(Illuminate\Contracts\Console\Kernel::class);
$console->bootstrap();

use Illuminate\Support\Facades\DB; use Illuminate\Http\Request;

if (count(DB::select('show tables')) !== 0) { fwrite(STDERR, "the database is not empty\n"); exit(2); }
$console->call('migrate', ['--force' => true]);

// Made-up rows only. Columns SeAT requires but nothing here reads are filled with zero values.
function put(string $table, array $row): void {
    foreach (DB::select("show columns from `$table`") as $c) {
        if (array_key_exists($c->Field, $row) || $c->Null === 'YES' || $c->Default !== null || str_contains($c->Extra, 'auto_increment')) continue;
        $row[$c->Field] = match (true) {
            str_starts_with($c->Type, 'enum') => explode("'", $c->Type)[1],
            str_contains($c->Type, 'date') || str_contains($c->Type, 'timestamp') => '2026-01-01 00:00:00',
            str_contains($c->Type, 'char') || str_contains($c->Type, 'text') => 'x',
            default => 0,
        };
    }
    DB::table($table)->insert($row);
}
DB::statement('set foreign_key_checks = 0');
put('api_tokens', ['token' => 'open-token', 'allowed_src' => '0.0.0.0']);
put('api_tokens', ['token' => 'pinned-token', 'allowed_src' => '10.9.9.9']);
foreach ([12 => [true, 101], 13 => [false, 131], 14 => [true, 141]] as $id => [$active, $main]) put('users', ['id' => $id, 'name' => "user$id", 'active' => $active, 'main_character_id' => $main]);
// character => [user, corporation]; 103 was unlinked (soft-deleted token)
foreach ([101 => [12, 501], 102 => [12, 502], 103 => [12, 503], 131 => [13, 501], 141 => [14, 502]] as $character => [$user, $corporation]) {
    put('refresh_tokens', ['character_id' => $character, 'user_id' => $user, 'deleted_at' => $character === 103 ? '2026-01-01 00:00:00' : null, 'scopes' => '[]']);
    put('character_infos', ['character_id' => $character, 'name' => "pilot$character"]);
    put('character_affiliations', ['character_id' => $character, 'corporation_id' => $corporation]);
    put('universe_names', ['entity_id' => $character, 'name' => "pilot$character", 'category' => 'character']);
    // SeAT's own character/sheet needs these two
    put('character_info_skills', ['character_id' => $character]);
    put('character_wallet_balances', ['character_id' => $character]);
}
foreach ([501 => 101, 502 => 999, 503 => 103] as $corporation => $ceo) {
    put('corporation_infos', ['corporation_id' => $corporation, 'name' => "Corp $corporation", 'ceo_id' => $ceo]);
    put('universe_names', ['entity_id' => $corporation, 'name' => "Corp $corporation", 'category' => 'corporation']);
}
put('universe_names', ['entity_id' => 999, 'name' => 'other ceo', 'category' => 'character']);
$role = fn ($character, $name, $scope = 'roles') => put('character_roles', ['character_id' => $character, 'role' => $name, 'scope' => $scope]);
$role(101, 'Director'); $role(102, 'Director'); $role(103, 'Director');
$role(141, 'Director', 'roles_at_hq'); $role(141, 'Factory_Manager');
// the corporations' own member role lists, as synced with a director's token
$listed = fn ($corporation, $character, $type = 'roles') => put('corporation_roles', ['corporation_id' => $corporation, 'character_id' => $character, 'type' => $type, 'role' => 'Director']);
$listed(501, 101); $listed(502, 102); $listed(503, 103); $listed(502, 141, 'grantable_roles');
// 151 was a Director of 501, is now an ordinary member of 502, and its old character role row was never removed
put('users', ['id' => 15, 'name' => 'user15', 'active' => true, 'main_character_id' => 151]);
put('refresh_tokens', ['character_id' => 151, 'user_id' => 15, 'scopes' => '[]']);
put('character_infos', ['character_id' => 151, 'name' => 'pilot151']);
put('character_affiliations', ['character_id' => 151, 'corporation_id' => 502]);
$role(151, 'Director'); $listed(501, 151);
$print = fn ($table, $owner, $item, $type, $quantity, $runs) => put($table, $owner + ['item_id' => $item, 'type_id' => $type, 'quantity' => $quantity, 'runs' => $runs, 'location_flag' => 'Hangar']);
$print('character_blueprints', ['character_id' => 101], 702, 21012, -2, 10);
$print('character_blueprints', ['character_id' => 101], 701, 46171, -1, -1);
$print('character_blueprints', ['character_id' => 141], 703, 21012, -1, -1);
$print('corporation_blueprints', ['corporation_id' => 502], 801, 21012, 3, -1);
for ($i = 1; $i <= 1001; $i++) $print('corporation_blueprints', ['corporation_id' => 501], 10000 + $i, 46171, -2, $i);
DB::statement('set foreign_key_checks = 1');
$rows = fn () => array_map(fn ($t) => DB::table($t)->count(), ['users', 'refresh_tokens', 'character_roles', 'corporation_roles', 'character_blueprints', 'corporation_blueprints']);
$before = $rows();

$fail = 0;
function check($label, $ok, $extra = '') { global $fail; echo ($ok ? 'PASS ' : 'FAIL ') . $label . ($ok ? '' : '  ' . substr($extra, 0, 600)) . "\n"; if (!$ok) $fail++; }
function send($uri, $headers = ['X-Token' => 'open-token'], $ip = '10.0.0.7', $method = 'GET') {
    global $kernel; $server = [];
    foreach ($headers + ['Accept' => 'application/json'] as $k => $v) $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
    $r = Request::create($uri, $method, [], [], [], $server + ['REMOTE_ADDR' => $ip]);
    $res = $kernel->handle($r); $kernel->terminate($r, $res); return $res;
}
$show = fn ($r) => $r->getStatusCode() . ' ' . $r->getContent();
$is = fn ($r, int $status, $body) => $r->getStatusCode() === $status && json_decode($r->getContent(), true) === $body;
$roles = fn ($sub) => "/api/v2/custom-plugin/industry/roles/$sub";
$prints = fn ($kind, $id) => "/api/v2/custom-plugin/industry/blueprints/$kind/$id";
$page = fn ($data, $owner, $current, $last, $total) => ['data' => $data, 'meta' => ['owner' => $owner, 'current_page' => $current, 'last_page' => $last, 'total' => $total]];
$row = fn ($item, $type, $quantity, $runs) => ['item_id' => $item, 'type_id' => $type, 'quantity' => $quantity, 'runs' => $runs];

foreach ([$roles(12), $prints('character', 101), $prints('corporation', 501)] as $uri) {
    check("no token: 401 $uri", send($uri, [])->getStatusCode() === 401);
    check("wrong token: 401 $uri", send($uri, ['X-Token' => 'nope'])->getStatusCode() === 401);
    check("token pinned to another address: 401 $uri", send($uri, ['X-Token' => 'pinned-token'])->getStatusCode() === 401);
    check("token pinned to this address: 200 $uri", send($uri, ['X-Token' => 'pinned-token'], '10.9.9.9')->getStatusCode() === 200);
    check("Accept text/html: 406 $uri", send($uri, ['X-Token' => 'open-token', 'Accept' => 'text/html'])->getStatusCode() === 406);
    check("POST is not offered $uri", send($uri, ['X-Token' => 'open-token'], '10.0.0.7', 'POST')->getStatusCode() === 405);
}

// the two examples of the contract
$r = send($roles(12));
check('roles: CEO and Director, the unlinked character left out', $is($r, 200, ['data' => ['user_id' => 12, 'corporations' => [
    ['corporation_id' => 501, 'character_id' => 101, 'role' => 'ceo'],
    ['corporation_id' => 502, 'character_id' => 102, 'role' => 'director'],
]]]), $show($r));
$r = send($prints('character', 101));
check('character blueprints: only its own, by item_id', $is($r, 200, $page([$row(701, 46171, -1, -1), $row(702, 21012, -2, 10)], ['character' => 101], 1, 1, 2)), $show($r));

$r = send($roles(13)); check('inactive account: no office', $is($r, 200, ['data' => ['user_id' => 13, 'corporations' => []]]), $show($r));
$r = send($roles(14)); check('Director only at HQ: no office', $is($r, 200, ['data' => ['user_id' => 14, 'corporations' => []]]), $show($r));
$r = send($roles(15)); check('Director role left over from a former corporation: no office', $is($r, 200, ['data' => ['user_id' => 15, 'corporations' => []]]), $show($r));
$r = send($roles(999)); check('unknown user: 404', $is($r, 404, ['message' => 'user not found']), $show($r));
foreach (['0', '012', 'abc', '-1', '9999999999999999999'] as $bad) {
    check("bad user id $bad: 404", send($roles($bad))->getStatusCode() === 404);
    check("bad owner id $bad: 404", send($prints('character', $bad))->getStatusCode() === 404);
}
check('unknown owner kind: 404', send($prints('alliance', 1))->getStatusCode() === 404);

$r = send($prints('corporation', 502)); check('corporation blueprints: only its own', $is($r, 200, $page([$row(801, 21012, 3, -1)], ['corporation' => 502], 1, 1, 1)), $show($r));
$r = send($prints('character', 102)); check('no blueprints: one empty page', $is($r, 200, $page([], ['character' => 102], 1, 1, 0)), $show($r));
$one = json_decode(send($prints('corporation', 501))->getContent(), true);
$two = json_decode(send($prints('corporation', 501) . '?page=2')->getContent(), true);
check('first page holds 1000 rows', count($one['data']) === 1000 && $one['meta'] === ['owner' => ['corporation' => 501], 'current_page' => 1, 'last_page' => 2, 'total' => 1001]);
check('second page holds the rest', $two['data'] === [$row(11001, 46171, -2, 1001)] && $two['meta']['current_page'] === 2);
$r = send($prints('corporation', 501) . '?page=3'); check('past the end: empty', $is($r, 200, $page([], ['corporation' => 501], 3, 2, 1001)), $show($r));
foreach (['0', '-1', 'x', '1.5', '9999999'] as $bad) check("page=$bad: 422", send($prints('character', 101) . '?page=' . $bad)->getStatusCode() === 422);
check('page[]=1: 422', send($prints('character', 101) . '?page[]=1')->getStatusCode() === 422);
check('nothing was written', $rows() === $before);

// everything the planner asks for user 12, from SeAT's own addresses and the two new ones
if (($out = getenv('OUT')) !== false) {
    $paths = ['users/12' => 1, 'custom-plugin/industry/roles/12' => 1];
    foreach (['character' => [101, 102], 'corporation' => [501, 502]] as $kind => $ids) {
        foreach ($ids as $id) {
            $paths += ["$kind/sheet/$id" => 1, "$kind/assets/$id" => 1, "$kind/industry/$id" => 1, "custom-plugin/industry/blueprints/$kind/$id" => $id === 501 ? 2 : 1];
        }
    }
    foreach ($paths as $path => $pages) {
        for ($n = 1; $n <= $pages; $n++) {
            $r = send("/api/v2/$path" . ($pages > 1 ? "?page=$n" : ''));
            check("saved $path page $n", $r->getStatusCode() === 200, $show($r));
            file_put_contents($out . '/' . str_replace('/', '_', $path) . "_$n.json", $r->getContent());
        }
    }
}

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
