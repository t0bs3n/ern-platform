<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/**
 * The framework's session start, with one change (R3-15): the address of a speaker's private link is never kept as the
 * session's "previous address". The framework writes the address of every page into the session, and a token must
 * not end up in the session table or in a backup of it. Every other page behaves as before.
 */
class StartSessionWithoutPrivateLinks extends StartSession
{
    public const PRIVATE_ROUTE = 'teaching.my-lectures.private';

    protected function storeCurrentUrl(Request $request, $session)
    {
        if ($request->route()?->getName() === self::PRIVATE_ROUTE) {
            return;
        }

        parent::storeCurrentUrl($request, $session);
    }
}
