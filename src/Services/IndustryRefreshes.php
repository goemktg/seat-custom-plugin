<?php

declare(strict_types=1);

namespace Goemktg\Seat\SeatCustomPlugin\Services;

use Closure;
use Goemktg\Seat\SeatCustomPlugin\Support\IndustryRefresh;
use Illuminate\Support\Facades\DB;

/**
 * Records when SeAT last refreshed an owner's assets or industry jobs, and reads it back.
 * Registered as a pipe of the command bus, which a queued job reaches only after its own middleware let it run:
 * a job that was skipped or delayed there records nothing, and neither does one that threw.
 */
class IndustryRefreshes
{
    private const TABLE = 'custom_plugin_industry_refreshes';

    public function handle(mixed $command, Closure $next): mixed
    {
        $subject = is_object($command) ? IndustryRefresh::of($command::class) : null;
        if ($subject === null) {
            return $next($command);
        }

        // the data is as old as the start of the run, not its end
        $started = time();
        $result = $next($command);
        [$kind, $source] = $subject;

        // bookkeeping only: SeAT's job has done its work and must not fail over this
        try {
            DB::table(self::TABLE)->upsert([
                'owner_kind' => $kind,
                'owner_id' => $kind === 'character' ? $command->getCharacterId() : $command->getCorporationId(),
                'source' => $source,
                'refreshed_at' => $started,
            ], ['owner_kind', 'owner_id', 'source'], ['refreshed_at']);
        } catch (\Throwable $e) {
            logger()->error('[E-SCP-IND-002] could not record a refresh time: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * @return array{assets:?int, jobs:?int} Unix seconds, null if no run has been recorded
     */
    public function of(string $kind, int $owner): array
    {
        $times = DB::table(self::TABLE)->where('owner_kind', $kind)->where('owner_id', $owner)
            ->pluck('refreshed_at', 'source');

        return [
            'assets' => isset($times['assets']) ? (int) $times['assets'] : null,
            'jobs' => isset($times['jobs']) ? (int) $times['jobs'] : null,
        ];
    }
}
