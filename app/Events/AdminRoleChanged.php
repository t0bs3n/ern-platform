<?php

namespace App\Events;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/** The admin role was given or removed (R1-38). Ids only. It is sent after the database change is final. */
class AdminRoleChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly int $memberId,
        public readonly ?int $actorId,
        public readonly bool $given,
        public readonly CarbonImmutable $at,
    ) {}
}
