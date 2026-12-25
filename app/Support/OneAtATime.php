<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Runs the same action of the same person one after the other (R1-86). A double click sends a form twice at the same moment, and both
 * requests find nothing stored yet. The key holds no readable address. The lock ends with the action, at the latest after five minutes.
 */
final class OneAtATime
{
    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    public static function run(string $purpose, string $who, Closure $action): mixed
    {
        return Cache::lock(LimitKey::for('once-'.$purpose, $who), 300)->block(60, $action);
    }
}
