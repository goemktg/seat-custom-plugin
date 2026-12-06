<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * A ship compared with its closest doctrine fit. Each diff line is
 * ['section' => slot section, bay key, 'cargo' or 'container', 'typeId' => int, 'count' => int].
 */
final class MatchResult
{
    /**
     * @param  list<array{section: string, typeId: int, count: int}>  $missing
     * @param  list<array{section: string, typeId: int, count: int}>  $extra
     * @param  list<array{section: string, typeId: int, count: int}>  $cargoMissing
     * @param  list<array{section: string, typeId: int, count: int}>  $containerMissing
     * @param  list<array{section: string, typeId: int, count: int}>  $bayMissing
     * @param  list<array{section: string, typeId: int, count: int}>  $refits  fitted in this slot section, counted as the fit's cargo item
     * @param  list<array{section: string, typeId: int, count: int}>  $stowed  carried in cargo, counted as fitted in this slot section
     * @param  list<array{section: string, typeId: int, count: int}>  $loaded  charges loaded in fitted modules, counted as the fit's cargo charge
     * @param  list<array{section: string, typeId: int, wantTypeId: int, shipTier: int, fitTier: int, count: int}>  $rigTiers  a rig of the same family at another tech level, counted as the fit's rig; typeId is the fitted rig
     */
    public function __construct(
        public readonly CompiledFit $fit,
        public readonly bool $conformant,
        public readonly int $score,
        public readonly array $missing,
        public readonly array $extra,
        public readonly array $cargoMissing,
        public readonly array $containerMissing,
        public readonly array $bayMissing,
        public readonly array $refits = [],
        public readonly array $stowed = [],
        public readonly array $loaded = [],
        public readonly array $rigTiers = [],
    ) {
    }

    public function missingCount(): int
    {
        return self::total($this->missing) + self::total($this->cargoMissing)
            + self::total($this->containerMissing) + self::total($this->bayMissing)
            + count($this->fit->unresolved);
    }

    public function extraCount(): int
    {
        return self::total($this->extra);
    }

    /** Distinct items to add: what an officer works through, unlike summed fuel units. */
    public function itemsToAdd(): int
    {
        return count($this->missing) + count($this->cargoMissing) + count($this->containerMissing)
            + count($this->bayMissing) + count($this->fit->unresolved);
    }

    public function itemsToRemove(): int
    {
        return count($this->extra);
    }

    /** Differences already accepted (refits, fitted items carried in cargo, loaded charges, rig tech levels): shown folded, nothing to do. */
    public function acceptedCount(): int
    {
        return count($this->refits) + count($this->stowed) + count($this->loaded) + count($this->rigTiers);
    }

    /** @param list<array{count: int}> $lines */
    private static function total(array $lines): int
    {
        return array_sum(array_column($lines, 'count'));
    }
}
