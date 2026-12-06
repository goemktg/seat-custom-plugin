<?php

namespace Goemktg\Seat\SeatCustomPlugin\Http\Controllers;

use Goemktg\Seat\SeatCustomPlugin\Services\CorporationAccess;
use Goemktg\Seat\SeatCustomPlugin\Services\Fuel\FuelService;
use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Goemktg\Seat\SeatCustomPlugin\Support\Fuel\FuelRules;
use Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock\PersonalStockService;
use Goemktg\Seat\SeatCustomPlugin\Support\LastCorporation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Seat\Eveapi\Models\Corporation\CorporationInfo;
use Seat\Web\Http\Controllers\Controller;

/**
 * Fuel: structure fuel time, what to add, and fuel stock. The corporation in the address is checked
 * against SeAT's structure permission by the route; the asset permission decides which numbers show.
 */
class FuelController extends Controller
{
    public function index(Request $request, CorporationAccess $access)
    {
        $corporations = $access->structureCorporations();
        $last = LastCorporation::pick($corporations->pluck('corporation_id')->all(), $request->cookie(LastCorporation::COOKIE));
        if ($last !== null) {
            return redirect()->route('custom-plugin.fuel.show', $last);
        }
        if ($corporations->count() === 1) {
            return redirect()->route('custom-plugin.fuel.show', $corporations->first()->corporation_id);
        }

        return view('custom-plugin::hangar.pick', [
            'corporations' => $corporations,
            'route' => 'custom-plugin.fuel.show',
            'title' => 'Fuel',
        ]);
    }

    public function show(Request $request, CorporationInfo $corporation, FuelService $service, PersonalStockService $personal, CorporationAccess $access)
    {
        Cookie::queue(LastCorporation::COOKIE, (string) $corporation->corporation_id, LastCorporation::MINUTES);
        $canAssets = Gate::allows(CorporationAccess::ASSET_ABILITY, $corporation);
        $characters = $personal->characters((int) $request->user()->id)['active'];
        $view = $service->view((int) $corporation->corporation_id, $characters, $canAssets);

        return view('custom-plugin::fuel.show', $view + [
            'corporation' => $corporation,
            'corporations' => $access->structureCorporations(),
            'canManage' => $canAssets,
            'reserveChoices' => $canAssets ? app(Locations::class)->officeLocations((int) $corporation->corporation_id) : [],
            'systemChoices' => app(Locations::class)->systemNames($service->systemChoiceIds((int) $corporation->corporation_id)),
            'maxSystems' => FuelService::MAX_SYSTEMS,
            'minDays' => FuelRules::MIN_DAYS,
            'maxDays' => FuelRules::MAX_DAYS,
        ]);
    }

    public function mark(Request $request, CorporationInfo $corporation, string $structure, FuelService $service)
    {
        $error = $service->mark((int) $corporation->corporation_id, (int) $structure, (int) $request->user()->id);

        return redirect()->route('custom-plugin.fuel.show', $corporation->corporation_id)
            ->with($error === null ? 'success' : 'error', $error ?? 'Noted. The refill is confirmed when SeAT shows a later fuel expiry.');
    }

    public function unmark(CorporationInfo $corporation, string $structure, FuelService $service)
    {
        $service->unmark((int) $corporation->corporation_id, (int) $structure);

        return redirect()->route('custom-plugin.fuel.show', $corporation->corporation_id)->with('success', 'Removed the note.');
    }

    /** Needs both SeAT permissions: the choices decide what the asset numbers mean. */
    public function settings(Request $request, CorporationInfo $corporation, FuelService $service, Locations $locations)
    {
        abort_unless(Gate::allows(CorporationAccess::ASSET_ABILITY, $corporation), 403);
        $data = $request->validate([
            'reserve' => ['nullable', 'integer', 'min:1'],
            'drill_days' => ['required', 'integer', 'between:' . FuelRules::MIN_DAYS . ',' . FuelRules::MAX_DAYS],
            'structure_days' => ['required', 'integer', 'between:' . FuelRules::MIN_DAYS . ',' . FuelRules::MAX_DAYS],
            'systems' => ['nullable', 'array', 'max:' . FuelService::MAX_SYSTEMS],
            'systems.*' => ['integer', 'min:1'],
        ]);

        $reserve = isset($data['reserve']) ? (int) $data['reserve'] : null;
        if ($reserve !== null && ! array_key_exists($reserve, $locations->officeLocations((int) $corporation->corporation_id))) {
            throw ValidationException::withMessages(['reserve' => 'Choose a place where the corporation has an office.']);
        }
        // only systems the page offered: those with a structure of this corporation, and those already saved
        $offered = array_flip($service->systemChoiceIds((int) $corporation->corporation_id));
        $ids = [];
        foreach ($data['systems'] ?? [] as $id) {
            if (! isset($offered[(int) $id])) {
                throw ValidationException::withMessages(['systems' => 'Choose systems from the list.']);
            }
            $ids[(int) $id] = (int) $id;
        }
        $service->saveSettings((int) $corporation->corporation_id, $reserve, array_values($ids), (int) $request->user()->id, (int) $data['drill_days'], (int) $data['structure_days']);

        return redirect()->route('custom-plugin.fuel.show', $corporation->corporation_id)->with('success', 'Saved the fuel settings.');
    }
}
