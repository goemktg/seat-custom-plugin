<?php

namespace Goemktg\Seat\SeatCustomPlugin\Http\Controllers;

use Goemktg\Seat\SeatCustomPlugin\Support\IndustryRoles;
use Goemktg\Seat\SeatCustomPlugin\Support\PageNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Seat\Eveapi\Models\Character\CharacterAffiliation;
use Seat\Eveapi\Models\Character\CharacterBlueprint;
use Seat\Eveapi\Models\Character\CharacterRole;
use Seat\Eveapi\Models\Corporation\CorporationBlueprint;
use Seat\Eveapi\Models\Corporation\CorporationInfo;
use Seat\Eveapi\Models\Corporation\CorporationRole;
use Seat\Web\Http\Controllers\Controller;
use Seat\Web\Models\User;

/**
 * What SeAT's own /api/v2 lacks for the industry planner: who is CEO or Director, and blueprints.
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
     * The route admits 1 to 19 digits without a leading zero; a number past the integer range is nobody.
     */
    private static function id(string $value): int
    {
        abort_if((string) (int) $value !== $value, 404);

        return (int) $value;
    }
}
