<?php

namespace App\Http\Controllers;

use App\Assembly\Attendance;
use App\Assembly\PageState;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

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

        return view('members.assemblies.show', [
            'assembly' => $assembly,
            'me' => $request->user(),
            'state' => PageState::of($assembly),
            'mine' => AssemblyAttendance::query()->where('assembly_id', $assembly->id)->where('user_id', $request->user()->id)->first(),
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
