<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

/**
 * Wording for what happens to personal fit lines when a corporation fit is deleted or moved.
 */
final class Notice
{
    /** Added to the delete confirmation of a corporation fit; empty when no one registered it. */
    public static function deleteWarning(int $lines, int $users): string
    {
        if ($lines <= 0) {
            return '';
        }

        return sprintf(
            ' %d personal %s of %d %s will be deleted with it, with %s target.',
            $lines, $lines === 1 ? 'line' : 'lines', $users, $users === 1 ? 'user' : 'users', $lines === 1 ? 'its' : 'their',
        );
    }

    public static function moveSummary(int $moved, int $dropped): string
    {
        if ($moved === 0 && $dropped === 0) {
            return '';
        }

        $text = sprintf(' Personal lines followed: %d moved', $moved);
        if ($dropped > 0) {
            $text .= sprintf(', %d dropped because the user already had a line for the other fit', $dropped);
        }

        return $text . '.';
    }
}
