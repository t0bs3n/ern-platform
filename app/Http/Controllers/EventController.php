<?php

namespace App\Http\Controllers;

use App\Calendar\CalendarEntry;
use App\Calendar\EventCalendar;
use App\Calendar\IcsWriter;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** Events and deadlines (R1-08): the list and the calendar feed. Public content only. */
class EventController extends Controller
{
    public function index(Request $request, EventCalendar $calendar): View
    {
        $kind = in_array($request->query('kind'), Event::KINDS, true) ? $request->query('kind') : null;

        return view('events.index', ['entries' => $calendar->upcoming($kind), 'kind' => $kind]);
    }

    public function feed(EventCalendar $calendar, IcsWriter $writer): Response
    {
        $ics = $writer->write($calendar->upcoming(), 'ERN: Events and deadlines', IcsWriter::host());

        return response($ics, 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="ern-events.ics"',
            // As the news feed (R1-51).
            'Cache-Control' => 'public, max-age=900',
        ]);
    }

    /**
     * The calendar file of one upcoming entry (R6-13): an editor's event, a conference or one of its key dates. A lecture has its
     * own file (R3-13) and is not served here. Unknown, past and draft-conference entries answer 404.
     */
    public function entry(string $entry, EventCalendar $calendar, IcsWriter $writer): Response
    {
        if (preg_match('/^(?:event-[1-9][0-9]{0,18}|conference-[a-z0-9-]+)$/D', $entry) !== 1) {
            abort(404);
        }
        $found = $calendar->upcoming()->first(fn (CalendarEntry $candidate) => $candidate->uid === $entry);
        if ($found === null) {
            abort(404);
        }

        return response($writer->write(collect([$found]), null, IcsWriter::host()), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="ern-'.$found->uid.'.ics"',
        ]);
    }
}
