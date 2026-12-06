<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Conformance;

/**
 * Tells rigs of one family apart by tech level: "Large Core Defense Field Extender I"
 * (Tech 1) and "... II" (Tech 2) are the same rig at two tech levels. Only the
 * name's trailing "I" / "II" and the item group count, so a module that merely
 * has similar stats is never a family member.
 */
final class RigTiers
{
    /**
     * @param  iterable<array{typeId: int, name: string, groupId: int}>  $rows
     * @return array<int, array{family: string, tier: int}> type id => rig family key and tech level (1 or 2)
     */
    public static function fromRows(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (preg_match('/^(.*\S)\s+(II|I)$/u', trim($row['name']), $m) !== 1) {
                continue;
            }
            $out[(int) $row['typeId']] = [
                'family' => (int) $row['groupId'] . '|' . mb_strtolower($m[1]),
                'tier' => $m[2] === 'II' ? 2 : 1,
            ];
        }

        return $out;
    }
}
