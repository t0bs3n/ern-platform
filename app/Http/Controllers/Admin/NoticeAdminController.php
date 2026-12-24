<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\NoticeRequest;
use App\Models\ContentLog;
use App\Models\Notice;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/** Editors write notices for members (R1-14). Routes carry can:edit-content. */
class NoticeAdminController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['kind', 'title', 'body', 'status'];

    public function create(): View
    {
        return view('admin.content.notice-form', ['notice' => new Notice(['status' => Notice::DRAFT])]);
    }

    public function store(NoticeRequest $request): RedirectResponse
    {
        $notice = new Notice;
        $this->fill($notice, $request, ContentLog::CREATED);

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$notice->title);
    }

    public function edit(Notice $notice): View
    {
        return view('admin.content.notice-form', ['notice' => $notice]);
    }

    public function update(NoticeRequest $request, Notice $notice): RedirectResponse
    {
        $this->fill($notice, $request, ContentLog::EDITED);

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$notice->title);
    }

    public function destroy(Request $request, Notice $notice): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);
        DB::transaction(function () use ($notice, $request) {
            $id = $notice->id;
            $notice->delete();
            ContentLog::write(ContentLog::KIND_NOTICE, ContentLog::DELETED, $request->user()->id, $id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Removed: '.$notice->title);
    }

    private function fill(Notice $notice, NoticeRequest $request, string $logAction): void
    {
        $notice->fill($request->validated());
        if ($notice->status === Notice::PUBLISHED && $notice->published_at === null) {
            $notice->published_at = now();
        }
        if ($notice->status === Notice::DRAFT) {
            $notice->published_at = null;
        }
        DB::transaction(function () use ($notice, $request, $logAction) {
            if ($notice->exists) {
                SeenStamp::checkStored($request, $notice, self::FORM_COLUMNS);
            }
            $notice->save();
            ContentLog::write(ContentLog::KIND_NOTICE, $logAction, $request->user()->id, $notice->id);
        });
    }
}
