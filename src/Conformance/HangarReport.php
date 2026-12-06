<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * The Hangar Check page's content for one staging: ships needing fixes,
 * ships not named after any fit, and per-fit target vs ready counts.
 *
 * A ship is checked only against fits whose name is exactly the ship's
 * in-game name (surrounding whitespace aside) and whose hull is the ship's.
 * A ship name may end in "| <number>" (ShipName); that ending is the ship's
 * number and is left out of the fit name compare.
 */
final class HangarReport
{
    /** Tab of the fits several followed doctrines share. */
    public const SHARED_TAB = 'Shared';

    /**
     * @param  list<array{ship: ShipSnapshot, match: MatchResult, number: ?int, duplicate: ?array{count: int, divisions: array<int, int>}}>  $problems
     *         in fit order, then ship number (ships without one last), division, name; number is the one in the ship's
     *         name; duplicate is set when another ship of the same fit carries the same number (ready ones count too):
     *         how many ships have it and in which hangar division (0 = none) 
     * @param  list<ShipSnapshot>  $unmatched  ships with no fit of their name and hull; hinted ones first
     * @param  array<int, string>  $suggestions  unmatched ship item id => exact name of a same-hull fit
     *         that differs only in case or spacing
     * @param  list<array{fitId: int, name: string, target: int, named: int, match: int, needFix: int, short: int, missing: int, fit: CompiledFit, duplicates: list<array{number: int, count: int, divisions: array<int, int>}>}>  $fits
     *         duplicates: the numbers more than one named ship of the fit carries, lowest first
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
     */
    public static function build(array $ships, array $fits, array $targets, FitMatcher $matcher, callable $isShip): self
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
        $numbers = [];
        foreach ($ships as $ship) {
            if (! $isShip($ship->typeId)) {
                continue;
            }
            $parsed = ShipName::split($ship->name, static fn (string $fitName): bool => isset($byName[$fitName][$ship->typeId]));
            $key = $parsed['fit'];
            $candidates = $key === '' ? [] : ($byName[$key][$ship->typeId] ?? []);
            if ($candidates === []) {
                $unmatched[] = $ship;
                $hint = $key === '' ? null : ($byLooseName[self::looseKey($key)][$ship->typeId] ?? null);
                if ($hint !== null) {
                    // keep the ship's own number in the name to rename to
                    $suggestions[$ship->itemId] = $hint . ($parsed['number'] === null ? '' : ' | ' . $parsed['number']);
                }
                continue;
            }
            $match = $matcher->best($ship, $candidates);
            $fitId = $match->fit->id;
            $namedShips[$fitId][] = $ship;
            $numbers[$ship->itemId] = $parsed['number'];
            if ($match->conformant) {
                $matchCount[$fitId] = ($matchCount[$fitId] ?? 0) + 1;
                $conformant++;
                continue;
            }
            $needFixCount[$fitId] = ($needFixCount[$fitId] ?? 0) + 1;
            $problems[] = ['ship' => $ship, 'match' => $match];
        }

        $duplicates = self::duplicates($namedShips, $numbers);
        foreach ($problems as $i => $problem) {
            $number = $numbers[$problem['ship']->itemId];
            $problems[$i]['number'] = $number;
            $problems[$i]['duplicate'] = $number === null ? null : ($duplicates[$problem['match']->fit->id][$number] ?? null);
        }

        // strcmp, not <=>: PHP compares two numeric strings as numbers, which is not a total order
        usort($problems, static fn (array $a, array $b): int => ($a['match']->fit->order <=> $b['match']->fit->order)
            ?: (($a['number'] ?? PHP_INT_MAX) <=> ($b['number'] ?? PHP_INT_MAX))
            ?: (($a['ship']->division ?? PHP_INT_MAX) <=> ($b['ship']->division ?? PHP_INT_MAX))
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
                'duplicates' => array_values($duplicates[$fit->id] ?? []),
            ];
        }

        return new self($problems, $unmatched, $suggestions, $rows, $conformant);
    }

    /**
     * The numbers that more than one named ship of a fit carries (ready ships included, so a number does not
     * turn up as a duplicate only while another ship is wrong). A ship of another fit with the same number is
     * no duplicate. Ships in different hangar divisions of the staging still count against each other.
     *
     * @param  array<int, list<ShipSnapshot>>  $namedShips  fit id => its named ships
     * @param  array<int, ?int>  $numbers  ship item id => the number in its name
     * @return array<int, array<int, array{number: int, count: int, divisions: array<int, int>}>> fit id => number => facts, lowest number first
     */
    private static function duplicates(array $namedShips, array $numbers): array
    {
        $out = [];
        foreach ($namedShips as $fitId => $ships) {
            $byNumber = [];
            foreach ($ships as $ship) {
                $number = $numbers[$ship->itemId] ?? null;
                if ($number !== null) {
                    $byNumber[$number][] = $ship;
                }
            }
            ksort($byNumber);
            foreach ($byNumber as $number => $same) {
                if (count($same) < 2) {
                    continue;
                }
                $divisions = [];
                foreach ($same as $ship) {
                    $divisions[$ship->division ?? 0] = ($divisions[$ship->division ?? 0] ?? 0) + 1;
                }
                ksort($divisions);
                $out[$fitId][$number] = ['number' => $number, 'count' => count($same), 'divisions' => $divisions];
            }
        }

        return $out;
    }

    /** "Div 4 ×2, Div 6" for a duplicate's divisions (0 = a ship outside any hangar division). */
    public static function placesText(array $divisions): string
    {
        $parts = [];
        foreach ($divisions as $division => $count) {
            $parts[] = ($division === 0 ? 'no division' : 'Div ' . $division) . ($count > 1 ? ' ×' . $count : '');
        }

        return implode(', ', $parts);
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
        $duplicates = array_column($this->fits, 'duplicates', 'fitId');
        $groups = [];
        foreach ($this->problems as $problem) {
            $fit = $problem['match']->fit;
            $groups[$fit->id] ??= ['fit' => $fit, 'named' => $named[$fit->id] ?? 0, 'duplicates' => $duplicates[$fit->id] ?? [], 'problems' => []];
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
