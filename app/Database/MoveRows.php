<?php

namespace App\Database;

use Illuminate\Support\Facades\DB;

/**
 * Moves the rows of a two-column key from one publication to another without a clash (R2-20).
 * An owner who has both keeps the row of the kept publication and loses the other one; everyone
 * else's row now points to the kept publication. No INSERT IGNORE: on MySQL that also hides
 * foreign key errors. The owners are read into PHP first, because MySQL cannot select from the
 * table it changes in the same statement (error 1093). Call it inside a transaction.
 */
final class MoveRows
{
    /** @return int how many rows were deleted because the owner had both */
    public static function move(string $table, string $ownerColumn, int $from, int $to): int
    {
        $both = DB::table($table)->where('publication_id', $to)->pluck($ownerColumn)->all();
        $deleted = 0;
        foreach (array_chunk($both, 500) as $chunk) {
            $deleted += DB::table($table)->where('publication_id', $from)->whereIn($ownerColumn, $chunk)->delete();
        }
        DB::table($table)->where('publication_id', $from)->update(['publication_id' => $to]);

        return $deleted;
    }
}
