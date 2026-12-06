<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\Fuel;

/**
 * The "added" button: what a later structure refresh says about a refill someone reported.
 */
final class FuelMark
{
    public const CONFIRM_GAIN_SECONDS = 3600;
    public const UNCONFIRMED_AFTER_SECONDS = 1800;
    public const PENDING_MAX_SECONDS = 48 * 3600;
    /** The button is refused when the structure data is older than this. */
    public const BASELINE_MAX_AGE_SECONDS = 7200;

    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const UNCONFIRMED = 'unconfirmed';
    public const EXPIRED = 'expired';

    /**
     * @param  int  $markedAt  unix time of the click
     * @param  ?int  $baseline  expiry when clicked
     * @param  ?int  $expires  expiry in the newest data, null when unknown
     * @param  ?int  $dataAt  when the newest data was made, null when unknown
     */
    public static function judge(int $markedAt, ?int $baseline, ?int $expires, ?int $dataAt, int $now): string
    {
        if ($expires !== null && $baseline !== null && $expires - $baseline >= self::CONFIRM_GAIN_SECONDS) {
            return self::CONFIRMED;
        }
        if ($dataAt !== null && $dataAt > $markedAt + self::UNCONFIRMED_AFTER_SECONDS) {
            return self::UNCONFIRMED;
        }
        if ($now - $markedAt > self::PENDING_MAX_SECONDS) {
            return self::EXPIRED;
        }

        return self::PENDING;
    }

    /** Whether a click is allowed now: only when the structure is due, and the data is fresh. */
    public static function refusal(?int $expires, ?int $dataAt, int $now): ?string
    {
        if ($expires === null) {
            return 'SeAT does not know when this structure runs out of fuel.';
        }
        if ($dataAt === null || $now - $dataAt > self::BASELINE_MAX_AGE_SECONDS) {
            return 'The structure data is old. Wait for the next SeAT refresh and try again.';
        }
        if (max(0, $expires - $now) > FuelRules::RESUPPLY_DAYS * 86400 + 1) {
            return 'This structure has plenty of fuel already.';
        }

        return null;
    }
}
