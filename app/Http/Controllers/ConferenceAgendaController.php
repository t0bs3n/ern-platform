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
     * A member moves the agenda kept in the browser into the account (R4-15). Only after the member pressed the button.
     * Nothing is logged: the ids say what a person plans to attend. The member is always the signed-in account.
     * An unknown, draft or closed conference answers 404 before anything is read from the body.
     */
    public function move(Request $request, string $slug): RedirectResponse
    {
        $conference = Conference::where('slug', $slug)->firstOrFail();
        abort_unless(MemberAgenda::isOpen($conference), 404);

        $nothing = 'There was nothing to move.';
        $request->validate([
            'ids' => ['required', 'array', 'list', 'max:'.MemberAgenda::LIMIT],
            'ids.*' => ['required', 'integer', 'min:1'],
        ], [
            'ids.required' => $nothing,
            'ids.array' => $nothing,
            'ids.list' => $nothing,
            'ids.max' => 'The agenda in this browser holds more than '.MemberAgenda::LIMIT.' talks. Nothing was moved.',
            'ids.*.required' => $nothing,
            'ids.*.integer' => $nothing,
            'ids.*.min' => $nothing,
        ]);

        /** @var User $member */
        $member = $request->user();
        $sent = array_values(array_unique(array_map('intval', $request->input('ids'))));
        // Unknown, hidden, other-conference and break ids are alike: only a count is reported.
        $public = MemberAgenda::publicIdsAmong($conference, $sent);
        $result = MemberAgenda::addMany($member, $conference, $public);

        $moved = $result['added'] + $result['already'];
        $leftOut = count($sent) - count($public);
        $message = $moved === 0
            ? 'Nothing was moved.'
            : ($moved === 1 ? 'Your talk is now in your agenda.' : 'Your '.$moved.' talks are now in your agenda.');
        if ($leftOut > 0) {
            $message .= ' '.($leftOut === 1 ? '1 was' : $leftOut.' were').' no longer in the program and '.($leftOut === 1 ? 'was' : 'were').' left out and removed from this browser.';
        }
        if ($result['full'] > 0) {
            $message .= ' Your agenda for '.$conference->name.' is full at '.MemberAgenda::LIMIT.' talks. '.$result['full'].' stay in this browser.';
        }

        // Where the member's agenda starts: the day of its first talk.
        $first = MemberAgenda::slots($member, $conference)->first();
        $query = ($first !== null ? '?day='.$first->startsIn($conference->timezone)->toDateString().'&' : '?').'mine=1';

        // The browser forgets what the server took care of: every id sent except the ones a full agenda refused.
        return redirect(route('conferences.show', [$conference, 'program']).$query)
            ->with('agenda_move_status', $message)
            ->with('agenda_forget', ['conference' => $conference->slug, 'ids' => array_values(array_diff($sent, $result['refused']))]);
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
