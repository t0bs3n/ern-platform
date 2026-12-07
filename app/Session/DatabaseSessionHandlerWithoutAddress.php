<?php

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * The framework's database session handler, except that it leaves `ip_address` and `user_agent`
 * empty (R1-37). The columns stay in the table; nothing is written into them.
 */
class DatabaseSessionHandlerWithoutAddress extends DatabaseSessionHandler
{
    /** @param  array<string, mixed>  $payload */
    protected function addRequestInformation(&$payload)
    {
        return $this;
    }
}
