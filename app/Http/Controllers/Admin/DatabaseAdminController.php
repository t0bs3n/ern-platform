<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DatabaseEntryRequest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationReport;
use App\Support\Like;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Database tab of the admin area (R2-08): find any entry, correct it, hide it or show it
 * again. Every route sits behind `can:manage-database` (the Database Lead and admins).
 */
class DatabaseAdminController extends Controller
{
    public function entries(Request $request): View
    {
        $q = mb_substr(trim((string) (is_string($request->query('q')) ? $request->query('q') : '')), 0, 200);
        $status = in_array($request->query('status'), [Publication::PUBLISHED, Publication::HIDDEN, Publication::MERGED], true) ? $request->query('status') : null;

        $entries = Publication::query()
            ->when($q !== '', function ($query) use ($q) {
                foreach (preg_split('/\s+/u', $q) ?: [] as $word) {
                    $pattern = Like::contains($word);
                    $query->where(fn ($w) => $w->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("authors LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("doi LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("slug LIKE ? ESCAPE '!'", [$pattern]));
                }
            })
            ->when($status, fn ($query) => $query->where('status', $status))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->paginate(30)->withQueryString();

        return view('admin.database.entries', ['entries' => $entries, 'q' => $q, 'status' => $status]);
    }

    public function edit(Publication $publication): View
    {
        return view('admin.database.edit', ['publication' => $publication]);
    }

    public function update(DatabaseEntryRequest $request, Publication $publication): RedirectResponse
    {
        abort_if($publication->status === Publication::MERGED, 404);

        $publication->fill($request->validated());
        $publication->checked_at = now();
        $publication->save();
        DatabaseLog::write(DatabaseLog::EDITED, $request->user()->id, $publication->id);

        return redirect()->route('admin.database.edit', $publication)->with('status', 'Saved.');
    }

    public function hide(Request $request, Publication $publication): RedirectResponse
    {
        return $this->setStatus($request, $publication, Publication::PUBLISHED, Publication::HIDDEN, DatabaseLog::HIDDEN, 'Hidden from the database.');
    }

    public function show(Request $request, Publication $publication): RedirectResponse
    {
        return $this->setStatus($request, $publication, Publication::HIDDEN, Publication::PUBLISHED, DatabaseLog::SHOWN, 'Shown in the database again.');
    }

    private function setStatus(Request $request, Publication $publication, string $from, string $to, string $action, string $message): RedirectResponse
    {
        abort_if($publication->status === Publication::MERGED, 404);

        if ($publication->status !== $from) {
            return redirect()->route('admin.database.edit', $publication)->with('status', 'Nothing changed: the entry was already '.($to === Publication::HIDDEN ? 'hidden' : 'shown').'.');
        }

        $publication->forceFill(['status' => $to, 'checked_at' => now()])->save();
        DatabaseLog::write($action, $request->user()->id, $publication->id);

        return redirect()->route('admin.database.edit', $publication)->with('status', $message);
    }

    /** The open problem reports (R2-14), oldest first. */
    public function reports(): View
    {
        return view('admin.database.reports', [
            'reports' => PublicationReport::where('status', PublicationReport::OPEN)->with('publication')
                ->orderBy('created_at')->orderBy('id')->paginate(30),
        ]);
    }

    public function closeReport(Request $request, PublicationReport $report): RedirectResponse
    {
        if ($report->status !== PublicationReport::OPEN) {
            return back()->with('status', 'Nothing changed: the note was already done.');
        }

        $report->forceFill(['status' => PublicationReport::DONE, 'closed_by' => $request->user()->id, 'closed_at' => now()])->save();
        DatabaseLog::write(DatabaseLog::REPORT_CLOSED, $request->user()->id, $report->publication_id);

        return back()->with('status', 'Marked as done.');
    }
}
