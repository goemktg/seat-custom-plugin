<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\EftParser;
use Goemktg\Seat\SeatCustomPlugin\Conformance\FitCompiler;
use Goemktg\Seat\SeatCustomPlugin\Conformance\FitName;
use Goemktg\Seat\SeatCustomPlugin\Conformance\QuantityLines;
use Goemktg\Seat\SeatCustomPlugin\Services\FitInput;
use Goemktg\Seat\SeatCustomPlugin\Services\SdeTypes;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\FitSet;
use Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock\Rules;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Validates the form of a user's own fit. Same checks as a corporation fit's form (every item name must
 * resolve), without doctrine, corporation or staging.
 */
class PersonalFitInput
{
    public function __construct(private readonly SdeTypes $sde)
    {
    }

    /**
     * @return array{fit_name: string, ship_type_id: int, eft: string, bays: ?array, container: ?array, target: int}
     *
     * @throws ValidationException
     */
    public function parse(Request $request): array
    {
        $data = $request->validate([
            'fit_name' => ['nullable', 'string', 'max:100'],
            'eft' => ['required', 'string', 'max:20000'],
            'fuel_bay' => ['nullable', 'string', 'max:5000'],
            'fleet_hangar' => ['nullable', 'string', 'max:5000'],
            'fighter_bay' => ['nullable', 'string', 'max:5000'],
            'ship_maintenance_bay' => ['nullable', 'string', 'max:5000'],
            'container' => ['nullable', 'string', 'max:5000'],
            'target' => ['nullable', 'integer', 'min:0', 'max:' . Rules::MAX_TARGET],
        ], [], ['target' => 'wanted ships']);

        $errors = [];
        $lookup = fn (array $names) => $this->sde->lookup($names);

        try {
            $parsed = EftParser::parse($data['eft']);
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessages(['eft' => 'Paste the fit in EFT format, starting with a line like [Zirnitra, Fit name].']);
        }
        $hull = $lookup([$parsed->shipName])[mb_strtolower($parsed->shipName)] ?? null;
        if ($hull === null || $this->sde->shipTypeIds([$hull['id']]) === []) {
            $errors['eft'][] = sprintf('"%s" in the first line is not a ship name.', $parsed->shipName);
        }

        $bays = [];
        foreach (FitInput::BAY_FIELDS as $field => $bay) {
            $resolved = QuantityLines::resolve(preg_split('/\r\n|\r|\n/', (string) ($data[$field] ?? '')) ?: [], $lookup);
            if ($resolved->unresolved !== []) {
                $errors[$field][] = 'Unknown items: ' . implode(', ', $resolved->unresolved) . '. Write one item per line as "Name 100" or "Name x100".';
            }
            if ($resolved->counts !== []) {
                $bays[$bay] = FitInput::items($resolved->counts, $resolved->names);
            }
        }
        $container = QuantityLines::resolve(preg_split('/\r\n|\r|\n/', (string) ($data['container'] ?? '')) ?: [], $lookup);
        if ($container->unresolved !== []) {
            $errors['container'][] = 'Unknown items: ' . implode(', ', $container->unresolved) . '. Write one item per line as "Name 4" or "Name x4".';
        }
        if ($hull !== null) {
            $compiled = FitCompiler::compile(0, '', '', $hull['id'], 0, $data['eft'], [], [], $lookup);
            if ($compiled->unresolved !== []) {
                $errors['eft'][] = 'Unknown items in the EFT: ' . implode(', ', $compiled->unresolved) . '. Check the spelling against the in-game name.';
            }
        }

        $name = FitName::resolve($data['fit_name'] ?? null, $parsed->fitName, '');
        if ($name === '') {
            $errors['fit_name'][] = 'Type a fit name. A ship is counted for this fit only when it carries exactly this name in game.';
        } elseif (mb_strlen($name) > 100) {
            $errors['fit_name'][] = 'The fit name from the EFT\'s first line is longer than 100 characters. Type a shorter fit name.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'fit_name' => $name,
            'ship_type_id' => (int) $hull['id'],
            'eft' => $data['eft'],
            'bays' => $bays === [] ? null : $bays,
            'container' => $container->counts === [] ? null : FitInput::items($container->counts, $container->names),
            'target' => (int) ($data['target'] ?? 0),
        ];
    }

    /**
     * Refuses a name already taken on the same hull by another line. Called with the lines read under the
     * user's lock, so two saves at once cannot both pass.
     *
     * @param  list<array>  $set  from PersonalStockService::fitSet()
     *
     * @throws ValidationException
     */
    public static function assertFree(array $set, int $shipTypeId, string $name, ?int $ignoreId = null): void
    {
        $clash = FitSet::clash($set, $shipTypeId, $name, $ignoreId);
        if ($clash !== null) {
            throw ValidationException::withMessages(['fit_name' => self::clashMessage($set, $clash)]);
        }
    }

    /**
     * The same refusal for a line that points at a corporation fit, whose name comes from the fit.
     *
     * @param  list<array>  $set
     *
     * @throws ValidationException
     */
    public static function assertFreeFor(array $set, int $shipTypeId, string $name): void
    {
        $clash = FitSet::clash($set, $shipTypeId, $name);
        if ($clash !== null) {
            throw ValidationException::withMessages(['corp_fit_id' => self::clashMessage($set, $clash)]);
        }
    }

    /** @param list<array> $set */
    public static function clashMessage(array $set, int $lineId): string
    {
        $other = array_values(array_filter($set, static fn (array $e): bool => $e['id'] === $lineId))[0] ?? null;

        return sprintf(
            'You already have a line named "%s" on this hull. A ship is counted for one fit by name and hull, so give this one a different name. Names that differ only in upper and lower case or accents count as the same.',
            $other['name'] ?? '',
        );
    }
}
