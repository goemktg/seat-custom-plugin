<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Support;

/**
 * The SeAT jobs whose last successful run the industry API reports. SeAT keeps no such time itself:
 * an industry job row is written only when it changes, and finished queue jobs are not recorded.
 */
final class IndustryRefresh
{
    private const SOURCES = [
        'Seat\Eveapi\Jobs\Assets\Character\Assets' => ['character', 'assets'],
        'Seat\Eveapi\Jobs\Assets\Corporation\Assets' => ['corporation', 'assets'],
        'Seat\Eveapi\Jobs\Industry\Character\Jobs' => ['character', 'jobs'],
        'Seat\Eveapi\Jobs\Industry\Corporation\Jobs' => ['corporation', 'jobs'],
    ];

    /**
     * @return array{string,string}|null [owner kind, source], or null for a job that is not recorded
     */
    public static function of(string $class): ?array
    {
        return self::SOURCES[$class] ?? null;
    }
}
