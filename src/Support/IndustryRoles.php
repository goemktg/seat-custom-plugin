<?php

namespace Goemktg\Seat\SeatCustomPlugin\Support;

/**
 * Which corporations an account holds an office in, from facts SeAT has synced.
 * One line per corporation: its CEO if one of the characters is, else a Director.
 */
final class IndustryRoles
{
    /**
     * @param  array<int,int>  $corporations  linked character id => the corporation it is in now
     * @param  array<int,int>  $ceos  corporation id => CEO character id, for corporations SeAT holds a sheet of
     * @param  list<int>  $directors  character ids holding the Director role
     * @return list<array{corporation_id:int,character_id:int,role:string}>
     */
    public static function of(array $corporations, array $ceos, array $directors): array
    {
        ksort($corporations);
        $directors = array_fill_keys($directors, true);
        $offices = [];
        foreach ($corporations as $character => $corporation) {
            if (! isset($ceos[$corporation])) {
                continue;
            }
            if ($ceos[$corporation] === $character) {
                $offices[$corporation] = ['corporation_id' => $corporation, 'character_id' => $character, 'role' => 'ceo'];
            } elseif (isset($directors[$character]) && ! isset($offices[$corporation])) {
                $offices[$corporation] = ['corporation_id' => $corporation, 'character_id' => $character, 'role' => 'director'];
            }
        }
        ksort($offices);

        return array_values($offices);
    }
}
