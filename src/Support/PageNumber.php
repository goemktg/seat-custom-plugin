<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support;

/**
 * The ?page= of the industry API: absent is page 1, else a positive decimal number of at most 6 digits.
 */
final class PageNumber
{
    public static function parse(mixed $value): ?int
    {
        if ($value === null) {
            return 1;
        }

        return is_string($value) && preg_match('/\A[1-9][0-9]{0,5}\z/', $value) === 1 ? (int) $value : null;
    }
}
