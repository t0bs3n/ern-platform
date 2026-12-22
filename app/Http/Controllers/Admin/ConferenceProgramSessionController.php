<?php

namespace App\Http\Controllers\Admin;

use App\Conference\ProgramTimeMissing;
use App\Conference\ProgramTimes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceSessionRequest;
use App\Models\Conference;
use App\Models\ConferenceSession;
use App\Models\ContentLog;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The sessions of the program (R4-11). Times are typed in the conference's time zone and stored in UTC (the request
 * does the conversion). A session outside the conference days is saved with a warning, not refused: pre-conference workshops.
 */
class ConferenceProgramSessionController extends Controller
{
    /** The columns the form shows and saves (R4-40). */
    public const FORM_COLUMNS = ['title', 'kind', 'starts_at', 'ends_at', 'note', 'stream_url'];

    public function create(Conference $conference): View
    {
        return view('admin.conference.program.session', ['conference' => $conference, 'session' => new ConferenceSession(['kind' => 'parallel'])]);
    }

    public function store(ConferenceSessionRequest $request, Conference $conference): RedirectResponse
    {
        $session = new ConferenceSession;
        $session->conference_id = $conference->id;

        return $this->save($request, $conference, $session);
    }

    public function edit(Conference $conference, ConferenceSession $session): View
    {
        return view('admin.conference.program.session', ['conference' => $conference, 'session' => $session]);
    }

    public function update(ConferenceSessionRequest $request, Conference $conference, ConferenceSession $session): RedirectResponse
    {
        return $this->save($request, $conference, $session);
    }

    public function confirmDelete(Conference $conference, ConferenceSession $session): View
    {
        return view('admin.conference.program.delete', ['conference' => $conference, 'session' => $session, 'talks' => $session->talkCount()]);
    }

    public function destroy(Request $request, Conference $conference, ConferenceSession $session): RedirectResponse
    {
        DB::transaction(function () use ($request, $session) {
            $row = ConferenceSession::query()->whereKey($session->id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            // The talks of the session go with it (cascade); the abstracts stay.
            $row->delete();
            ContentLog::write(ContentLog::KIND_PROGRAM, ContentLog::DELETED, $request->user()->id, $row->id);
        });

        return redirect()->route('admin.conference.program.index', $conference)->with('status', 'Removed the session: '.$session->title.'.');
    }

    private function save(ConferenceSessionRequest $request, Conference $conference, ConferenceSession $session): RedirectResponse
    {
        $data = $request->validated();
        $isNew = ! $session->exists;

        $moved = 0;
        $row = DB::transaction(function () use ($request, $conference, $session, $data, $isNew, &$moved) {
            if (! ProgramTimes::lock($conference)) {
                throw ValidationException::withMessages(['starts' => ProgramTimes::ZONE_CHANGED]);
            }
            $row = $isNew ? $session : ConferenceSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (! $isNew) {
                SeenStamp::check($request, $row, self::FORM_COLUMNS);
            }
            $row->fill([
                'title' => trim($data['title']),
                'kind' => $data['kind'],
                'note' => filled($data['note'] ?? null) ? trim($data['note']) : null,
            ]);
            $row->forceFill([
                'starts_at' => $request->startsAt(),
                'ends_at' => $request->endsAt(),
                'stream_url' => $request->streamUrl(),
            ])->save();
            // The talks stay with their session: a new day takes them along (R4-39).
            try {
                $moved = ProgramTimes::followDay($row, $conference->timezone);
            } catch (ProgramTimeMissing $e) {
                throw ValidationException::withMessages(['day' => 'A talk of this session starts or ends at '.$e->getMessage().', and this time does not exist on this day because the clocks change. Change the talk first.']);
            }
            ContentLog::write(ContentLog::KIND_PROGRAM, $isNew ? ContentLog::CREATED : ContentLog::EDITED, $request->user()->id, $row->id);

            return $row;
        });

        $message = ($isNew ? 'Added the session: ' : 'Saved the session: ').$row->title.'.';
        if ($moved > 0) {
            $message .= $moved === 1 ? ' Its talk moved to the new day.' : ' Its '.$moved.' talks moved to the new day.';
        }
        if ($row->isOutsideDays($conference)) {
            $message .= ' Note: this day is outside the days of the conference ('.$conference->datesText().').';
        }

        return redirect()->route('admin.conference.program.index', $conference)->with('status', $message);
    }
}
