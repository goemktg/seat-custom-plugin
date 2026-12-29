<?php

namespace Goemktg\Seat\SeatCustomPlugin\Http\Controllers;

use Goemktg\Seat\SeatCustomPlugin\Services\IndustryRefreshes;
use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Goemktg\Seat\SeatCustomPlugin\Support\IndustryRoles;
use Goemktg\Seat\SeatCustomPlugin\Support\PageNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Seat\Eveapi\Models\Assets\CharacterAsset;
use Seat\Eveapi\Models\Assets\CorporationAsset;
use Seat\Eveapi\Models\Character\CharacterAffiliation;
use Seat\Eveapi\Models\Character\CharacterBlueprint;
use Seat\Eveapi\Models\Character\CharacterInfo;
use Seat\Eveapi\Models\Character\CharacterRole;
use Seat\Eveapi\Models\Corporation\CorporationBlueprint;
use Seat\Eveapi\Models\Corporation\CorporationInfo;
use Seat\Eveapi\Models\Corporation\CorporationRole;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\User;

/**
 * What SeAT's own /api/v2 lacks for the industry planner: who is CEO or Director, blueprints, and where
 * assets are with the time they were last refreshed.
 * Read only, behind SeAT's api.request and api.auth middleware like the Discord link lookup.
 */
class IndustryController extends Controller
{
    private const PER_PAGE = 1000;

    /**
     * GET /api/v2/custom-plugin/industry/roles/{sub}
     */
    public function roles(string $sub): JsonResponse
    {
        $user = User::find(self::id($sub));
        if ($user === null) {
            return response()->json(['message' => 'user not found'], 404);
        }

        // the same list as associated_character_ids of GET /api/v2/users/{id}
        $characters = $user->active ? $user->associatedCharacterIds() : [];
        $corporations = CharacterAffiliation::whereIn('character_id', $characters)
            ->pluck('corporation_id', 'character_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $ceos = CorporationInfo::whereIn('corporation_id', array_values($corporations))
            ->pluck('ceo_id', 'corporation_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $directors = CharacterRole::whereIn('character_id', $characters)
            ->where('scope', 'roles')
            ->where('role', 'Director')
            ->pluck('character_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
        $listed = CorporationRole::whereIn('character_id', $directors)
            ->whereIn('corporation_id', array_values($corporations))
            ->where('type', 'roles')
            ->where('role', 'Director')
            ->get(['corporation_id', 'character_id'])
            ->map(static fn ($row): array => [(int) $row->corporation_id, (int) $row->character_id])
            ->all();

        return response()->json(['data' => [
            'user_id' => (int) $user->id,
            'corporations' => IndustryRoles::of($corporations, $ceos, $directors, $listed),
        ]]);
    }

    /**
     * GET /api/v2/custom-plugin/industry/blueprints/{kind}/{id}?page=N
     */
    public function blueprints(Request $request, string $kind, string $id): JsonResponse
    {
        $page = PageNumber::parse($request->query('page'));
        if ($page === null) {
            return response()->json(['message' => 'page must be a positive number'], 422);
        }

        $owner = self::id($id);
        // the route allows only these two kinds
        $query = $kind === 'character'
            ? CharacterBlueprint::where('character_id', $owner)
            : CorporationBlueprint::where('corporation_id', $owner);

        $total = (clone $query)->count();
        $rows = $query->orderBy('item_id')
            ->forPage($page, self::PER_PAGE)
            ->toBase()
            ->get(['item_id', 'type_id', 'quantity', 'runs']);

        return response()->json([
            'data' => $rows->map(static fn (object $row): array => [
                'item_id' => (int) $row->item_id,
                'type_id' => (int) $row->type_id,
                'quantity' => (int) $row->quantity,
                'runs' => (int) $row->runs,
            ])->all(),
            'meta' => [
                'owner' => [$kind => $owner],
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / self::PER_PAGE)),
                'total' => $total,
            ],
        ]);
    }

    /**
     * GET /api/v2/custom-plugin/industry/locations/{kind}/{id}?page=N
     */
    public function locations(Request $request, IndustryRefreshes $refreshes, Locations $places, string $kind, string $id): JsonResponse
    {
        $page = PageNumber::parse($request->query('page'));
        if ($page === null) {
            return response()->json(['message' => 'page must be a positive number [E-SCP-IND-001]'], 422);
        }

        $owner = self::id($id);
        $query = $kind === 'character'
            ? CharacterAsset::where('character_id', $owner)
            : CorporationAsset::where('corporation_id', $owner);

        // read before the rows, so a run ending meanwhile cannot stamp older rows as newer
        $times = $refreshes->of($kind, $owner);
        $total = (clone $query)->count();
        $rows = (clone $query)->orderBy('item_id')
            ->forPage($page, self::PER_PAGE)
            ->toBase()
            ->get(['item_id', 'type_id', 'quantity', 'location_id', 'location_type', 'location_flag']);

        $meta = [
            'owner' => [$kind => $owner],
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($total / self::PER_PAGE)),
            'total' => $total,
        ];
        if ($page === 1) {
            $name = $kind === 'character'
                ? CharacterInfo::where('character_id', $owner)->value('name')
                : CorporationInfo::where('corporation_id', $owner)->value('name');
            // item ids of containers and ships match no station or structure, so they drop out here
            $names = $places->known((clone $query)->distinct()->pluck('location_id')->map(static fn ($id): int => (int) $id)->all());
            ksort($names);
            $meta['name'] = $name === null ? null : (string) $name;
        }
        $meta['assets_at'] = $times['assets'];
        $meta['jobs_at'] = $times['jobs'];
        if ($page === 1) {
            $meta['locations'] = array_map(
                static fn (int $id, string $name): array => ['id' => $id, 'name' => $name],
                array_keys($names),
                array_values($names)
            );
        }

        return response()->json([
            'data' => $rows->map(static fn (object $row): array => [
                'item_id' => (int) $row->item_id,
                'type_id' => (int) $row->type_id,
                'quantity' => (int) $row->quantity,
                'location_id' => (int) $row->location_id,
                'location_type' => (string) $row->location_type,
                'location_flag' => (string) $row->location_flag,
            ])->all(),
            'meta' => $meta,
        ]);
    }

    /**
     * The route admits 1 to 19 digits without a leading zero; a number past the integer range is nobody.
     */
    private static function id(string $value): int
    {
        abort_if((string) (int) $value !== $value, 404);

        return (int) $value;
    }
}
