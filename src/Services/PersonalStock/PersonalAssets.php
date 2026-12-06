<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Goemktg\Seat\SeatCustomPlugin\Services\SdeTypes;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\AssetScan;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\AssetScanResult;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\CorpHangarStock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads SeAT's synced assets for My Stock: an account's characters, and one corporation hangar division.
 *
 * Only item, type, place and name columns are read. Nothing here touches tokens.
 * Results are cached for a few minutes: an account with many characters has a lot of assets.
 */
class PersonalAssets
{
    public const CACHE_SECONDS = 300;

    public function __construct(private readonly SdeTypes $sde, private readonly Locations $locations)
    {
    }

    /**
     * @param  list<int>  $characterIds  characters linked to the account right now
     * @return array{scan: AssetScanResult, syncedAt: ?string, withAssets: int}
     */
    public function scan(int $userId, array $characterIds, bool $fresh = false): array
    {
        sort($characterIds);
        $key = sprintf('custom-plugin:my-stock:scan:v2:%d:%s', $userId, sha1(implode(',', $characterIds)));
        if ($fresh) {
            Cache::forget($key);
        }

        $cached = Cache::get($key);
        if ($cached !== null) {
            return $cached;
        }
        // one scan at a time per account: a double click or a second tab waits for it and reads its result
        $lock = Cache::lock($key . ':lock', 120);
        try {
            $lock->block(20);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            return $this->load($characterIds);
        }
        try {
            $cached = Cache::get($key);
            if ($cached === null) {
                $cached = $this->load($characterIds);
                Cache::put($key, $cached, now()->addSeconds(self::CACHE_SECONDS));
            }

            return $cached;
        } finally {
            $lock->release();
        }
    }

    /**
     * Drops what is cached for the account: its characters may have changed.
     *
     * @param  list<int>  $characterIds
     */
    public function forget(int $userId, array $characterIds): void
    {
        sort($characterIds);
        Cache::forget(sprintf('custom-plugin:my-stock:scan:v2:%d:%s', $userId, sha1(implode(',', $characterIds))));
    }

    /**
     * Loose stock of one hangar division of a corporation. The caller has checked the user may see it.
     *
     * @return array<int, int> type id => quantity
     */
    public function corporationHangar(int $corporationId, int $locationId, int $division, bool $fresh = false): array
    {
        $key = sprintf('custom-plugin:my-stock:corp-hangar:v1:%d:%d:%d', $corporationId, $locationId, $division);
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, now()->addSeconds(self::CACHE_SECONDS), function () use ($corporationId, $locationId, $division): array {
            $offices = DB::table('corporation_assets')->where('corporation_id', $corporationId)
                ->where('location_id', $locationId)->where('location_flag', 'OfficeFolder')
                ->pluck('item_id')->map(static fn ($id): int => (int) $id)->all();
            if ($offices === []) {
                return [];
            }
            $ships = $this->sde->allShipTypeIds();
            $columns = ['item_id', 'type_id', 'quantity', 'location_id', 'is_singleton'];

            return CorpHangarStock::read(
                DB::table('corporation_assets')->where('corporation_id', $corporationId)->whereIn('location_id', $offices)
                    ->where('location_flag', 'CorpSAG' . $division)->get($columns)->map(static fn ($r): array => (array) $r)->all(),
                static fn (int $typeId): bool => isset($ships[$typeId]),
                static fn (array $ids): array => DB::table('corporation_assets')->where('corporation_id', $corporationId)
                    ->whereIn('location_id', $ids)->get($columns)->map(static fn ($r): array => (array) $r)->all(),
            );
        });
    }

    /**
     * @param  list<int>  $characterIds
     * @return array{scan: AssetScanResult, syncedAt: ?string, withAssets: int}
     */
    private function load(array $characterIds): array
    {
        if ($characterIds === []) {
            return ['scan' => AssetScan::scan([], [], static fn (): bool => false, static fn (): bool => false, static fn (): array => []), 'syncedAt' => null, 'withAssets' => 0];
        }

        $synced = DB::table('character_assets')->whereIn('character_id', $characterIds)
            ->groupBy('character_id')->selectRaw('character_id, MAX(updated_at) AS synced_at')->get();
        $syncedAt = $synced->max('synced_at');

        $capitals = $this->sde->capitalHullTypeIds();
        $ships = $this->sde->allShipTypeIds();
        $columns = ['item_id', 'type_id', 'quantity', 'location_id', 'location_type', 'location_flag', 'is_singleton', 'name', 'character_id'];

        // places first, so every root asset has its system before the scan starts
        $placeIds = [];
        foreach (array_chunk($characterIds, 500) as $chunk) {
            foreach (DB::table('character_assets')->whereIn('character_id', $chunk)->where('location_type', '!=', 'item')
                ->where('location_type', '!=', 'solar_system')->distinct()->pluck('location_id') as $id) {
                $placeIds[(int) $id] = (int) $id;
            }
        }
        $systems = $this->locations->systemsOf(array_values($placeIds));

        $roots = (function () use ($characterIds, $capitals, $columns): \Generator {
            foreach (array_chunk($characterIds, 500) as $chunk) {
                $query = DB::table('character_assets')->whereIn('character_id', $chunk)->where('location_type', '!=', 'item')
                    ->where(static function ($q) use ($capitals): void {
                        $q->where('location_flag', 'Hangar');
                        if ($capitals !== []) {
                            $q->orWhereIn('type_id', array_keys($capitals));
                        }
                    });
                foreach ($query->select($columns)->orderBy('item_id')->cursor() as $row) {
                    yield (array) $row;
                }
            }
        })();

        $scan = AssetScan::scan(
            $roots,
            $systems,
            static fn (int $typeId): bool => isset($ships[$typeId]),
            static fn (int $typeId): bool => isset($capitals[$typeId]),
            static fn (array $ids): array => DB::table('character_assets')->whereIn('character_id', $characterIds)
                ->where('location_type', 'item')->whereIn('location_id', $ids)->get($columns)->map(static fn ($r): array => (array) $r)->all(),
            fn (array $ids): array => $this->sde->chargeTypeIds($ids),
        );

        return ['scan' => $scan, 'syncedAt' => $syncedAt === null ? null : (string) $syncedAt, 'withAssets' => $synced->count()];
    }
}
