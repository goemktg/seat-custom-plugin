<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

/**
 * Limits and the one rule that decides which of a user's assets are counted.
 */
final class Rules
{
    public const MAX_FITS = 100;

    public const MAX_SYSTEMS = 50;

    public const MAX_TARGET = 10000;

    public const DIVISIONS = [1, 2, 3, 4, 5, 6, 7];

    /**
     * Whether an asset in a system is counted: the system is one the user chose,
     * or (when the user asked for it) the system its owner is in right now.
     * An asset whose system is not known is never counted.
     *
     * @param  array<int, true>  $chosen  system ids the user chose
     */
    public static function counts(?int $systemId, array $chosen, bool $includeCurrent, ?int $ownerSystemId): bool
    {
        if ($systemId === null || $systemId <= 0) {
            return false;
        }

        return isset($chosen[$systemId]) || ($includeCurrent && $ownerSystemId !== null && $ownerSystemId === $systemId);
    }

    /**
     * The three corporation hangar settings are all set or all empty.
     */
    public static function hangarComplete(?int $corporationId, ?int $locationId, ?int $division): bool
    {
        $set = [$corporationId !== null, $locationId !== null, $division !== null];

        return count(array_unique($set)) === 1
            && ($division === null || in_array($division, self::DIVISIONS, true));
    }

    /**
     * Characters on an account split into those still linked and the number removed from it.
     * A removed (soft-deleted) link is not counted: its assets are no longer the account's.
     *
     * @param  iterable<array{character_id: int|string, deleted_at: mixed}>  $links
     * @return array{active: list<int>, excluded: int}
     */
    public static function partitionCharacters(iterable $links): array
    {
        $active = [];
        $excluded = [];
        foreach ($links as $link) {
            $id = (int) $link['character_id'];
            if ($link['deleted_at'] === null) {
                $active[$id] = $id;
            } else {
                $excluded[$id] = true;
            }
        }
        // a character re-linked after being removed has an active link too
        $excluded = array_diff_key($excluded, $active);
        ksort($active);

        return ['active' => array_values($active), 'excluded' => count($excluded)];
    }
}
