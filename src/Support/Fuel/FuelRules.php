<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\Fuel;

/**
 * Fuel arithmetic for corporation structures: how much to add, and what to keep in stock.
 * Pure functions on plain arrays and unix times, so the rules are tested without SeAT.
 */
final class FuelRules
{
    public const FUEL_BLOCK_TYPE_IDS = [4051, 4246, 4247, 4312];
    public const MAGMATIC_GAS_TYPE_ID = 81143;
    public const METENOX_TYPE_ID = 81826;
    public const BLOCKS_PER_DRILL = 7500;
    public const GAS_PER_DRILL = 310000;
    /** Default days of fuel to fill to; the corporation can choose its own (same value as the column default in the migration). */
    public const TARGET_DAYS = 61;
    public const MIN_DAYS = 1;
    public const MAX_DAYS = 365;
    public const RESUPPLY_DAYS = 7;
    /** Stock to keep is this many times what one refill needs. */
    public const STOCK_FACTOR = 2;

    /** A fuel bay count older than this no longer matches the structure's expiry. */
    public const MAX_DATA_AGE_SECONDS = 7200;

    /**
     * A Metenox drill: refills in proportion to the time missing up to the target.
     *
     * @return array{remainingDays: float, needsResupply: bool, blocksToAdd: int, gasToAdd: int}
     */
    public static function drill(?int $expires, int $now, int $targetDays = self::TARGET_DAYS): array
    {
        $remaining = max(0.0, (float) (($expires ?? $now) - $now));
        $target = $targetDays * 86400.0;
        $missing = max(0.0, $target - $remaining);
        if ($missing < 1.0) {
            $missing = 0.0;
        }
        // the unit amounts cover the default days; other targets scale with the missing time
        $ratio = $missing / (self::TARGET_DAYS * 86400.0);

        return [
            'remainingDays' => $remaining / 86400.0,
            'needsResupply' => $remaining <= self::RESUPPLY_DAYS * 86400.0 + 1.0,
            'blocksToAdd' => (int) ceil(self::BLOCKS_PER_DRILL * $ratio),
            'gasToAdd' => (int) ceil(self::GAS_PER_DRILL * $ratio),
        ];
    }

    /**
     * Any other structure: the burn rate is the fuel bay over the hours left when the bay was counted.
     *
     * @param  ?int  $bayBlocks  fuel blocks in the fuel bay, null when the bay is not known
     * @param  ?int  $countedAt  when the bay was counted (unix), null = now
     * @return array{remainingDays: float, needsResupply: bool, burnUnknown: bool, bayKnown: bool, burnPerHour: ?float, current: int, target: int, blocksToAdd: int}
     */
    public static function structure(?int $expires, ?int $bayBlocks, int $now, ?int $countedAt = null, int $targetDays = self::TARGET_DAYS): array
    {
        $countedAt = $countedAt === null ? $now : min($countedAt, $now);
        $remaining = max(0.0, (float) (($expires ?? $now) - $now));
        $atCount = max(0.0, (float) (($expires ?? $countedAt) - $countedAt));
        $hours = $atCount > 0 ? (int) ceil($atCount / 3600.0 - 1e-6) : 0;
        $current = (int) ($bayBlocks ?? 0);
        $burn = $bayBlocks !== null && $current > 0 && $hours > 0 ? round($current / $hours, 4) : null;
        $target = $burn !== null ? (int) ceil(round($burn * 24 * $targetDays, 6)) : 0;

        return [
            'remainingDays' => $remaining / 86400.0,
            'needsResupply' => $remaining <= self::RESUPPLY_DAYS * 86400.0 + 1.0,
            'burnUnknown' => $burn === null,
            'bayKnown' => $bayBlocks !== null,
            'burnPerHour' => $burn,
            'current' => $current,
            'target' => $target,
            'blocksToAdd' => $burn !== null ? max(0, $target - $current) : 0,
        ];
    }

    /**
     * What a system (or the reserve) should hold, and how it stands.
     *
     * @return array{current: int, target: int, status: string, needsResupply: bool}
     */
    public static function stockItem(int $current, int $target): array
    {
        return [
            'current' => $current,
            'target' => $target,
            'status' => self::status($current, $target),
            'needsResupply' => $target > 0 && $current <= $target * 0.5,
        ];
    }

    public static function status(int $current, int $target): string
    {
        if ($target <= 0 || $current >= $target) {
            return 'green';
        }

        return $current > $target * 0.5 ? 'yellow' : 'red';
    }

    /** Target stock for fuel blocks: what one refill of the drills and the other structures needs, times the factor. */
    public static function blockStockTarget(int $drills, int $otherStructureBlocks, int $drillDays = self::TARGET_DAYS): int
    {
        return ($drills * self::drillAmount(self::BLOCKS_PER_DRILL, $drillDays) + $otherStructureBlocks) * self::STOCK_FACTOR;
    }

    public static function gasStockTarget(int $drills, int $drillDays = self::TARGET_DAYS): int
    {
        return $drills * self::drillAmount(self::GAS_PER_DRILL, $drillDays) * self::STOCK_FACTOR;
    }

    /** One drill's fill for the chosen days; the unit amounts are for the default days. */
    private static function drillAmount(int $unit, int $days): int
    {
        return (int) ceil(round($unit * $days / self::TARGET_DAYS, 6));
    }

    public static function validDays(int $days): bool
    {
        return $days >= self::MIN_DAYS && $days <= self::MAX_DAYS;
    }
}
