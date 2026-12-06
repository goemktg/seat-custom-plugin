<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * The Hangar Check page's content for one staging: ships needing fixes,
 * ships not named after any fit, and per-fit target vs ready counts.
 *
 * A ship is checked only against fits whose name is exactly the ship's
 * in-game name (surrounding whitespace aside) and whose hull is the ship's.
 */
final class HangarReport
{
    /** Tab of the fits several followed doctrines share. */
    public const SHARED_TAB = 'Shared';

    /**
     * @param  list<array{ship: ShipSnapshot, match: MatchResult, ordinal: int, inDivision: int}>  $problems  in fit order, then ship name;
     *         ordinal is the ship's place among the fit's named ships in its hangar division (ready ones too, in the
     *         chosen ShipOrder), inDivision how many there are, so the number of a ship does not move when another
     *         ship of the fit is fixed
     * @param  list<ShipSnapshot>  $unmatched  ships with no fit of their name and hull; hinted ones first
     * @param  array<int, string>  $suggestions  unmatched ship item id => exact name of a same-hull fit
     *         that differs only in case or spacing
     * @param  list<array{fitId: int, name: string, target: int, named: int, match: int, needFix: int, short: int, missing: int, fit: CompiledFit}>  $fits
     */
    private function __construct(
        public readonly array $problems,
        public readonly array $unmatched,
        public readonly array $suggestions,
        public readonly array $fits,
        public readonly int $conformantCount,
    ) {
    }

    /**
     * @param  list<ShipSnapshot>  $ships
     * @param  list<CompiledFit>  $fits  ordered as they should be listed
     * @param  array<int, int>  $targets  fit id => target at this staging
     * @param  callable(int): bool  $isShip  whether a type id is a ship hull
     * @param  array<int, string>  $hullNames  type id => hull type name, for the type order
     */
    public static function build(array $ships, array $fits, array $targets, FitMatcher $matcher, callable $isShip, string $order = ShipOrder::DEFAULT, array $hullNames = []): self
    {
        $byName = [];
        $byLooseName = [];
        foreach ($fits as $fit) {
            $byName[self::nameKey($fit->name)][$fit->shipTypeId][] = $fit;
            $byLooseName[self::looseKey($fit->name)][$fit->shipTypeId] ??= self::nameKey($fit->name);
        }

        $matchCount = [];
        $needFixCount = [];
        $problems = [];
        $unmatched = [];
        $suggestions = [];
        $conformant = 0;
        $namedShips = [];
        foreach ($ships as $ship) {
            if (! $isShip($ship->typeId)) {
                continue;
            }
            $key = self::nameKey($ship->name);
            $candidates = $key === '' ? [] : ($byName[$key][$ship->typeId] ?? []);
            if ($candidates === []) {
                $unmatched[] = $ship;
                $hint = $key === '' ? null : ($byLooseName[self::looseKey($key)][$ship->typeId] ?? null);
                if ($hint !== null) {
                    $suggestions[$ship->itemId] = $hint;
                }
                continue;
            }
            $match = $matcher->best($ship, $candidates);
            $fitId = $match->fit->id;
            $namedShips[$fitId][] = $ship;
            if ($match->conformant) {
                $matchCount[$fitId] = ($matchCount[$fitId] ?? 0) + 1;
                $conformant++;
                continue;
            }
            $needFixCount[$fitId] = ($needFixCount[$fitId] ?? 0) + 1;
            $problems[] = ['ship' => $ship, 'match' => $match];
        }

        $places = self::places($namedShips, $order, $hullNames);
        foreach ($problems as $i => $problem) {
            $problems[$i] += $places[$problem['ship']->itemId];
        }

        // strcmp, not <=>: PHP compares two numeric strings as numbers, which is not a total order
        usort($problems, static fn (array $a, array $b): int => ($a['match']->fit->order <=> $b['match']->fit->order)
            ?: strcmp((string) $a['ship']->name, (string) $b['ship']->name)
            ?: $a['ship']->itemId <=> $b['ship']->itemId);
        usort($unmatched, static fn (ShipSnapshot $a, ShipSnapshot $b): int => (isset($suggestions[$b->itemId]) <=> isset($suggestions[$a->itemId]))
            ?: strcmp((string) $a->name, (string) $b->name)
            ?: $a->itemId <=> $b->itemId);

        $rows = [];
        foreach ($fits as $fit) {
            $target = max(0, (int) ($targets[$fit->id] ?? 0));
            $match = $matchCount[$fit->id] ?? 0;
            $needFix = $needFixCount[$fit->id] ?? 0;
            $rows[] = [
                'fitId' => $fit->id,
                'name' => $fit->name,
                'target' => $target,
                'named' => $match + $needFix,
                'match' => $match,
                'needFix' => $needFix,
                'short' => max(0, $target - $match),
                // ships still to buy, or to rename after this fit
                'missing' => max(0, $target - $match - $needFix),
                'fit' => $fit,
            ];
        }

        return new self($problems, $unmatched, $suggestions, $rows, $conformant);
    }

    /**
     * Each named ship's place among the named ships of its fit in the same hangar division.
     *
     * @param  array<int, list<ShipSnapshot>>  $namedShips  fit id => its named ships
     * @param  array<int, string>  $hullNames
     * @return array<int, array{ordinal: int, inDivision: int}> ship item id => 1-based place and the count it is among
     */
    private static function places(array $namedShips, string $order, array $hullNames): array
    {
        $out = [];
        foreach ($namedShips as $ships) {
            $byDivision = [];
            foreach ($ships as $ship) {
                $byDivision[$ship->division ?? 0][] = $ship;
            }
            foreach ($byDivision as $inDivision) {
                usort($inDivision, static fn (ShipSnapshot $a, ShipSnapshot $b): int => ShipOrder::compare($a, $b, $order, $hullNames));
                foreach ($inDivision as $i => $ship) {
                    $out[$ship->itemId] = ['ordinal' => $i + 1, 'inDivision' => count($inDivision)];
                }
            }
        }

        return $out;
    }

    /** 1 -> "st", 2 -> "nd", 3 -> "rd", 11 -> "th" */
    public static function ordinalSuffix(int $n): string
    {
        if (in_array($n % 100, [11, 12, 13], true)) {
            return 'th';
        }

        return match ($n % 10) {1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'};
    }

    public function shortFitCount(): int
    {
        return count(array_filter($this->fits, static fn (array $row): bool => $row['short'] > 0));
    }

    /**
     * Problems split per fit, in fit order. Ships of one fit share its name,
     * so the page heads each group with the fit instead of repeating it.
     *
     * @return list<array{fit: CompiledFit, named: int, problems: list<array{ship: ShipSnapshot, match: MatchResult}>}>
     */
    public function problemGroups(): array
    {
        $named = array_column($this->fits, 'named', 'fitId');
        $groups = [];
        foreach ($this->problems as $problem) {
            $fit = $problem['match']->fit;
            $groups[$fit->id] ??= ['fit' => $fit, 'named' => $named[$fit->id] ?? 0, 'problems' => []];
            $groups[$fit->id]['problems'][] = $problem;
        }

        return array_values($groups);
    }

    /**
     * Problem groups split again per doctrine, in fit order, so a long list
     * can be shown one doctrine at a time. Fits that several followed doctrines
     * share go to one tab of their own, after the doctrines, so no ship is
     * listed twice.
     *
     * @param  list<int>  $sharedFitIds
     * @return list<array{doctrine: string, shared: bool, ships: int, fits: list<array{fit: CompiledFit, named: int, problems: list<array{ship: ShipSnapshot, match: MatchResult}>}>}>
     */
    public function doctrineGroups(array $sharedFitIds = []): array
    {
        $shared = array_flip($sharedFitIds);
        $doctrines = [];
        $sharedTab = null;
        foreach ($this->problemGroups() as $group) {
            if (isset($shared[$group['fit']->id])) {
                $sharedTab ??= ['doctrine' => self::SHARED_TAB, 'shared' => true, 'ships' => 0, 'fits' => []];
                $sharedTab['ships'] += count($group['problems']);
                $sharedTab['fits'][] = $group;
                continue;
            }
            $doctrine = $group['fit']->doctrine;
            $doctrines[$doctrine] ??= ['doctrine' => $doctrine, 'shared' => false, 'ships' => 0, 'fits' => []];
            $doctrines[$doctrine]['ships'] += count($group['problems']);
            $doctrines[$doctrine]['fits'][] = $group;
        }

        return [...array_values($doctrines), ...($sharedTab === null ? [] : [$sharedTab])];
    }

    /**
     * What a fit's heading sums up over all its ships to fix.
     *
     * @param  list<array{ship: ShipSnapshot, match: MatchResult}>  $problems
     * @return array{0: array<int, int>, 1: int} ships to fix per division (no-division ships left out, divisions ascending) and items to add
     */
    private static function groupFacts(array $problems): array
    {
        $divisions = [];
        $toAdd = 0;
        foreach ($problems as $problem) {
            $division = $problem['ship']->division;
            if ($division !== null) {
                $divisions[$division] = ($divisions[$division] ?? 0) + 1;
            }
            $toAdd += $problem['match']->itemsToAdd();
        }
        ksort($divisions);

        return [$divisions, $toAdd];
    }

    /**
     * Fit groups cut into pages of at most $perPage ships. A group cut at a page
     * end carries on at the top of the next page, marked as continued.
     *
     * @param  list<array{fit: CompiledFit, named: int, problems: list<array{ship: ShipSnapshot, match: MatchResult}>}>  $groups
     * @return non-empty-list<list<array{fit: CompiledFit, named: int, problems: list<array{ship: ShipSnapshot, match: MatchResult}>, continued: bool, needFix: int, divisions: array<int, int>, toAdd: int}>>
     *         needFix, divisions (division => ships to fix) and toAdd (items to add) count the whole group, not just this page's piece
     */
    public static function pages(array $groups, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $pages = [[]];
        $room = $perPage;
        foreach ($groups as $group) {
            $continued = false;
            $problems = $group['problems'];
            $group['needFix'] = count($problems);
            [$group['divisions'], $group['toAdd']] = self::groupFacts($problems);
            while ($problems !== []) {
                if ($room === 0) {
                    $pages[] = [];
                    $room = $perPage;
                }
                $piece = array_splice($problems, 0, $room);
                $pages[array_key_last($pages)][] = ['problems' => $piece, 'continued' => $continued] + $group;
                $room -= count($piece);
                $continued = true;
            }
        }

        return $pages;
    }

    /**
     * Items to add and remove summed by type over the given problems, largest
     * first. Accepted differences (refits, stowed) are not work and not counted.
     *
     * @param  iterable<array{match: MatchResult}>  $problems
     * @return array{add: array<int, int>, remove: array<int, int>}
     */
    public static function totals(iterable $problems): array
    {
        $add = [];
        $remove = [];
        foreach ($problems as $problem) {
            $match = $problem['match'];
            foreach ([$match->missing, $match->cargoMissing, $match->containerMissing, $match->bayMissing] as $lines) {
                foreach ($lines as $line) {
                    $add[$line['typeId']] = ($add[$line['typeId']] ?? 0) + $line['count'];
                }
            }
            foreach ($match->extra as $line) {
                $remove[$line['typeId']] = ($remove[$line['typeId']] ?? 0) + $line['count'];
            }
        }
        arsort($add);
        arsort($remove);

        return ['add' => $add, 'remove' => $remove];
    }

    /**
     * A fit row with nothing to show: no target, no ship named after it, and
     * no ledger records here ($stock null). A ledger count of 0 still shows.
     *
     * @param  array{target: int, named: int}  $row
     */
    public static function emptyRow(array $row, ?int $stock): bool
    {
        return $row['target'] === 0 && $row['named'] === 0 && $stock === null;
    }

    /**
     * What a fit group's heading names besides the fit: the hull, then the
     * doctrine unless it only repeats the hull or the fit name.
     *
     * @return list<string>
     */
    public static function headingParts(?string $hull, string $doctrine, string $fitName): array
    {
        $parts = [];
        $hull = self::nameKey($hull);
        if ($hull !== '') {
            $parts[] = $hull;
        }
        $doctrine = self::nameKey($doctrine);
        if ($doctrine !== '' && $doctrine !== $hull && $doctrine !== self::nameKey($fitName)) {
            $parts[] = $doctrine;
        }

        return $parts;
    }

    /**
     * Ships and fits pair up by exact name, case included; only surrounding
     * whitespace (Unicode spaces included) is ignored. An empty key never matches.
     */
    public static function nameKey(?string $name): string
    {
        // the lookbehind lets the trailing alternative start only at the head of a
        // whitespace run, so a long inner run is not rescanned from every position
        // (quadratic without PCRE JIT; EFT header names reach here uncapped)
        return (string) preg_replace('/^[\s\p{Z}]+|(?<![\s\p{Z}])[\s\p{Z}]+$/u', '', (string) $name);
    }

    /** Case- and spacing-insensitive key, used only to suggest the exact name. */
    private static function looseKey(string $name): string
    {
        return mb_strtolower((string) preg_replace('/[\s\p{Z}]+/u', ' ', self::nameKey($name)));
    }
}
