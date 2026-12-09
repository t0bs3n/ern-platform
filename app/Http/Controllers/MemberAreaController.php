<?php

namespace App\Http\Controllers;

use App\Calendar\EventCalendar;
use App\Models\Assembly;
use App\Models\News;
use App\Models\Notice;
use App\Models\SeriesLecture;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The member overview (R1-14): the member's own status, ERN notices, the next events and the roles.
 * Saved items, new articles and the press come with later releases.
 */
class MemberAreaController extends Controller
{
    public function index(Request $request, EventCalendar $calendar): View
    {
        $me = $request->user();

        return view('members.index', [
            'me' => $me,
            // The newest proposal of this member (R3-15), only through the member's own account.
            'newestProposal' => $me->lectureProposals()->with('series')->orderByDesc('created_at')->orderByDesc('id')->first(),
            'notices' => Notice::published()->limit(6)->get(),
            // The earliest General Assembly that is invited or open (R8-09). A date in the past does not hide it.
            'nextAssembly' => Assembly::query()->whereIn('status', [Assembly::INVITED, Assembly::OPEN])->orderBy('starts_at')->orderBy('id')->first(),
            'nextLecture' => SeriesLecture::nextUpcoming(now()),
            'events' => $calendar->upcoming()->take(3)->values(),
            'news' => News::published()->orderByDesc('published_at')->orderByDesc('id')->limit(3)->get(),
        ]);
    }
}
