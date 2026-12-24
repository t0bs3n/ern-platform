<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PressSourceRequest;
use App\Models\ContentLog;
use App\Models\PressSource;
use App\Press\FeedAddress;
use App\Support\SeenStamp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The press sources of the Content tab (R6-02). The routes carry can:edit-content. Saving never makes a request to the outside:
 * the address is checked by its letters only (FeedAddress). Every answer goes to the list; a refused form goes back with its errors.
 */
class PressSourceController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['name', 'feed_url', 'site_url'];

    public function index(): View
    {
        $sources = PressSource::query()->orderBy('name')->orderBy('id')->get();

        return view('admin.content.press-sources', ['sources' => $sources, 'full' => $sources->count() >= PressSource::MAX]);
    }

    public function create(): View
    {
        return view('admin.content.press-source-form', ['source' => new PressSource]);
    }

    public function store(PressSourceRequest $request): RedirectResponse
    {
        $feed = FeedAddress::normalize((string) $request->validated('feed_url'));
        $site = FeedAddress::normalize((string) $request->validated('site_url'));

        try {
            $saved = DB::transaction(function () use ($request, $feed, $site) {
                // Two editors at once: count the rows under a lock and refuse again at the limit.
                if (PressSource::query()->lockForUpdate()->pluck('id')->count() >= PressSource::MAX) {
                    return null;
                }
                $source = new PressSource;
                $source->forceFill([
                    'name' => trim((string) $request->validated('name')),
                    'feed_url' => $feed,
                    'feed_hash' => PressSource::hashOf($feed),
                    'site_url' => $site,
                    'status' => PressSource::ACTIVE,
                    'created_by' => $request->user()->id,
                ])->save();
                ContentLog::write(ContentLog::KIND_PRESS_SOURCE, ContentLog::CREATED, $request->user()->id, $source->id);

                return $source;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->refused($request, 'feed_url', PressSourceRequest::ALREADY_LISTED);
        }
        if ($saved === null) {
            return $this->refused($request, 'source', PressSourceRequest::FULL);
        }

        return $this->toList()->with('status', 'Added: '.$saved->name.'.');
    }

    public function edit(PressSource $source): View
    {
        return view('admin.content.press-source-form', ['source' => $source]);
    }

    public function update(PressSourceRequest $request, PressSource $source): RedirectResponse
    {
        $feed = FeedAddress::normalize((string) $request->validated('feed_url'));
        $site = FeedAddress::normalize((string) $request->validated('site_url'));

        try {
            $name = DB::transaction(function () use ($request, $source, $feed, $site) {
                $row = PressSource::query()->whereKey($source->id)->lockForUpdate()->firstOrFail();
                SeenStamp::check($request, $row, self::FORM_COLUMNS);
                $hash = PressSource::hashOf($feed);
                $values = [
                    'name' => trim((string) $request->validated('name')),
                    'feed_url' => $feed,
                    'feed_hash' => $hash,
                    'site_url' => $site,
                ];
                if ($row->feed_hash !== $hash) {
                    // Another feed: the old feed's validators and problem are never sent to or shown for it.
                    $values += ['etag' => null, 'last_modified' => null, 'last_problem' => null, 'failures' => 0];
                }
                $row->forceFill($values)->save();
                ContentLog::write(ContentLog::KIND_PRESS_SOURCE, ContentLog::EDITED, $request->user()->id, $row->id);

                return $row->name;
            });
        } catch (UniqueConstraintViolationException) {
            return $this->refused($request, 'feed_url', PressSourceRequest::ALREADY_LISTED);
        }

        return $this->toList()->with('status', 'Saved: '.$name.'.');
    }

    public function pause(Request $request, PressSource $source): RedirectResponse
    {
        return $this->switchStatus($request, $source, PressSource::ACTIVE, PressSource::PAUSED, fn (string $name) => 'Paused: '.$name.'. Its feed is not read until you resume it.');
    }

    public function resume(Request $request, PressSource $source): RedirectResponse
    {
        return $this->switchStatus($request, $source, PressSource::PAUSED, PressSource::ACTIVE, fn (string $name) => 'Resumed: '.$name.'.');
    }

    public function delete(PressSource $source): View
    {
        return view('admin.content.press-source-delete', ['source' => $source]);
    }

    public function destroy(Request $request, PressSource $source): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);
        // The headlines of the source go with it (cascade on press_items, R6-03).
        $name = DB::transaction(function () use ($request, $source) {
            $row = PressSource::query()->whereKey($source->id)->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $row->delete();
            ContentLog::write(ContentLog::KIND_PRESS_SOURCE, ContentLog::DELETED, $request->user()->id, $row->id);

            return $row->name;
        });

        return $this->toList()->with('status', $name === null ? null : 'Removed: '.$name.'.');
    }

    /** Pause and resume change only a row that is in the expected state: a second click changes nothing and writes no line. */
    private function switchStatus(Request $request, PressSource $source, string $from, string $to, \Closure $message): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);
        $name = DB::transaction(function () use ($request, $source, $from, $to) {
            $row = PressSource::query()->whereKey($source->id)->lockForUpdate()->first();
            if ($row === null || $row->status !== $from) {
                return null;
            }
            $row->forceFill(['status' => $to])->save();
            ContentLog::write(ContentLog::KIND_PRESS_SOURCE, ContentLog::EDITED, $request->user()->id, $row->id);

            return $row->name;
        });

        return $this->toList()->with('status', $name === null ? null : $message($name));
    }

    private function toList(): RedirectResponse
    {
        return redirect()->route('admin.content.press.sources.index');
    }

    private function refused(Request $request, string $key, string $sentence): RedirectResponse
    {
        return back()->withInput($request->except('_token'))->withErrors([$key => $sentence]);
    }
}
