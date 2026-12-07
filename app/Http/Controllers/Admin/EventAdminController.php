<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\EventRequest;
use App\Models\ContentLog;
use App\Models\Event;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Editors add events and deadlines (R1-08). Routes carry can:edit-content. */
class EventAdminController extends Controller
{
    public function create(): View
    {
        return view('admin.content.event-form', ['event' => new Event(['kind' => 'Association', 'timezone' => config('ern.event_timezone')])]);
    }

    public function store(EventRequest $request): RedirectResponse
    {
        $event = DB::transaction(function () use ($request) {
            $event = Event::create($request->eventValues());
            ContentLog::write(ContentLog::KIND_EVENT, ContentLog::CREATED, $request->user()->id, $event->id);

            return $event;
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$event->title);
    }

    public function edit(Event $event): View
    {
        return view('admin.content.event-form', ['event' => $event]);
    }

    public function update(EventRequest $request, Event $event): RedirectResponse
    {
        DB::transaction(function () use ($event, $request) {
            $event->update($request->eventValues());
            ContentLog::write(ContentLog::KIND_EVENT, ContentLog::EDITED, $request->user()->id, $event->id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$event->title);
    }

    public function destroy(Request $request, Event $event): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);
        DB::transaction(function () use ($event, $request) {
            $id = $event->id;
            $event->delete();
            ContentLog::write(ContentLog::KIND_EVENT, ContentLog::DELETED, $request->user()->id, $id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Removed: '.$event->title);
    }
}
