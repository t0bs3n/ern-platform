<?php

namespace App\Http\Controllers;

use App\Assembly\AssemblyRecord;
use App\Assembly\Attendance;
use App\Assembly\OpenVotes;
use App\Assembly\PageState;
use App\Assembly\SignedMinutes;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyVote;
use App\Teaching\UnitSlides;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The General Assemblies in the member area (R8-09). The gate `use-member-area` runs first (route middleware), then the
 * lookup: a draft, a canceled and an unknown assembly all answer 404 the same way. The lookup is done here with the one
 * scope that decides what members see, not through route binding.
 */
class MemberAssemblyController extends Controller
{
    public function index(): View
    {
        $assemblies = Assembly::visibleToMembers()->orderBy('starts_at')->orderBy('id')->get();

        return view('members.assemblies.index', [
            'upcoming' => $assemblies->filter(fn (Assembly $a) => $a->status !== Assembly::ENDED)->values(),
            'past' => $assemblies->filter(fn (Assembly $a) => $a->status === Assembly::ENDED)->reverse()->values(),
        ]);
    }

    public function show(Request $request, string $assembly): View
    {
        $assembly = Assembly::visibleToMembers()->findOrFail($assembly);

        return view('members.assemblies.show', self::page($request, $assembly));
    }

    /**
     * The data of the page, also used by the ballot controller when it answers a refused ballot directly. `$typed` maps a vote id to
     * the candidate ids to tick again (plain page data, never from the session).
     *
     * @param  array<int, list<int>>  $typed
     * @return array<string, mixed>
     */
    public static function page(Request $request, Assembly $assembly, array $typed = []): array
    {
        $me = $request->user();

        return [
            'assembly' => $assembly,
            'me' => $me,
            'state' => PageState::of($assembly),
            'mine' => AssemblyAttendance::query()->where('assembly_id', $assembly->id)->where('user_id', $me->id)->first(),
            'open' => OpenVotes::forMember($assembly, $me),
            // The results of closed and confirmed votes, in the chair's order (R8-14). Never an open vote: no count exists for it.
            'results' => AssemblyVote::query()->where('assembly_id', $assembly->id)->whereIn('status', [AssemblyVote::CLOSED, AssemblyVote::CONFIRMED])
                ->orderBy('position')->orderBy('id')->with('candidates')->get(),
            // An ended assembly shows its record instead (R8-15): the confirmed results, the attendance and the signed minutes.
            'record' => $assembly->status === Assembly::ENDED ? AssemblyRecord::of($assembly) : null,
            'hasMinutes' => $assembly->status === Assembly::ENDED && SignedMinutes::exists($assembly->minutes_path, $assembly->id),
            'typed' => $typed,
        ];
    }

    /**
     * The signed minutes (R8-15): one download for every member and admin. Only an ended assembly with a file of its own answers; everything else
     * (not ended, no file, a path that is not this assembly's, a missing file) answers 404 the same way. Always an attachment, never shown in the page.
     */
    public function minutes(string $assembly): StreamedResponse
    {
        $assembly = Assembly::visibleToMembers()->findOrFail($assembly);
        $path = $assembly->minutes_path;
        abort_unless($assembly->status === Assembly::ENDED && SignedMinutes::exists($path, $assembly->id), 404);

        return Storage::disk('local')->download($path, 'general-assembly-'.$assembly->localStart()->format('Y-m-d').'-minutes.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => UnitSlides::DOWNLOAD_CSP,
        ]);
    }

    public function state(string $assembly): JsonResponse
    {
        $assembly = Assembly::visibleToMembers()->findOrFail($assembly);

        return response()->json(['state' => PageState::of($assembly)]);
    }

    /** "I am present". The member is always the signed-in one: the form carries no member id. */
    public function present(Request $request, string $assembly, Attendance $attendance): RedirectResponse
    {
        $assembly = Assembly::visibleToMembers()->findOrFail($assembly);
        $error = $attendance->checkIn($assembly, $request->user(), null);
        $to = redirect()->route('members.assemblies.show', $assembly->id);

        // No success flash: the page itself says "You are on the attendance list."
        return $error === null ? $to : $to->withErrors(['attendance' => $error]);
    }

    /** "I am leaving the assembly". */
    public function leave(Request $request, string $assembly, Attendance $attendance): RedirectResponse
    {
        $assembly = Assembly::visibleToMembers()->findOrFail($assembly);
        $error = $attendance->leave($assembly, $request->user(), null);
        $to = redirect()->route('members.assemblies.show', $assembly->id);

        return $error === null ? $to : $to->withErrors(['attendance' => $error]);
    }
}
