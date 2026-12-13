<?php

namespace App\Http\Controllers;

use App\Conference\MemberAgenda;
use App\Models\Conference;
use App\Models\ConferenceSlot;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Adding a talk to the personal agenda and removing it (R4-14). Members only. The member is always the signed-in account:
 * no member id is read from the address or the form. Nothing is logged: the agenda says what a person plans to attend.
 */
class ConferenceAgendaController extends Controller
{
    public const MAX_NOTICES = 10;

    public function store(Request $request, string $slug, int $slot): RedirectResponse|JsonResponse
    {
        [$conference, $found] = $this->find($slug, $slot);
        $state = MemberAgenda::add($request->user(), $conference, $found);
        $message = $state === 'full'
            ? 'Your agenda for '.$conference->name.' is full at '.MemberAgenda::LIMIT.' talks. Remove one to add another.'
            : 'Added to your agenda.';

        return $this->answer($request, $conference, $found, $state, $message);
    }

    public function destroy(Request $request, string $slug, int $slot): RedirectResponse|JsonResponse
    {
        [$conference, $found] = $this->find($slug, $slot);
        MemberAgenda::remove($request->user(), $found);

        return $this->answer($request, $conference, $found, 'removed', 'Removed from your agenda.');
    }

    /**
     * The conference and the slot; an unknown or draft conference, an unpublished program, a closed agenda and a slot that is
     * not public in this conference all give the same 404.
     *
     * @return array{0: Conference, 1: ConferenceSlot}
     */
    private function find(string $slug, int $slot): array
    {
        $conference = Conference::where('slug', $slug)->firstOrFail();

        return [$conference, MemberAgenda::findPublicSlot($conference, $slot)];
    }

    private function answer(Request $request, Conference $conference, ConferenceSlot $slot, string $state, string $message): RedirectResponse|JsonResponse
    {
        /** @var User $member */
        $member = $request->user();
        $day = $slot->startsIn($conference->timezone)->toDateString();

        if ($request->wantsJson()) {
            $pairs = MemberAgenda::clashes(MemberAgenda::slots($member, $conference), $conference, $day);

            return response()->json([
                'state' => $state,
                'pressed' => in_array($state, ['added', 'already'], true),
                'count' => MemberAgenda::count($member, $conference),
                'message' => $message,
                'clashes' => array_map(fn (array $pair) => array_map(fn (ConferenceSlot $s) => self::describe($s, $conference), $pair), array_slice($pairs, 0, self::MAX_NOTICES)),
                'more' => max(0, count($pairs) - self::MAX_NOTICES),
            ])->header('Cache-Control', 'private, no-store');
        }

        $query = '?day='.$day.($request->input('mine') === '1' ? '&mine=1' : '');

        return redirect(route('conferences.show', [$conference, 'program']).$query.'#slot-'.$slot->id)
            ->with('agenda_status', $message)
            ->with('agenda_slot', $slot->id);
    }

    /** @return array{title: string, time: string, utc: string, room: string} Text only. */
    private static function describe(ConferenceSlot $slot, Conference $conference): array
    {
        return [
            'title' => $slot->label(),
            'time' => $slot->startsIn($conference->timezone)->format('H:i'),
            'utc' => $slot->starts_at->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
            'room' => (string) $slot->room?->name,
        ];
    }
}
