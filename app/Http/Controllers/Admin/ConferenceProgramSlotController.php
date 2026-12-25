<?php

namespace App\Http\Controllers\Admin;

use App\Conference\ProgramTimes;
use App\Conference\ProgramWarnings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceSlotRequest;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ContentLog;
use App\Support\SeenStamp;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The talks and items of one session (R4-12). Routes carry `can:manage-conference` and scoped bindings: a session of
 * another conference, and a slot of another session, answer 404. Warnings warn and never refuse. Slots are
 * written here and by the abstract import (R4-17). Log lines carry the slot id only.
 */
class ConferenceProgramSlotController extends Controller
{
    public const SEARCH_MAX = 200;

    public const RESULTS = 30;

    /** The columns the edit form shows and saves (R4-40). */
    public const FORM_COLUMNS = ['title', 'speaker_line', 'conference_room_id', 'starts_at', 'ends_at'];

    public function index(Request $request, Conference $conference, ConferenceSession $session): View
    {
        $search = $request->query('q');
        $search = is_string($search) && trim($search) !== '' && mb_strlen($search) <= self::SEARCH_MAX ? trim($search) : null;

        // A conference has a few hundred abstracts at most: the search runs here, so "%" and "_" are plain text.
        $free = $conference->abstracts()->inBookOrder()->whereDoesntHave('slot')->get()
            ->filter(fn (ConferenceAbstract $a) => $search === null
                || mb_stripos($a->title, $search) !== false
                || mb_stripos($a->byline, $search) !== false
                || collect($a->authors)->contains(fn ($name) => is_string($name) && mb_stripos($name, $search) !== false))
            ->values();

        return view('admin.conference.program.talks', [
            'conference' => $conference,
            'session' => $session,
            'slots' => $session->slots()->with(['conferenceAbstract', 'room'])->get(),
            'rooms' => $conference->rooms()->get(),
            'warnings' => ProgramWarnings::forConference($conference),
            'search' => $search,
            'found' => $free->take(self::RESULTS),
            'foundTotal' => $free->count(),
        ]);
    }

    public function storeTalk(ConferenceSlotRequest $request, Conference $conference, ConferenceSession $session): RedirectResponse
    {
        return $this->create($request, $conference, $session, ['conference_abstract_id' => (int) $request->input('abstract_id')], 'talk');
    }

    public function storeItem(ConferenceSlotRequest $request, Conference $conference, ConferenceSession $session): RedirectResponse
    {
        $data = $request->validated();

        return $this->create($request, $conference, $session, [
            'title' => trim($data['title']),
            'speaker_line' => filled($data['speaker_line'] ?? null) ? trim($data['speaker_line']) : null,
        ], 'item');
    }

    public function edit(Conference $conference, ConferenceSession $session, ConferenceSlot $slot): View
    {
        return view('admin.conference.program.slot', [
            'conference' => $conference,
            'session' => $session,
            'slot' => $slot->load(['conferenceAbstract', 'room']),
            'rooms' => $conference->rooms()->get(),
        ]);
    }

    public function update(ConferenceSlotRequest $request, Conference $conference, ConferenceSession $session, ConferenceSlot $slot): RedirectResponse
    {
        $data = $request->validated();
        try {
            $row = $this->saved($request, $conference, $session, $slot, $data);
        } catch (QueryException $e) {
            throw self::roomGone($e, $request);
        }

        return $this->back($conference, $session, 'Saved: '.$row->load('conferenceAbstract')->label().'.', $row->id);
    }

    /** @param  array<string, mixed>  $data */
    private function saved(ConferenceSlotRequest $request, Conference $conference, ConferenceSession $session, ConferenceSlot $slot, array $data): ConferenceSlot
    {
        return DB::transaction(function () use ($request, $conference, $session, $slot, $data) {
            $this->sameDay($conference, $session);
            $row = ConferenceSlot::query()->whereKey($slot->id)->lockForUpdate()->firstOrFail();
            SeenStamp::check($request, $row, self::FORM_COLUMNS);
            if (! $row->isTalk()) {
                $row->fill([
                    'title' => trim($data['title']),
                    'speaker_line' => filled($data['speaker_line'] ?? null) ? trim($data['speaker_line']) : null,
                ]);
            }
            $row->forceFill([
                'conference_room_id' => $request->roomId(),
                'starts_at' => $request->startsAt(),
                'ends_at' => $request->endsAt(),
            ])->save();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::SLOT_EDITED, $request->user()->id, $row->id);

            return $row;
        });
    }

    /** Somebody deleted the room while this was being saved (R1-86): say so. Any other database error stays what it is. */
    private static function roomGone(QueryException $e, ConferenceSlotRequest $request, string $bag = 'default'): \Throwable
    {
        return $request->roomId() !== null && ! ConferenceRoom::query()->whereKey($request->roomId())->exists()
            ? ValidationException::withMessages(['room_id' => 'This room was deleted a moment ago. Choose another one.'])->errorBag($bag)
            : $e;
    }

    public function destroy(Request $request, Conference $conference, ConferenceSession $session, ConferenceSlot $slot): RedirectResponse
    {
        $label = $slot->load('conferenceAbstract')->label();
        DB::transaction(function () use ($request, $slot) {
            $row = ConferenceSlot::query()->whereKey($slot->id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            // The agenda rows of the slot go with it (foreign key, R4-14); the abstract stays.
            $row->delete();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::SLOT_REMOVED, $request->user()->id, $row->id);
        });

        return redirect()->route('admin.conference.program.talks.index', [$conference, $session])
            ->with('status', 'Removed from the program: '.$label.'. The abstract stays.');
    }

    /**
     * @param  array<string, mixed>  $attributes  the fields that differ between a talk and an item
     */
    private function create(ConferenceSlotRequest $request, Conference $conference, ConferenceSession $session, array $attributes, string $mode): RedirectResponse
    {
        try {
            $slot = DB::transaction(function () use ($request, $conference, $session, $attributes, $mode) {
                $this->sameDay($conference, $session, $mode);
                $slot = new ConferenceSlot;
                $slot->forceFill($attributes + [
                    'conference_session_id' => $session->id,
                    'conference_room_id' => $request->roomId(),
                    'starts_at' => $request->startsAt(),
                    'ends_at' => $request->endsAt(),
                ])->save();
                ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::SLOT_ADDED, $request->user()->id, $slot->id);

                return $slot;
            });
        } catch (UniqueConstraintViolationException) {
            // Another person placed the same abstract a moment ago.
            return redirect()->route('admin.conference.program.talks.index', [$conference, $session])
                ->withErrors(['abstract_id' => 'This abstract is already in the program.'], 'talk')->withInput();
        } catch (QueryException $e) {
            throw self::roomGone($e, $request, $mode);
        }

        return $this->back($conference, $session, 'Added to the program: '.$slot->load('conferenceAbstract')->label().'.', $slot->id);
    }

    /** Redirects to the talks of the session, with the warnings of the saved slot added to the message. */
    private function back(Conference $conference, ConferenceSession $session, string $message, int $slotId): RedirectResponse
    {
        foreach (ProgramWarnings::forConference($conference)[$slotId] ?? [] as $note) {
            $message .= ' Note: '.$note;
        }

        return redirect()->route('admin.conference.program.talks.index', [$conference, $session])->with('status', $message);
    }

    /** The times were read for the session's day in the conference's zone: refuse when one of the two changed meanwhile (R4-39). */
    private function sameDay(Conference $conference, ConferenceSession $session, string $bag = 'default'): void
    {
        if (! ProgramTimes::lock($conference)) {
            throw ValidationException::withMessages(['starts' => ProgramTimes::ZONE_CHANGED])->errorBag($bag);
        }
        $now = ConferenceSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
        if ($now->startsIn($conference->timezone)->toDateString() !== $session->startsIn($conference->timezone)->toDateString()) {
            throw ValidationException::withMessages(['starts' => 'The session moved to another day meanwhile. Please check the times again.'])->errorBag($bag);
        }
    }
}
