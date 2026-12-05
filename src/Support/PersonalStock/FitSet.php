<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support\PersonalStock;

use Goemktg\Seat\SeatCustomPlugin\Conformance\HangarReport;

/**
 * A user's fit lines: their own fits and lines that point at a corporation fit.
 *
 * Each line gets one status:
 *  - active: counted;
 *  - hidden: points at a corporation the user may no longer see; nothing of the fit is shown or counted,
 *    the line stays so access coming back restores it;
 *  - conflict: another earlier line has the same hull and name; only the earlier one counts;
 *  - unavailable: the corporation fit is gone.
 */
final class FitSet
{
    public const ACTIVE = 'active';

    public const HIDDEN = 'hidden';

    public const CONFLICT = 'conflict';

    public const UNAVAILABLE = 'unavailable';

    /**
     * @param  list<array{id: int, corp_fit_id: ?int, doctrine: ?string, fit_name: ?string, ship_type_id: ?int, eft: ?string, bays: ?array, container: ?array, target: int, sort_order: int}>  $rows  the user's lines
     * @param  array<int, array{corporation_id: int, doctrine: string, fit_name: string, ship_type_id: int, eft: string, bays: ?array, container: ?array, sync_state: ?string}>  $corpFits  by fit id
     * @param  array<int, true>  $allowedCorporations  corporations the user may view fits of, right now
     * @return list<array{id: int, corpFitId: ?int, corporationId: ?int, doctrine: string, name: string, shipTypeId: int, eft: string, bays: array, container: array, target: int, status: string, conflictWith: ?int, gone: bool}>
     */
    public static function build(array $rows, array $corpFits, array $allowedCorporations): array
    {
        usort($rows, static fn (array $a, array $b): int => ($a['sort_order'] <=> $b['sort_order']) ?: $a['id'] <=> $b['id']);

        $entries = [];
        foreach ($rows as $row) {
            $linked = $row['corp_fit_id'] !== null;
            $source = $linked ? ($corpFits[(int) $row['corp_fit_id']] ?? null) : $row;
            $entry = [
                'id' => (int) $row['id'],
                'corpFitId' => $linked ? (int) $row['corp_fit_id'] : null,
                'corporationId' => $linked && $source !== null ? (int) $source['corporation_id'] : null,
                'doctrine' => '', 'name' => '', 'shipTypeId' => 0, 'eft' => '', 'bays' => [], 'container' => [],
                'target' => (int) $row['target'], 'status' => self::ACTIVE, 'conflictWith' => null, 'gone' => false,
            ];
            if ($source === null) {
                $entry['status'] = self::UNAVAILABLE;
            } elseif ($linked && ! isset($allowedCorporations[(int) $source['corporation_id']])) {
                // access was withdrawn: say nothing about the fit
                $entry['status'] = self::HIDDEN;
            } else {
                $entry['doctrine'] = (string) $source['doctrine'];
                $entry['name'] = (string) $source['fit_name'];
                $entry['shipTypeId'] = (int) $source['ship_type_id'];
                $entry['eft'] = (string) $source['eft'];
                $entry['bays'] = $source['bays'] ?? [];
                $entry['container'] = $source['container'] ?? [];
                $entry['gone'] = $linked && ($source['sync_state'] ?? null) === 'missing';
            }
            $entries[] = $entry;
        }

        // the earlier line (lower id) keeps the name, whatever the display order
        $owner = [];
        $byId = $entries;
        usort($byId, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);
        $conflicts = [];
        foreach ($byId as $entry) {
            if ($entry['status'] !== self::ACTIVE) {
                continue;
            }
            $key = self::key($entry['shipTypeId'], $entry['name']);
            if (isset($owner[$key])) {
                $conflicts[$entry['id']] = $owner[$key];
            } else {
                $owner[$key] = $entry['id'];
            }
        }
        foreach ($entries as &$entry) {
            if (isset($conflicts[$entry['id']])) {
                $entry['status'] = self::CONFLICT;
                $entry['conflictWith'] = $conflicts[$entry['id']];
            }
        }
        unset($entry);

        return $entries;
    }

    /**
     * Hull and name as the database compares them: upper and lower case and accents ignored.
     */
    public static function key(int $shipTypeId, string $name): string
    {
        return $shipTypeId . '|' . self::fold(HangarReport::nameKey($name));
    }

    /**
     * The id of a line that already has this hull and name, or null. $ignoreId is the line being edited.
     *
     * @param  list<array{id: int, shipTypeId: int, name: string, status: string}>  $entries  as from build()
     */
    public static function clash(array $entries, int $shipTypeId, string $name, ?int $ignoreId = null): ?int
    {
        $key = self::key($shipTypeId, $name);
        foreach ($entries as $entry) {
            if ($entry['id'] !== $ignoreId && $entry['status'] === self::ACTIVE && self::key($entry['shipTypeId'], $entry['name']) === $key) {
                return $entry['id'];
            }
        }

        return null;
    }

    private static function fold(string $text): string
    {
        $text = mb_strtolower($text);
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $text = (string) preg_replace('/\p{Mn}+/u', '', $decomposed);
            }
        }

        return $text;
    }
}
