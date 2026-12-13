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

    public const PRIVATE_ACT_ROUTE = 'teaching.my-lectures.private.act';

    /** R4-16: the calendar file is no page: as "previous address" it would make a refused form download the file. */
    public const AGENDA_FILE_ROUTE = 'conferences.agenda.ics';

    protected function storeCurrentUrl(Request $request, $session)
    {
        if ($request->route()?->getName() === self::AGENDA_FILE_ROUTE) {
            return;
        }
        if (in_array($request->route()?->getName(), [self::PRIVATE_ROUTE, self::PRIVATE_ACT_ROUTE], true)) {
            // A stale session (password changed elsewhere) makes the framework's AuthenticateSession refuse the request, and the
            // handler then keeps the full address as the page to return to after sign-in. Drop it before the session is saved.
            if (str_contains((string) $session->get('url.intended'), '/teaching/my-lectures/')) {
                $session->forget('url.intended');
            }

            return;
        }

        parent::storeCurrentUrl($request, $session);
    }
}
