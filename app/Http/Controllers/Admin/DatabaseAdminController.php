<?php

namespace App\Http\Controllers\Admin;

use App\Atlas\EntryPeople;
use App\Database\ReviewList;
use App\Database\Sources\Crossref;
use App\Database\Sources\SourceError;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DatabaseEntryRequest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationReport;
use App\Support\Like;
use App\Support\SeenStamp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The Database tab of the admin area (R2-08): find any entry, correct it, hide it or show it
 * again. Every route sits behind `can:manage-database` (the Database Lead and admins).
 */
class DatabaseAdminController extends Controller
{
    /** The session key of the details fetched for "Add a publication" (R2-19). */
    private const FETCHED = 'database_fetched';

    /** The columns the edit form shows and saves (R2-30). */
    public const FORM_COLUMNS = ['type', 'title', 'authors', 'year', 'language', 'venue', 'doi', 'url', 'method', 'open_access', 'summary', 'abstract', 'keywords'];

    private const DOI_TAKEN = 'Another entry has this DOI already.';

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

    /** "Add a publication" (R2-19): a DOI field above the empty, or filled-in, entry form. */
    public function create(Request $request): View
    {
        // The fetched details fill the form once, right after "Fill in the details". After a failed
        // save the form keeps what was typed (old input) instead.
        $fields = $request->session()->get('fetched_fields');
        $entry = new Publication(['language' => 'en']);
        if (is_array($fields)) {
            $entry->fill($fields);
        }

        return view('admin.database.create', ['entry' => $entry, 'fetched' => is_array($fields)]);
    }

    /** Asks Crossref for the details of a DOI. Whatever happens, the form opens for a check. */
    public function fetch(Request $request, Crossref $crossref): RedirectResponse
    {
        $doi = Publication::normalizeDoi(is_string($request->input('fetch_doi')) ? mb_substr($request->input('fetch_doi'), 0, 255) : null);
        $request->session()->forget(self::FETCHED);
        $back = redirect()->route('admin.database.create');

        if ($doi === null) {
            return $back->withErrors(['fetch_doi' => 'Enter the DOI, for example 10.1186/s40798-026-01134-6.'])->withInput(['fetch_doi' => '']);
        }

        $existing = Publication::where('doi', $doi)->first();
        if ($existing) {
            return $back->with('existing', $existing->id)->withInput(['fetch_doi' => $doi]);
        }

        // The reason is added (for example a missing contact address), so the Database Lead knows
        // whether to try again later. The messages hold no address and no key.
        $reason = '';
        try {
            $work = $crossref->byDoi($doi);
        } catch (SourceError $e) {
            $work = null;
            $reason = ' '.$e->getMessage();
        }
        if ($work === null) {
            return $back->with('status', 'The details could not be fetched. Enter them by hand.'.$reason)->withInput(['fetch_doi' => $doi, 'doi' => $doi]);
        }

        // Kept until the entry is added, so that it is marked as coming from Crossref.
        $request->session()->put(self::FETCHED, ['doi' => $work->doi, 'source_id' => $work->sourceId]);

        return $back->with('fetched_fields', [
            'type' => $work->type, 'title' => $work->title, 'authors' => $work->authors, 'year' => $work->year,
            'venue' => $work->venue, 'doi' => $work->doi, 'language' => $work->language ?? 'en', 'open_access' => $work->openAccess,
        ])->with('status', 'The details are filled in from Crossref. Check them, then add the entry.')->withInput(['fetch_doi' => $doi]);
    }

    public function store(DatabaseEntryRequest $request): RedirectResponse
    {
        $fetched = $request->session()->get(self::FETCHED);
        $data = $request->validated();
        $fromCrossref = is_array($fetched) && ($data['doi'] ?? null) !== null && ($fetched['doi'] ?? null) === $data['doi'];

        try {
            $publication = DB::transaction(function () use ($request, $data, $fromCrossref, $fetched): Publication {
                $publication = Publication::createWithUniqueSlug(Arr::except($data, DatabaseEntryRequest::ATLAS_FIELDS) + [
                    'source' => $fromCrossref ? 'crossref' : 'manual',
                    'source_id' => $fromCrossref ? $fetched['source_id'] : null,
                    'added_at' => now(),
                    'checked_at' => now(),
                ], ['method' => $data['method'] ?? null, 'review' => Publication::REVIEWED, 'reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
                // An abstract typed or pasted by the team counts as theirs (R2-27).
                if (filled($publication->abstract)) {
                    $publication->markAbstractEdited();
                    $publication->save();
                }
                $publication->setAtlasRows($data);
                DatabaseLog::write(DatabaseLog::ADDED, $request->user()->id, $publication->id);

                return $publication;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Somebody else added the same article between the check of the form and the save. The index is
            // named in the message: MySQL and MariaDB give its key name, SQLite the column.
            return back()->withInput()->withErrors(preg_match('/publications_doi_unique|publications\.doi\b/', $e->getMessage())
                ? ['doi' => self::DOI_TAKEN]
                : ['title' => 'Not added, because somebody else added an entry at the same moment. Please try again.']);
        }
        $request->session()->forget(self::FETCHED);

        return redirect()->route('admin.database.edit', $publication)->with('status', 'Added to the database.');
    }

    public function edit(Publication $publication): View
    {
        return view('admin.database.edit', ['publication' => $publication, 'atlasPeople' => EntryPeople::of($publication)]);
    }

    public function update(DatabaseEntryRequest $request, Publication $publication, ReviewList $list): RedirectResponse
    {
        // "Save, this work belongs" (R9-12): the corrections and the review in one step.
        $belongs = $request->post('do') === 'belongs';
        try {
            DB::transaction(function () use ($request, $publication, $list, $belongs): void {
                $row = Publication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
                abort_if($row->status === Publication::MERGED, 404);
                SeenStamp::check($request, $row, self::FORM_COLUMNS, $row->atlasStamp());
                if ($belongs && (! ReviewList::waits($row) || ! ReviewList::seen($request->post(ReviewList::SEEN_REVIEW), $row))) {
                    throw ValidationException::withMessages([SeenStamp::FIELD => SeenStamp::STALE]);
                }
                $topics = $row->topicKeys();
                // Before the entry changes: the suggestions of the form came from the saved author line (R9-13).
                EntryPeople::save($row, $request->validated(EntryPeople::FIELD), $request->post(EntryPeople::SEEN));
                $this->saveEntry($request, $row);
                if ($belongs) {
                    $list->decideLocked($row, 'belongs', $request->user(), $topics);
                }
            }, 3);
        } catch (UniqueConstraintViolationException) {
            return back()->withInput()->withErrors(['doi' => self::DOI_TAKEN]);
        }

        return redirect()->route('admin.database.edit', $publication)->with('status', $belongs ? 'Saved. The work is public and counts as reviewed.' : 'Saved.');
    }

    private function saveEntry(DatabaseEntryRequest $request, Publication $publication): void
    {
        $data = $request->validated();
        // The rule looked at the entry before the lock: a colleague may have filled the venue since.
        if (blank($data['venue'] ?? null) && $publication->venue !== '') {
            throw ValidationException::withMessages(['venue' => DatabaseEntryRequest::fieldMessages()['venue.required']]);
        }
        $data['venue'] = (string) ($data['venue'] ?? '');
        $publication->fill(Arr::except($data, DatabaseEntryRequest::ATLAS_FIELDS));
        if (array_key_exists('method', $data)) {
            $publication->setMethod($data['method']);
        }
        // R2-27: a changed abstract counts as the team's own and is never loaded over. A new DOI on an entry
        // without an abstract lets the loader ask again.
        // Browsers send line breaks as CRLF: that alone is no change of the abstract.
        $lf = fn (mixed $text): string => str_replace(["\r\n", "\r"], "\n", (string) $text);
        if ($lf($publication->abstract) !== $lf($publication->getOriginal('abstract'))) {
            $publication->markAbstractEdited();
        } elseif ($publication->isDirty('doi') && blank($publication->abstract)) {
            $publication->abstract_loaded_at = null;
        }
        $publication->checked_at = now();
        $publication->save();
        $publication->setAtlasRows($data);
        DatabaseLog::write(DatabaseLog::EDITED, $request->user()->id, $publication->id);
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
        // Read again under the lock: a colleague may have decided or merged the entry since the page was opened (R9-12).
        $changed = DB::transaction(function () use ($request, $publication, $from, $to, $action): ?bool {
            $row = Publication::query()->whereKey($publication->id)->lockForUpdate()->firstOrFail();
            abort_if($row->status === Publication::MERGED, 404);
            if ($row->status !== $from) {
                return false;
            }
            // Unclear and "does not belong" are both hidden: a colleague may have decided since the page was opened.
            if ($to === Publication::PUBLISHED && ! ReviewList::seen($request->post(ReviewList::SEEN_REVIEW), $row)) {
                return null;
            }

            // Works sorted out as unclear or not about esports never stand on the site unmarked: showing one is the review (R9-03).
            if ($to === Publication::PUBLISHED && in_array($row->review, [Publication::UNCLEAR, Publication::OUT], true)) {
                $row->markReviewed($request->user()->id);
            }
            // A decision of the review list cannot be undone any more.
            $row->forceFill(['status' => $to, 'checked_at' => now(), 'review_before' => null])->save();
            DatabaseLog::write($action, $request->user()->id, $row->id);

            return true;
        }, 3);

        return redirect()->route('admin.database.edit', $publication)
            ->with('status', match ($changed) {
                true => $message,
                false => 'Nothing changed: the entry was already '.($to === Publication::HIDDEN ? 'hidden' : 'shown').'.',
                null => 'Nothing changed: somebody else decided this work since you opened the page. Look at its review below, then press again.',
            });
    }

    /** The open problem reports (R2-14), oldest first. */
    public function reports(): View
    {
        return view('admin.database.reports', [
            // Who does not want to be listed comes first.
            'reports' => PublicationReport::open()->with(['publication', 'researcher'])
                ->orderByRaw('case when about = ? then 0 else 1 end', [PublicationReport::OBJECTION])->orderBy('created_at')->orderBy('id')->paginate(30),
        ]);
    }

    public function closeReport(Request $request, PublicationReport $report): RedirectResponse
    {
        if ($report->status !== PublicationReport::OPEN) {
            return back()->with('status', 'Nothing changed: the note was already done.');
        }
        // One click must not bury an objection: taking the person out closes it by itself (App\Atlas\Objection).
        if ($report->isObjection() && $report->researcher_id !== null && $request->post('keep') !== '1') {
            return back()->with('status', 'Not closed: open the person and take them out, or choose "Close without taking out".');
        }

        $report->forceFill(['status' => PublicationReport::DONE, 'closed_by' => $request->user()->id, 'closed_at' => now()])->save();
        // Ids and the kind only, never the note or a name.
        DatabaseLog::write(DatabaseLog::REPORT_CLOSED, $request->user()->id, $report->publication_id,
            detail: $report->about === PublicationReport::ENTRY ? null : $report->about.($report->researcher_id === null ? '' : ', person '.$report->researcher_id));

        return back()->with('status', 'Marked as done.');
    }
}
