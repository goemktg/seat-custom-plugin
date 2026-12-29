<?php
// Boots the real SeAT 5 app with this plugin, builds the database with SeAT's own migrations on a scratch
// MySQL or MariaDB (it must be empty: the tables are created and filled with made-up rows), and drives the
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
// assets: a station, a structure with an office folder, a ship inside and an item in that ship
// staStations comes with the SDE import, not with a migration
DB::statement('create table staStations (stationID bigint unsigned primary key, stationName varchar(255), solarSystemID int)');
put('universe_stations', ['station_id' => 60000001, 'name' => 'Alpha Station']);
put('universe_structures', ['structure_id' => 1030000000001, 'name' => 'Beta Raitaru']);
$asset = fn ($table, $owner, $item, $type, $quantity, $location, $kind, $flag) => put($table, $owner + ['item_id' => $item, 'type_id' => $type, 'quantity' => $quantity, 'location_id' => $location, 'location_type' => $kind, 'location_flag' => $flag]);
$asset('character_assets', ['character_id' => 101], 9002, 34, 5, 9001, 'item', 'Cargo');
$asset('character_assets', ['character_id' => 101], 9001, 587, 1, 60000001, 'station', 'Hangar');
$asset('character_assets', ['character_id' => 101], 9003, 34, 7, 1039999999999, 'other', 'Hangar');   // a structure SeAT could not read
$asset('character_assets', ['character_id' => 141], 9004, 34, 1, 60000001, 'station', 'Hangar');
$asset('corporation_assets', ['corporation_id' => 502], 9101, 27, 1, 1030000000001, 'other', 'OfficeFolder');
$asset('corporation_assets', ['corporation_id' => 502], 9102, 34, 100, 9101, 'item', 'CorpSAG1');
for ($i = 1; $i <= 1001; $i++) $asset('corporation_assets', ['corporation_id' => 501], 20000 + $i, 34, $i, 60000001, 'station', 'CorpSAG2');
DB::statement('set foreign_key_checks = 1');
$rows = fn () => array_map(fn ($t) => DB::table($t)->count(), ['users', 'refresh_tokens', 'character_roles', 'corporation_roles', 'character_blueprints', 'corporation_blueprints', 'character_assets', 'corporation_assets', 'custom_plugin_industry_refreshes']);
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
$places = fn ($kind, $id) => "/api/v2/custom-plugin/industry/locations/$kind/$id";
$held = fn ($item, $type, $quantity, $location, $kind, $flag) => ['item_id' => $item, 'type_id' => $type, 'quantity' => $quantity, 'location_id' => $location, 'location_type' => $kind, 'location_flag' => $flag];
$meta = fn ($owner, $current, $last, $total) => ['owner' => $owner, 'current_page' => $current, 'last_page' => $last, 'total' => $total];

foreach ([$roles(12), $prints('character', 101), $prints('corporation', 501), $places('character', 101), $places('corporation', 501)] as $uri) {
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

$r = send($places('character', 101));
check('character locations: every asset by item_id, unreadable structure left unnamed', $is($r, 200, ['data' => [
    $held(9001, 587, 1, 60000001, 'station', 'Hangar'), $held(9002, 34, 5, 9001, 'item', 'Cargo'), $held(9003, 34, 7, 1039999999999, 'other', 'Hangar'),
], 'meta' => $meta(['character' => 101], 1, 1, 3) + ['name' => 'pilot101', 'assets_at' => null, 'jobs_at' => null, 'locations' => [['id' => 60000001, 'name' => 'Alpha Station']]]]), $show($r));
$r = send($places('corporation', 502));
check('corporation locations: office folder and what is in it, structure named', $is($r, 200, ['data' => [
    $held(9101, 27, 1, 1030000000001, 'other', 'OfficeFolder'), $held(9102, 34, 100, 9101, 'item', 'CorpSAG1'),
], 'meta' => $meta(['corporation' => 502], 1, 1, 2) + ['name' => 'Corp 502', 'assets_at' => null, 'jobs_at' => null, 'locations' => [['id' => 1030000000001, 'name' => 'Beta Raitaru']]]]), $show($r));
$r = send($places('character', 999999));
check('unknown owner: meta all the same', $is($r, 200, ['data' => [], 'meta' => $meta(['character' => 999999], 1, 1, 0) + ['name' => null, 'assets_at' => null, 'jobs_at' => null, 'locations' => []]]), $show($r));
$one = json_decode(send($places('corporation', 501))->getContent(), true);
$r = send($places('corporation', 501) . '?page=2');
check('locations: first page holds 1000 rows and the names', count($one['data']) === 1000 && $one['meta']['last_page'] === 2 && $one['meta']['name'] === 'Corp 501' && count($one['meta']['locations']) === 1);
check('locations: later pages carry no name or locations', $is($r, 200, ['data' => [$held(21001, 34, 1001, 60000001, 'station', 'CorpSAG2')], 'meta' => $meta(['corporation' => 501], 2, 2, 1001) + ['assets_at' => null, 'jobs_at' => null]]), $show($r));
$r = send($places('character', 101) . '?page=0'); check('locations page=0: 422', $is($r, 422, ['message' => 'page must be a positive number [E-SCP-IND-001]']), $show($r));
check('locations: bad owner id and kind: 404', send($places('character', '012'))->getStatusCode() === 404 && send($places('alliance', 1))->getStatusCode() === 404);
check('nothing was written', $rows() === $before);

// The refresh times: SeAT's own jobs through the queue's handler and their own middleware, with a made-up ESI
final class FakeResponse implements Seat\Services\Contracts\EsiResponse {
    public function __construct(private array $body) {}
    public function getHeaders(): array { return []; }
    public function getHeader(string $name): array { return []; }
    public function getHeaderLine(string $name): string { return ''; }
    public function hasHeader(string $name): bool { return false; }
    public function expired(): bool { return false; }
    public function getPagesCount(): ?int { return FakeEsi::$pages; }
    public function getStatusCode(): int { return 200; }
    public function isFailed(): bool { return false; }
    public function getBody(): object|array { return $this->body; }
    public function error(): string { return ''; }
    public function isFromCache(): bool { return false; }
}
final class FakeEsi implements Seat\Services\Contracts\EsiClient {
    public static bool $down = false;
    public static int $pages = 1;
    public static ?int $failingPage = null;
    private int $page = 1;
    public function getAuthentication(): Seat\Services\Contracts\EsiToken { throw new LogicException(); }
    public function setAuthentication(Seat\Services\Contracts\EsiToken $authentication): self { return $this; }
    public function isAuthenticated(): bool { return false; }
    public function getQueryString(): array { return []; }
    public function setQueryString(array $query): self { return $this; }
    public function setCompatibilityDate(string $date): self { return $this; }
    public function getCompatibilityDate(): string { return ''; }
    public function getBody(): array { return []; }
    public function setBody(array $body): self { return $this; }
    public function invoke(string $method, string $uri, array $uri_data = []): Seat\Services\Contracts\EsiResponse {
        if (self::$down || $this->page === self::$failingPage) throw new RuntimeException('ESI is down');
        return new FakeResponse([]);
    }
    public function page(int $page): self { $this->page = $page; return $this; }
    public function getLogger(): Psr\Log\LoggerInterface { return new Psr\Log\NullLogger(); }
    public function getCache(): Psr\SimpleCache\CacheInterface { return cache()->store(); }
    public function getValidAccessToken(): string { return 'x'; }
}
app()->bind(Seat\Services\Contracts\EsiClient::class, FakeEsi::class);
$scopes = ['esi-assets.read_assets.v1', 'esi-assets.read_corporation_assets.v1', 'esi-industry.read_character_jobs.v1', 'esi-industry.read_corporation_jobs.v1'];
DB::table('refresh_tokens')->where('character_id', 102)->update(['scopes' => json_encode($scopes), 'scopes_profile' => 0, 'version' => 2, 'expires_on' => '2099-01-01 00:00:00']);
$token = fn () => Seat\Eveapi\Models\RefreshToken::find(102);
$syncs = [
    'character assets' => fn () => new Seat\Eveapi\Jobs\Assets\Character\Assets($token()),
    'character jobs' => fn () => new Seat\Eveapi\Jobs\Industry\Character\Jobs($token()),
    'corporation assets' => fn () => new Seat\Eveapi\Jobs\Assets\Corporation\Assets(502, $token()),
    'corporation jobs' => fn () => new Seat\Eveapi\Jobs\Industry\Corporation\Jobs(502, $token()),
];
$run = function () use ($syncs) {
    $errors = [];
    foreach ($syncs as $label => $job) {
        try { dispatch_sync($job()); } catch (Throwable $e) { $errors[$label] = $e->getMessage(); }
    }
    return $errors;
};
$times = fn () => DB::table('custom_plugin_industry_refreshes')->count();

// no server status yet: SeAT's middleware drops the job before it runs
$run(); check('skipped by SeAT middleware: nothing recorded', $times() === 0, (string) $times());
put('server_statuses', ['players' => 1, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
cache()->forget('eve_db_status');
FakeEsi::$down = true;
$errors = $run(); check('failed run: nothing recorded', count($errors) === 4 && $times() === 0, json_encode($errors));
FakeEsi::$down = false;
$from = time();
$errors = $run(); check('the four jobs run', $errors === [], json_encode($errors));
$one = json_decode(send($places('character', 102))->getContent(), true)['meta'];
$two = json_decode(send($places('corporation', 502))->getContent(), true)['meta'];
foreach (['character' => $one, 'corporation' => $two] as $kind => $m) {
    foreach (['assets_at', 'jobs_at'] as $field) check("$kind $field is when the run started", is_int($m[$field]) && $m[$field] >= $from && $m[$field] <= time(), json_encode($m));
}
check('another owner has none', json_decode(send($places('character', 101))->getContent(), true)['meta']['assets_at'] === null);
DB::table('custom_plugin_industry_refreshes')->update(['refreshed_at' => 1]);
$run(); check('a later run moves the time on, one row each', $times() === 4 && DB::table('custom_plugin_industry_refreshes')->min('refreshed_at') >= $from);
FakeEsi::$down = true;
DB::table('custom_plugin_industry_refreshes')->update(['refreshed_at' => 1]);
$run(); check('a failed run keeps the last successful time', DB::table('custom_plugin_industry_refreshes')->max('refreshed_at') === 1);
// a partial run: the first page arrives, the second fails. SeAT pages both asset jobs and corporation industry jobs
FakeEsi::$down = false; FakeEsi::$pages = 2; FakeEsi::$failingPage = 2;
$errors = $run();
$stamp = fn ($kind, $source) => (int) DB::table('custom_plugin_industry_refreshes')->where('owner_kind', $kind)->where('source', $source)->value('refreshed_at');
check('a run that fails on page 2 keeps the last successful time', array_keys($errors) === ['character assets', 'corporation assets', 'corporation jobs']
    && [$stamp('character', 'assets'), $stamp('corporation', 'assets'), $stamp('corporation', 'jobs')] === [1, 1, 1], json_encode($errors));

// taking the table out again, for going back to the previous version
$migration = '/plugin/src/database/migrations/2026_12_29_000001_create_custom_plugin_industry_refreshes_table.php';
$tables = count(DB::select('show tables'));
$console->call('migrate:rollback', ['--path' => $migration, '--realpath' => true, '--step' => 100000, '--force' => true]);
check('rollback drops this table and no other', ! Illuminate\Support\Facades\Schema::hasTable('custom_plugin_industry_refreshes') && count(DB::select('show tables')) === $tables - 1, $console->output());
$console->call('migrate', ['--force' => true]);
check('migrate brings it back', Illuminate\Support\Facades\Schema::hasTable('custom_plugin_industry_refreshes'));

// everything the planner asks for user 12, from SeAT's own addresses and this plugin's
if (($out = getenv('OUT')) !== false) {
    $paths = ['users/12' => 1, 'custom-plugin/industry/roles/12' => 1];
    foreach (['character' => [101, 102], 'corporation' => [501, 502]] as $kind => $ids) {
        foreach ($ids as $id) {
            $paths += ["$kind/sheet/$id" => 1, "$kind/assets/$id" => 1, "$kind/industry/$id" => 1, "custom-plugin/industry/blueprints/$kind/$id" => $id === 501 ? 2 : 1, "custom-plugin/industry/locations/$kind/$id" => $id === 501 ? 2 : 1];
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
