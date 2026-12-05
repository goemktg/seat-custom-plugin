<?php

namespace Goemktg\Seat\SeatCustomPlugin\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * One fit line of a user's My Stock: the user's own fit, or a pointer to a corporation fit.
 * Only the user's own target belongs to a pointer line; see FitSet for how lines are read.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $corp_fit_id
 * @property string|null $doctrine
 * @property string|null $fit_name
 * @property int|null $ship_type_id
 * @property string|null $eft
 * @property array|null $bays
 * @property array|null $container
 * @property int $target
 * @property int $sort_order
 */
class PersonalFit extends Model
{
    public const TABLE = 'custom_plugin_personal_fits';

    protected $table = self::TABLE;

    protected $fillable = [
        'user_id', 'corp_fit_id', 'doctrine', 'fit_name', 'ship_type_id', 'eft', 'bays', 'container', 'target', 'sort_order',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'corp_fit_id' => 'integer',
        'ship_type_id' => 'integer',
        'target' => 'integer',
        'sort_order' => 'integer',
        'bays' => 'array',
        'container' => 'array',
    ];

    /**
     * How many personal lines point at a corporation fit, and of how many users. Asked before the fit is deleted.
     *
     * @return array{lines: int, users: int}
     */
    public static function pointingAt(int $corpFitId): array
    {
        $row = DB::table(self::TABLE)->where('corp_fit_id', $corpFitId)
            ->selectRaw('COUNT(*) AS line_count, COUNT(DISTINCT user_id) AS user_count')->first();

        return ['lines' => (int) ($row->line_count ?? 0), 'users' => (int) ($row->user_count ?? 0)];
    }

    /**
     * A corporation fit moved to another one (the first is gone from the doctrine site): the lines
     * pointing at it follow, with their targets. A user who already has a line for the other fit
     * keeps that one, and the moved line is dropped.
     *
     * @return array{moved: int, dropped: int}
     */
    public static function followMove(int $from, int $to): array
    {
        if ($from === $to) {
            return ['moved' => 0, 'dropped' => 0];
        }
        return DB::transaction(static function () use ($from, $to): array {
            // one statement: a user who has both lines keeps the one for the target fit
            $dropped = DB::table(self::TABLE . ' as p')
                ->join(self::TABLE . ' as q', static fn ($join) => $join->on('q.user_id', '=', 'p.user_id')->where('q.corp_fit_id', '=', $to))
                ->where('p.corp_fit_id', $from)
                ->delete();
            $moved = DB::table(self::TABLE)->where('corp_fit_id', $from)->update(['corp_fit_id' => $to, 'updated_at' => now()]);

            return ['moved' => $moved, 'dropped' => $dropped];
        });
    }
}
