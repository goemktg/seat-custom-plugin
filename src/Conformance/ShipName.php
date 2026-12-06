<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * Reads a ship name of the form "<fit name> | <number>", for example "Napoc D | 10".
 *
 * The fit name is what a ship is paired with a fit by (the same exact, case-sensitive compare as before);
 * the number is the ship's own number, so a pilot can find it in the game by name. Spaces around the `|`
 * are free. The number is the digits after the last `|` (1 to 9 of them; "007" is 7). A name without
 * that ending has no number and is used whole as the fit name.
 */
final class ShipName
{
    /** @var non-empty-string */
    private const PATTERN = '/^(.*)\|[\s\p{Z}]*([0-9]{1,9})$/us';

    /**
     * @return array{fit: string, number: ?int} the fit name (trimmed) and the number, null when the name carries none
     */
    public static function parse(?string $name): array
    {
        $whole = HangarReport::nameKey($name);
        if (preg_match(self::PATTERN, $whole, $m) === 1) {
            $fit = HangarReport::nameKey($m[1]);
            if ($fit !== '') {
                return ['fit' => $fit, 'number' => (int) $m[2]];
            }
        }

        return ['fit' => $whole, 'number' => null];
    }

    /**
     * Like parse(), but a name that is itself a known fit name is kept whole, so a fit whose own name ends in
     * "| 2" keeps working.
     *
     * @param  callable(string): bool  $known  whether a fit of that name exists (for the ship's hull)
     * @return array{fit: string, number: ?int}
     */
    public static function split(?string $name, callable $known): array
    {
        $parsed = self::parse($name);
        if ($parsed['number'] !== null && ! $known($parsed['fit'])) {
            $whole = HangarReport::nameKey($name);
            if ($known($whole)) {
                return ['fit' => $whole, 'number' => null];
            }
        }

        return $parsed;
    }
}
