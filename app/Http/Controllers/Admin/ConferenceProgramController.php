<?php

namespace App\Http\Controllers\Admin;

use App\Conference\ProgramWarnings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceRoomRequest;
use App\Models\Conference;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSlot;
use App\Models\ContentLog;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The program editor of a conference (R4-11): the rooms and the sessions by day. Sessions are in
 * ConferenceProgramSessionController. The routes carry `can:manage-conference` and scoped bindings, so a room of
 * another conference answers 404. Talks and items are in ConferenceProgramSlotController (R4-12); publishing is here.
 */
class ConferenceProgramController extends Controller
{
    public function index(Conference $conference): View
    {
        $zone = $conference->timezone;
        $sessions = $conference->sessions()->get();

        return view('admin.conference.program.index', [
            'conference' => $conference,
            'rooms' => $conference->rooms()->get(),
            'warnings' => ProgramWarnings::forConference($conference),
            'talkCounts' => ConferenceSlot::query()->whereIn('conference_session_id', $sessions->modelKeys())->selectRaw('conference_session_id as session_key, count(*) as total')->groupBy('conference_session_id')->pluck('total', 'session_key'),
            'days' => $sessions->groupBy(fn ($session) => $session->startsIn($zone)->toDateString())->sortKeys(),
        ]);
    }

    public function storeRoom(ConferenceRoomRequest $request, Conference $conference): RedirectResponse
    {
        $data = $request->validated();
        $room = DB::transaction(function () use ($request, $conference, $data) {
            $room = new ConferenceRoom;
            $room->conference_id = $conference->id;
            $room->fill(['name' => trim($data['name']), 'position' => (int) ($data['position'] ?? 0)])->save();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::ROOM_ADDED, $request->user()->id, $room->id);

            return $room;
        });

        return redirect()->route('admin.conference.program.index', $conference)->with('status', 'Added the room: '.$room->name.'.');
    }

    public function updateRoom(ConferenceRoomRequest $request, Conference $conference, ConferenceRoom $room): RedirectResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($request, $room, $data) {
            $row = ConferenceRoom::query()->whereKey($room->id)->lockForUpdate()->firstOrFail();
            if (SeenStamp::isOld($request, $row, ['name', 'position'])) {
                throw ValidationException::withMessages(['name' => SeenStamp::STALE])->errorBag('room');
            }
            $row->fill(['name' => trim($data['name']), 'position' => (int) ($data['position'] ?? 0)])->save();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::ROOM_EDITED, $request->user()->id, $row->id);
        });

        return redirect()->route('admin.conference.program.index', $conference)->with('status', 'Saved the room: '.trim($data['name']).'.');
    }

    public function destroyRoom(Request $request, Conference $conference, ConferenceRoom $room): RedirectResponse
    {
        $refused = null;
        DB::transaction(function () use ($request, $room, &$refused) {
            $row = ConferenceRoom::query()->whereKey($room->id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $talks = $row->talkCount();
            if ($talks > 0) {
                $refused = 'The room '.$row->name.' has '.$talks.($talks === 1 ? ' talk' : ' talks').' and cannot be removed. Move the talks to another room first.';

                return;
            }
            $row->delete();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::ROOM_REMOVED, $request->user()->id, $row->id);
        });

        if ($refused !== null) {
            return redirect()->route('admin.conference.program.index', $conference)->withErrors(['room' => $refused], 'room');
        }

        return redirect()->route('admin.conference.program.index', $conference)->with('status', 'Removed the room: '.$room->name.'.');
    }

    /**
     * "Publish the program" (R4-12, question 5): sets the time once. A program that is public already keeps its first time
     * and writes no second log line.
     */
    public function publish(Request $request, Conference $conference): RedirectResponse
    {
        $done = DB::transaction(function () use ($request, $conference) {
            $row = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
            if ($row->program_published_at !== null) {
                return false;
            }
            $row->forceFill(['program_published_at' => now()])->save();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::PUBLISHED, $request->user()->id, $row->id);

            return true;
        });

        return redirect()->route('admin.conference.program.index', $conference)
            ->with('status', $done ? 'The program is public. Changes show at once.' : 'The program is public already.');
    }

    /** "Take the program offline": empties the time. The agenda rows of members stay. */
    public function offline(Request $request, Conference $conference): RedirectResponse
    {
        $done = DB::transaction(function () use ($request, $conference) {
            $row = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
            if ($row->program_published_at === null) {
                return false;
            }
            $row->forceFill(['program_published_at' => null])->save();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::HIDDEN, $request->user()->id, $row->id);

            return true;
        });

        return redirect()->route('admin.conference.program.index', $conference)
            ->with('status', $done ? 'The program is not public now.' : 'The program is not public yet.');
    }
}
