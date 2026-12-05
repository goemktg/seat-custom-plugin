<?php

namespace Goemktg\Seat\SeatCustomPlugin\Http\Controllers;

use Goemktg\Seat\SeatCustomPlugin\Models\DoctrineFit;
use Goemktg\Seat\SeatCustomPlugin\Models\PersonalFit;
use Goemktg\Seat\SeatCustomPlugin\Models\PersonalStockSettings;
use Goemktg\Seat\SeatCustomPlugin\Services\CorporationAccess;
use Goemktg\Seat\SeatCustomPlugin\Services\FitInput;
use Goemktg\Seat\SeatCustomPlugin\Services\Locations;
use Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock\PersonalAssets;
use Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock\PersonalFitInput;
use Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock\PersonalStockService;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\FitSet;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Rules;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Seat\Web\Http\Controllers\Controller;

/**
 * My Stock: ships and stock of the signed-in user's own characters against their own fit lines.
 *
 * Every read and write is limited to the signed-in user's rows (user id from the session, never from
 * the request). Corporation data is only read where the user holds the permission at that moment.
 */
class PersonalStockController extends Controller
{
    public function index(Request $request, PersonalStockService $service)
    {
        $userId = (int) $request->user()->id;
        $view = $service->view($userId);

        return view('custom-plugin::my-stock.index', $view + [
            'corporationFits' => $service->corporationFitChoices($service->fitSet($userId)),
            'hangarChoices' => $service->hangarChoices(),
            'limits' => ['fits' => Rules::MAX_FITS, 'systems' => Rules::MAX_SYSTEMS, 'target' => Rules::MAX_TARGET],
        ]);
    }

    /** Drops what is cached for the account and reads the assets again. */
    public function refresh(Request $request, PersonalStockService $service, PersonalAssets $assets)
    {
        $userId = (int) $request->user()->id;
        $assets->forget($userId, $service->characters($userId)['active']);
        $settings = PersonalStockSettings::for($userId);
        if ($settings['corporationId'] !== null && $service->mayReadAssets($settings['corporationId'])) {
            $assets->corporationHangar($settings['corporationId'], $settings['locationId'], $settings['division'], true);
        }

        return redirect()->route('custom-plugin.my-stock.index')->with('success', 'Reading your assets again.');
    }

    public function create()
    {
        return $this->form(null);
    }

    public function edit(Request $request, int $fit)
    {
        return $this->form($this->ownFit($request, $fit));
    }

    public function store(Request $request, PersonalFitInput $input, PersonalStockService $service)
    {
        $valid = $input->parse($request);
        $userId = (int) $request->user()->id;

        $this->locked($userId, function () use ($valid, $userId, $service): void {
            $set = $service->fitSet($userId);
            $this->assertRoom($set);
            PersonalFitInput::assertFree($set, $valid['ship_type_id'], $valid['fit_name']);
            PersonalFit::create($this->attributes($userId, $valid));
        });

        return redirect()->route('custom-plugin.my-stock.index')->with('success', sprintf('Saved fit "%s".', $valid['fit_name']));
    }

    public function update(Request $request, int $fit, PersonalFitInput $input, PersonalStockService $service)
    {
        $model = $this->ownFit($request, $fit);
        $valid = $input->parse($request);
        $userId = (int) $request->user()->id;

        $this->locked($userId, function () use ($model, $valid, $userId, $service): void {
            PersonalFitInput::assertFree($service->fitSet($userId), $valid['ship_type_id'], $valid['fit_name'], (int) $model->id);
            $model->fill($this->attributes($userId, $valid))->save();
        });

        return redirect()->route('custom-plugin.my-stock.index')->with('success', sprintf('Saved fit "%s".', $valid['fit_name']));
    }

    /** Removes a line of the user's own; for a line pointing at a corporation fit, only the line: the fit stays. */
    public function destroy(Request $request, int $fit)
    {
        $model = $this->ownLine($request, $fit);
        $model->delete();

        return redirect()->route('custom-plugin.my-stock.index')->with('success', 'Removed the line from your list.');
    }

    public function storeCorporationFit(Request $request, PersonalStockService $service, CorporationAccess $access)
    {
        $data = $request->validate(['corp_fit_id' => ['required', 'integer', 'min:1']]);
        $userId = (int) $request->user()->id;
        $allowed = $access->allowed()->pluck('corporation_id')->map(static fn ($id): int => (int) $id)->all();
        // not found and not allowed look the same: the form never says whether a fit exists
        $fit = DoctrineFit::whereIn('corporation_id', $allowed)->find((int) $data['corp_fit_id']);
        if ($fit === null) {
            throw ValidationException::withMessages(['corp_fit_id' => 'Choose one of the listed corporation fits.']);
        }

        $this->locked($userId, function () use ($fit, $userId, $service): void {
            $set = $service->fitSet($userId);
            $this->assertRoom($set);
            if (in_array((int) $fit->id, array_filter(array_column($set, 'corpFitId')), true)) {
                throw ValidationException::withMessages(['corp_fit_id' => 'This fit is already on your list.']);
            }
            PersonalFitInput::assertFreeFor($set, (int) $fit->ship_type_id, (string) $fit->fit_name);
            PersonalFit::create(['user_id' => $userId, 'corp_fit_id' => $fit->id, 'target' => 0]);
        });

        return redirect()->route('custom-plugin.my-stock.index')
            ->with('success', sprintf('Added "%s". Set how many you want.', $fit->fit_name));
    }

    /** The wanted number of each line, saved together. */
    public function updateTargets(Request $request)
    {
        $data = $request->validate([
            'targets' => ['nullable', 'array', 'max:' . Rules::MAX_FITS],
            'targets.*' => ['nullable', 'integer', 'min:0', 'max:' . Rules::MAX_TARGET],
        ], [], ['targets.*' => 'wanted ships']);

        $userId = (int) $request->user()->id;
        $own = DB::table(PersonalFit::TABLE)->where('user_id', $userId)->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        DB::transaction(function () use ($data, $own, $userId): void {
            foreach ($data['targets'] ?? [] as $lineId => $target) {
                // only the user's own lines: an id of someone else's line is ignored
                if (in_array((int) $lineId, $own, true)) {
                    DB::table(PersonalFit::TABLE)->where('user_id', $userId)->where('id', (int) $lineId)
                        ->update(['target' => (int) $target, 'updated_at' => now()]);
                }
            }
        });

        return redirect()->route('custom-plugin.my-stock.index')->with('success', 'Saved the wanted numbers.');
    }

    public function storeSystem(Request $request, Locations $locations)
    {
        $data = $request->validate(['system' => ['required', 'string', 'max:100']]);
        $userId = (int) $request->user()->id;
        $system = $locations->systemByName($data['system']);
        if ($system === null) {
            throw ValidationException::withMessages(['system' => 'No solar system has this name. Write it as in game, e.g. Nisuwa.']);
        }
        $this->locked($userId, function () use ($userId, $system): void {
            $have = PersonalStockSettings::for($userId)['systems'];
            if (! in_array($system['id'], $have, true) && count($have) >= Rules::MAX_SYSTEMS) {
                throw ValidationException::withMessages(['system' => sprintf('You can count at most %d systems.', Rules::MAX_SYSTEMS)]);
            }
            PersonalStockSettings::addSystem($userId, $system['id']);
        });

        return redirect()->route('custom-plugin.my-stock.index')->with('success', sprintf('Now counting %s.', $system['name']));
    }

    public function destroySystem(Request $request, int $system)
    {
        PersonalStockSettings::removeSystem((int) $request->user()->id, $system);

        return redirect()->route('custom-plugin.my-stock.index')->with('success', 'Removed the system.');
    }

    public function updateSettings(Request $request, PersonalStockService $service)
    {
        $data = $request->validate([
            'include_current' => ['nullable', 'boolean'],
            'hangar' => ['nullable', 'string', 'max:40'],
            'division' => ['nullable', 'integer', 'between:1,7'],
        ]);
        $userId = (int) $request->user()->id;

        $corporationId = $locationId = $division = null;
        if (($data['hangar'] ?? '') !== '') {
            // only a corporation and office the user may read assets of right now
            $choice = collect($service->hangarChoices())->firstWhere('value', $data['hangar']);
            // the saved choice stays when access was lost meanwhile, so saving other settings does not erase it
            $stored = PersonalStockSettings::for($userId);
            if ($choice === null && $stored['corporationId'] !== null && $data['hangar'] === $stored['corporationId'] . ':' . $stored['locationId']) {
                $choice = ['corporationId' => $stored['corporationId'], 'locationId' => $stored['locationId']];
            }
            if ($choice === null) {
                throw ValidationException::withMessages(['hangar' => 'Choose a corporation hangar from the list. You need SeAT\'s asset permission for the corporation.']);
            }
            if (($data['division'] ?? null) === null) {
                throw ValidationException::withMessages(['division' => 'Choose the hangar division.']);
            }
            [$corporationId, $locationId, $division] = [$choice['corporationId'], $choice['locationId'], (int) $data['division']];
        }

        PersonalStockSettings::save($userId, $request->boolean('include_current'), $corporationId, $locationId, $division);

        return redirect()->route('custom-plugin.my-stock.index')->with('success', 'Saved the settings.');
    }

    private function form(?PersonalFit $fit)
    {
        return view('custom-plugin::my-stock.form', ['fit' => $fit, 'bayFields' => FitInput::BAY_FIELDS]);
    }

    /** A line of the user's own fit (not a pointer line); another user's id is a 404. */
    private function ownFit(Request $request, int $id): PersonalFit
    {
        $model = $this->ownLine($request, $id);
        abort_if($model->corp_fit_id !== null, 404);

        return $model;
    }

    private function ownLine(Request $request, int $id): PersonalFit
    {
        return PersonalFit::where('user_id', (int) $request->user()->id)->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function attributes(int $userId, array $valid): array
    {
        return [
            'user_id' => $userId, 'corp_fit_id' => null, 'doctrine' => '',
            'fit_name' => $valid['fit_name'], 'ship_type_id' => $valid['ship_type_id'], 'eft' => $valid['eft'],
            'bays' => $valid['bays'], 'container' => $valid['container'], 'target' => $valid['target'],
        ];
    }

    /** @param list<array> $set */
    private function assertRoom(array $set): void
    {
        if (count($set) >= Rules::MAX_FITS) {
            throw ValidationException::withMessages(['fit_name' => sprintf('You can keep at most %d lines. Remove one first.', Rules::MAX_FITS)]);
        }
    }

    /**
     * Runs a change with the user's row locked, so two saves of one user (a second tab, a double click)
     * are checked one after the other. A clash caught only by the database key becomes a form error.
     */
    private function locked(int $userId, \Closure $change): void
    {
        try {
            DB::transaction(function () use ($userId, $change): void {
                DB::table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
                $change();
            });
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                throw ValidationException::withMessages(['fit_name' => 'A line with this name was just saved. Reload the page and try again.']);
            }
            throw $e;
        }
    }
}
