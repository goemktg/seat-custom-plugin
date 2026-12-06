<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * Picks the doctrine fit closest to a ship and lists what differs.
 *
 * Fitted modules decide the closest fit; hold shortfalls only break ties, and
 * among perfect matches the fit with more hold requirements wins (fit variants
 * that share modules but differ by fuel or container loadout).
 *
 * Two more differences are accepted: a charge loaded in a fitted module counts as the same charge
 * in the fit's cargo, and a rig of the same family at another tech level (Tech 1 for Tech 2 or the
 * other way round) counts as the fit's rig. Nothing else is equivalent.
 *
 * Items match by exact type id: a same-stat variant with another type id is a
 * different item. A refit fitted in place of the cargo item, or a fitted module
 * carried in cargo, is still the same type id and stays accepted.
 */
final class FitMatcher
{
    /**
     * @param  array<int, array{family: string, tier: int}>  $rigTiers  see RigTiers; empty accepts no tech level difference
     */
    public function __construct(private readonly array $rigTiers = [])
    {
    }

    /**
     * @param  list<CompiledFit>  $candidates
     */
    public function best(ShipSnapshot $ship, array $candidates): ?MatchResult
    {
        $best = null;
        $bestKey = null;
        foreach ($candidates as $fit) {
            [$missing, $extra] = $this->slotDiff($ship->slots, $fit->slots);
            [$cargoMissing, $cargoLeft] = $this->holdShortfall($ship->cargo, $fit->cargo, 'cargo');
            [$containerMissing, $containerLeft] = $this->holdShortfall($ship->container, $fit->container, 'container');
            $bayMissing = [];
            foreach ($fit->bays as $bay => $required) {
                array_push($bayMissing, ...$this->holdShortfall($ship->bays[$bay] ?? [], $required, (string) $bay)[0]);
            }

            // cargo containers are part of cargo too, so what the fit's containers use there is
            // not spare; fleet hangar containers are not in cargo and are taken to supply first
            foreach ($ship->container as $typeId => $qty) {
                $used = $qty - ($containerLeft[$typeId] ?? 0) - ($ship->fleetContainer[$typeId] ?? 0);
                if ($used > 0 && isset($cargoLeft[$typeId])) {
                    $cargoLeft[$typeId] = max(0, $cargoLeft[$typeId] - $used);
                }
            }

            // a refit the fit carries in cargo but the ship has fitted is still on board,
            // and so is a fitted module sitting in cargo beyond what the fit carries there.
            // Rigs are never swapped: removing a fitted rig destroys it.
            [$extraRigs, $extraSwappable] = self::splitRigs($extra);
            [$cargoMissing, $extraSwappable, $refits] = $this->cover($cargoMissing, $extraSwappable, false);
            // a charge loaded in a module is the fit's cargo charge; what the cargo lacks of it is
            // made up from the loaded stack (cargo and loaded add up)
            [$cargoMissing, , $loaded] = $this->cover($cargoMissing, self::lines($ship->loaded, 'cargo'), false);
            // a rig of the same family at the other tech level stands in for the fit's rig
            [$missingRigs, $missingSwappable] = self::splitRigs($missing);
            [$missingRigs, $extraRigs, $tiered] = $this->coverRigTiers($missingRigs, $extraRigs);
            $extra = [...$extraSwappable, ...$extraRigs];
            [$missingSwappable, , $stowed] = $this->cover($missingSwappable, self::lines($cargoLeft, 'cargo'), true);
            $missing = [...$missingSwappable, ...$missingRigs];

            $moduleMissing = self::total($missing) + count($fit->unresolved);
            $moduleScore = $moduleMissing + self::total($extra);
            $score = $moduleScore + self::total($cargoMissing) + self::total($containerMissing) + self::total($bayMissing);

            $key = [$moduleScore, $score, $moduleMissing, -$fit->requirementCount(), $fit->order, $fit->id];
            if ($bestKey === null || $key < $bestKey) {
                $bestKey = $key;
                $best = new MatchResult($fit, $score === 0, $score, $missing, $extra, $cargoMissing, $containerMissing, $bayMissing, $refits, $stowed, $loaded, $tiered);
            }
        }

        return $best;
    }

    /**
     * @param  array<string, array<int, int>>  $actual
     * @param  array<string, array<int, int>>  $expected
     * @return array{0: list<array{section: string, typeId: int, count: int}>, 1: list<array{section: string, typeId: int, count: int}>}
     */
    private function slotDiff(array $actual, array $expected): array
    {
        $missing = [];
        $extra = [];
        foreach (EftParser::SLOT_SECTIONS as $section) {
            $have = $actual[$section] ?? [];
            $want = $expected[$section] ?? [];
            $short = [];
            $over = [];
            foreach (array_keys($have + $want) as $typeId) {
                $delta = ($want[$typeId] ?? 0) - ($have[$typeId] ?? 0);
                if ($delta > 0) {
                    $short[$typeId] = $delta;
                } elseif ($delta < 0) {
                    $over[$typeId] = -$delta;
                }
            }

            foreach ($short as $typeId => $count) {
                if ($count > 0) {
                    $missing[] = ['section' => $section, 'typeId' => (int) $typeId, 'count' => $count];
                }
            }
            foreach ($over as $typeId => $count) {
                if ($count > 0) {
                    $extra[] = ['section' => $section, 'typeId' => (int) $typeId, 'count' => $count];
                }
            }
        }

        return [$missing, $extra];
    }

    /**
     * Minimum-quantity check by exact type id: more than required is fine.
     *
     * Returns the shortfall lines and what is left of the hold after the requirements.
     *
     * @param  array<int, int>  $actual
     * @param  array<int, int>  $required
     * @return array{0: list<array{section: string, typeId: int, count: int}>, 1: array<int, int>}
     */
    private function holdShortfall(array $actual, array $required, string $section): array
    {
        $available = $actual;
        $short = [];
        foreach ($required as $typeId => $need) {
            $used = min($need, $available[$typeId] ?? 0);
            $short[$typeId] = $need - $used;
            if ($used > 0) {
                $available[$typeId] -= $used;
            }
        }

        $out = [];
        foreach ($short as $typeId => $left) {
            if ($left > 0) {
                $out[] = ['section' => $section, 'typeId' => (int) $typeId, 'count' => $left];
            }
        }

        return [$out, $available];
    }

    /**
     * Fills needs from a pool of items found elsewhere on the ship, by exact type
     * id. Each covered line keeps the pool item's type id and
     * the need's section when $needSection, else the pool line's section.
     *
     * @param  list<array{section: string, typeId: int, count: int}>  $needs
     * @param  list<array{section: string, typeId: int, count: int}>  $pool
     * @return array{0: list<array{section: string, typeId: int, count: int}>, 1: list<array{section: string, typeId: int, count: int}>, 2: list<array{section: string, typeId: int, count: int}>}
     */
    private function cover(array $needs, array $pool, bool $needSection): array
    {
        $covered = [];
        foreach ($needs as $n => $need) {
            foreach ($pool as $p => $item) {
                if ($needs[$n]['count'] === 0) {
                    break;
                }
                if ($item['count'] === 0 || $item['typeId'] !== $need['typeId']) {
                    continue;
                }
                $used = min($needs[$n]['count'], $item['count']);
                $needs[$n]['count'] -= $used;
                $pool[$p]['count'] -= $used;
                $item['count'] -= $used;
                $section = $needSection ? $need['section'] : $item['section'];
                $key = $section . ':' . $item['typeId'];
                $covered[$key] ??= ['section' => $section, 'typeId' => $item['typeId'], 'count' => 0];
                $covered[$key]['count'] += $used;
            }
        }

        $left = static fn (array $lines): array => array_values(array_filter($lines, static fn (array $l): bool => $l['count'] > 0));

        return [$left($needs), $left($pool), array_values($covered)];
    }

    /**
     * Pairs a missing rig with a fitted spare rig of the same family and another tech level.
     * Exact type ids were netted before, so any same-family spare here differs in tech level.
     *
     * @param  list<array{section: string, typeId: int, count: int}>  $needs
     * @param  list<array{section: string, typeId: int, count: int}>  $spare
     * @return array{0: list<array{section: string, typeId: int, count: int}>, 1: list<array{section: string, typeId: int, count: int}>, 2: list<array{section: string, typeId: int, wantTypeId: int, shipTier: int, fitTier: int, count: int}>}
     */
    private function coverRigTiers(array $needs, array $spare): array
    {
        $accepted = [];
        foreach ($needs as $n => $need) {
            $want = $this->rigTiers[$need['typeId']] ?? null;
            if ($want === null) {
                continue;
            }
            foreach ($spare as $s => $item) {
                $have = $this->rigTiers[$item['typeId']] ?? null;
                if ($needs[$n]['count'] === 0) {
                    break;
                }
                if ($item['count'] === 0 || $have === null || $have['family'] !== $want['family'] || $have['tier'] === $want['tier']) {
                    continue;
                }
                $used = min($needs[$n]['count'], $item['count']);
                $needs[$n]['count'] -= $used;
                $spare[$s]['count'] -= $used;
                $item['count'] -= $used;
                $accepted[] = ['section' => 'rig', 'typeId' => $item['typeId'], 'wantTypeId' => $need['typeId'],
                    'shipTier' => $have['tier'], 'fitTier' => $want['tier'], 'count' => $used];
            }
        }

        $left = static fn (array $lines): array => array_values(array_filter($lines, static fn (array $l): bool => $l['count'] > 0));

        return [$left($needs), $left($spare), $accepted];
    }

    /**
     * Slot lines split into rigs and the rest; rig lines come last in slotDiff order.
     *
     * @param  list<array{section: string, typeId: int, count: int}>  $lines
     * @return array{0: list<array{section: string, typeId: int, count: int}>, 1: list<array{section: string, typeId: int, count: int}>}
     */
    private static function splitRigs(array $lines): array
    {
        $rigs = [];
        $rest = [];
        foreach ($lines as $line) {
            if ($line['section'] === 'rig') {
                $rigs[] = $line;
            } else {
                $rest[] = $line;
            }
        }

        return [$rigs, $rest];
    }

    /**
     * @param  array<int, int>  $quantities
     * @return list<array{section: string, typeId: int, count: int}>
     */
    private static function lines(array $quantities, string $section): array
    {
        $out = [];
        foreach ($quantities as $typeId => $count) {
            if ($count > 0) {
                $out[] = ['section' => $section, 'typeId' => (int) $typeId, 'count' => $count];
            }
        }

        return $out;
    }

    /** @param list<array{count: int}> $lines */
    private static function total(array $lines): int
    {
        return array_sum(array_column($lines, 'count'));
    }
}
