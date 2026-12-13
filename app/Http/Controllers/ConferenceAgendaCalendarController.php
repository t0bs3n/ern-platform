<?php

namespace App\Http\Controllers;

use App\Conference\AgendaCalendar;
use App\Conference\MemberAgenda;
use App\Conference\ProgramPage;
use App\Models\Conference;
use App\Models\ConferenceSlot;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;

/**
 * "Add my agenda to my calendar" (R4-16): a calendar file built on request and never kept. A member gets the talks of their
 * own account (always the signed-in account, no id from the address or the form). A visitor posts the ids their browser holds;
 * the visitor's ids are not validated with the framework's redirect (that would flash them into the session), not stored, not
 * logged. An unknown or draft conference, an unpublished program and a closed agenda answer 404 alike, before the body is read.
 */
class ConferenceAgendaCalendarController extends Controller
{
    public const NOTHING = 'There is nothing in your agenda to add to your calendar.';

    public function member(Request $request, string $slug): Response|RedirectResponse
    {
        $conference = $this->conference($slug);
        /** @var User $member */
        $member = $request->user();
        $slots = MemberAgenda::slots($member, $conference);

        return $slots->isEmpty()
            ? $this->nothing($conference, $this->returnQuery($conference, $request->query('day'), '1'))
            : $this->file($conference, $slots);
    }

    public function guest(Request $request, string $slug): Response|RedirectResponse
    {
        $conference = $this->conference($slug);

        // Not $request->validate(): a refusal would send the visitor's ids back into the session as old input.
        $checked = Validator::make(['ids' => $request->post('ids')], [
            'ids' => ['required', 'array', 'list', 'max:'.MemberAgenda::LIMIT],
            'ids.*' => ['required', 'integer', 'min:1'],
        ]);
        $back = $this->returnQuery($conference, $request->post('day'), $request->post('mine'));
        if ($checked->fails()) {
            return $this->nothing($conference, $back);
        }

        $ids = array_values(array_unique(array_map('intval', $request->post('ids'))));
        $slots = AgendaCalendar::publicSlotsAmong($conference, $ids);

        return $slots->isEmpty() ? $this->nothing($conference, $back) : $this->file($conference, $slots);
    }

    private function conference(string $slug): Conference
    {
        $conference = Conference::where('slug', $slug)->firstOrFail();
        abort_unless(MemberAgenda::isOpen($conference), 404);

        return $conference;
    }

    /**
     * The day and "My agenda" of the program page the press came from, sent by the page itself (never read from the Referer
     * header). Only a day of this program and the value 1 are taken; anything else is dropped.
     */
    private function returnQuery(Conference $conference, mixed $day, mixed $mine): string
    {
        $parts = [];
        if (is_string($day) && array_key_exists($day, ProgramPage::days($conference, ProgramPage::sessions($conference)))) {
            $parts[] = 'day='.$day;
        }
        if ($mine === '1') {
            $parts[] = 'mine=1';
        }

        return $parts === [] ? '' : '?'.implode('&', $parts);
    }

    private function nothing(Conference $conference, string $query): RedirectResponse
    {
        return redirect(route('conferences.show', [$conference, 'program']).$query)->with('agenda_calendar_status', self::NOTHING);
    }

    /** @param  Collection<int, ConferenceSlot>  $slots */
    private function file(Conference $conference, Collection $slots): Response
    {
        return response(AgendaCalendar::file($conference, $slots), 200, [
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$conference->slug.'-agenda.ics"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
