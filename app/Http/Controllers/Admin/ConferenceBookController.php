<?php

namespace App\Http\Controllers\Admin;

use App\Conference\BookPdf;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceBookRequest;
use App\Models\Conference;
use App\Models\ContentLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\View;
use Throwable;

/**
 * The Book of Abstracts file of a conference (R4-19), for the conference team (the routes carry `can:manage-conference`).
 * The order of an upload: check the fields, write the new file under a random name, then change the row and write the log line in
 * one transaction. The replaced or removed file is deleted after the commit, a new file whose save failed is deleted at once.
 * A draft conference can have its book uploaded; the file is public only when the conference is.
 */
class ConferenceBookController extends Controller
{
    public function edit(Request $request, Conference $conference): View
    {
        // A post above the hosting's size never reaches the controller (the framework refuses it first), so the refusal comes back
        // as this fixed address (bootstrap/app.php). Only this one word is read.
        if ($request->query('file') === 'too-large') {
            // Shared, not given to the view alone: the field components read the shared errors.
            view()->share('errors', (new ViewErrorBag)->put('default', new MessageBag(['book' => BookPdf::TOO_LARGE])));
        }

        return view('admin.conference.book', [
            'conference' => $conference,
            'stored' => filled($conference->book_pdf_path),
            'fileExists' => $conference->hasBookFile(),
        ]);
    }

    public function store(ConferenceBookRequest $request, Conference $conference): RedirectResponse
    {
        $pages = (int) $request->validated('pages');
        $upload = $request->file('book');
        $back = redirect()->route('admin.conference.book.edit', $conference);

        if (! $upload instanceof UploadedFile) {
            if (! $conference->hasBookFile()) {
                return $back->withInput($request->except('book'))->withErrors(['book' => BookPdf::WRONG_TYPE]);
            }

            return $this->savePages($request, $conference, $pages, $back);
        }

        $path = BookPdf::store($upload, $conference->id);
        if ($path === null) {
            return $back->withInput($request->except('book'))
                ->withErrors(['book' => BookPdf::isPdf($upload) ? BookPdf::NOT_STORED : BookPdf::WRONG_TYPE]);
        }

        $replaced = null;
        $had = false;
        try {
            DB::transaction(function () use ($request, $conference, $pages, $path, $upload, &$replaced, &$had) {
                $row = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
                $replaced = $row->book_pdf_path;
                $had = BookPdf::belongsTo($replaced, $row->id);
                $row->forceFill(['book_pdf_path' => $path, 'book_pdf_pages' => $pages, 'book_pdf_bytes' => (int) $upload->getSize()])->save();
                ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::EDITED, $request->user()->id, $row->id);
            });
        } catch (Throwable $e) {
            BookPdf::deleteFile($path);
            throw $e;
        }

        // After the commit: the old file goes only when it was made for this conference and the row no longer points to it.
        if (BookPdf::belongsTo($replaced, $conference->id) && $replaced !== $path) {
            BookPdf::deleteFile($replaced);
        }

        return $back->with('status', $had ? 'The PDF is replaced.' : 'The PDF is uploaded.');
    }

    /** "Remove the file": the file goes after the commit. */
    public function destroy(Request $request, Conference $conference): RedirectResponse
    {
        $old = null;
        $removed = DB::transaction(function () use ($request, $conference, &$old): bool {
            $row = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
            if (blank($row->book_pdf_path)) {
                return false;
            }
            $old = $row->book_pdf_path;
            $row->forceFill(['book_pdf_path' => null, 'book_pdf_pages' => null, 'book_pdf_bytes' => null])->save();
            ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::EDITED, $request->user()->id, $row->id);

            return true;
        });
        if ($removed && BookPdf::belongsTo($old, $conference->id)) {
            BookPdf::deleteFile($old);
        }

        return redirect()->route('admin.conference.book.edit', $conference)
            ->with('status', $removed ? 'The file is removed.' : 'Nothing changed: there is no file.');
    }

    /** The number of pages alone, for a conference whose file is stored. */
    private function savePages(Request $request, Conference $conference, int $pages, RedirectResponse $back): RedirectResponse
    {
        DB::transaction(function () use ($request, $conference, $pages) {
            $row = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
            if ($row->book_pdf_pages === $pages) {
                return;
            }
            $row->forceFill(['book_pdf_pages' => $pages])->save();
            ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::EDITED, $request->user()->id, $row->id);
        });

        return $back->with('status', 'Saved.');
    }
}
