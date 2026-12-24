<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PageRequest;
use App\Models\ContentLog;
use App\Models\Page;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** Editors write and change pages (R1-01). Routes carry can:edit-content; the request checks it again. */
class PageController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['title', 'body'];

    public function create(): View
    {
        return view('admin.content.page-form', ['page' => new Page]);
    }

    public function store(PageRequest $request): View|RedirectResponse
    {
        if ($request->boolean('preview')) {
            $request->session()->now('_old_input', $request->except(['_token', '_method']));

            return view('admin.content.page-form', ['page' => new Page, 'preview' => new Page($request->safe()->only(['title', 'body']))]);
        }

        $page = new Page($request->safe()->only(['title', 'body']));
        $page->slug = $request->string('slug')->toString();
        DB::transaction(function () use ($page, $request) {
            $page->save();
            ContentLog::write(ContentLog::KIND_PAGE, ContentLog::CREATED, $request->user()->id, $page->id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$page->title);
    }

    public function edit(Page $page): View
    {
        return view('admin.content.page-form', ['page' => $page]);
    }

    public function update(PageRequest $request, Page $page): View|RedirectResponse
    {
        if ($request->boolean('preview')) {
            $request->session()->now('_old_input', $request->except(['_token', '_method']));

            return view('admin.content.page-form', ['page' => $page, 'preview' => (clone $page)->fill($request->safe()->only(['title', 'body']))]);
        }

        DB::transaction(function () use ($page, $request) {
            SeenStamp::checkStored($request, $page, self::FORM_COLUMNS);
            $page->update($request->safe()->only(['title', 'body']));
            ContentLog::write(ContentLog::KIND_PAGE, ContentLog::EDITED, $request->user()->id, $page->id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$page->title);
    }
}
