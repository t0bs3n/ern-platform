<?php

namespace App\Http\Controllers\Admin;

use App\Conference\AbstractTakeDown;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceAbstractRequest;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Support\SeenStamp;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The abstracts of a conference (R4-04), for the conference team (the routes carry `can:manage-conference`).
 * Every change is saved through the model, one row at a time: never a query or relation update, because the
 * model refuses a recording on a withheld title (a test reads this code). The log keeps ids and words only,
 * and the flash texts hold no title either (the session table is backed up).
 */
class ConferenceAbstractController extends Controller
{
    public const SEARCH_MAX = 200;

    /** The columns the form shows and saves (R4-40). The recording has its own form and its own check. */
    public const FORM_COLUMNS = ['title', 'byline', 'authors', 'format', 'book_page', 'position', 'sections', 'keywords', 'references'];

    public function index(Request $request, Conference $conference): View
    {
        $all = $conference->abstracts()->inBookOrder()->get();

        $status = $request->query('status');
        $status = is_string($status) && in_array($status, ConferenceAbstract::STATUSES, true) ? $status : null;
        $search = $request->query('q');
        $search = is_string($search) && trim($search) !== '' && mb_strlen($search) <= self::SEARCH_MAX ? trim($search) : null;

        // A conference has a few hundred abstracts at most: the search runs here, so "%" and "_" are plain text.
        $shown = $all->filter(fn (ConferenceAbstract $a) => ($status === null || $a->status === $status)
            && ($search === null || mb_stripos($a->title, $search) !== false))->values();

        return view('admin.conference.abstracts.index', [
            'conference' => $conference,
            'abstracts' => $shown,
            'total' => $all->count(),
            'counts' => [
                ConferenceAbstract::PUBLISHED => $all->where('status', ConferenceAbstract::PUBLISHED)->count(),
                ConferenceAbstract::DRAFT => $all->where('status', ConferenceAbstract::DRAFT)->count(),
                ConferenceAbstract::HIDDEN => $all->where('status', ConferenceAbstract::HIDDEN)->count(),
            ],
            'status' => $status,
            'search' => $search,
        ]);
    }

    public function create(Conference $conference): View
    {
        $next = $conference->abstracts()->max('position');
        $abstract = new ConferenceAbstract(['position' => $next === null ? 1 : (int) $next + 1, 'format' => 'talk']);

        return view('admin.conference.abstracts.form', ['conference' => $conference, 'abstract' => $abstract]);
    }

    public function store(ConferenceAbstractRequest $request, Conference $conference): RedirectResponse
    {
        $abstract = new ConferenceAbstract;
        $abstract->conference()->associate($conference);
        $abstract->fill($request->cleaned());

        try {
            DB::transaction(function () use ($abstract, $request): void {
                $abstract->save();
                ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::CREATED, $request->user()->id, $abstract->id);
            });
        } catch (WithheldTalkException $e) {
            return back()->withInput()->withErrors(['title' => $e->getMessage()]);
        }

        return redirect()->route('admin.conference.abstracts.edit', [$conference, $abstract])->with('status', 'Added as a draft.');
    }

    public function edit(Conference $conference, ConferenceAbstract $abstract): View
    {
        return view('admin.conference.abstracts.form', ['conference' => $conference, 'abstract' => $abstract]);
    }

    public function update(ConferenceAbstractRequest $request, Conference $conference, ConferenceAbstract $abstract): RedirectResponse
    {
        try {
            $gone = DB::transaction(function () use ($abstract, $request): int {
                $row = ConferenceAbstract::query()->whereKey($abstract->id)->lockForUpdate()->firstOrFail();
                SeenStamp::check($request, $row, self::FORM_COLUMNS);
                $people = $row->researchers()->count();
                $row->fill($request->cleaned())->save();
                ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::EDITED, $request->user()->id, $row->id);

                return $people - $row->researchers()->count();
            });
        } catch (WithheldTalkException) {
            // Renaming a recorded abstract to a withheld title: nothing is saved.
            return back()->withInput()->withErrors(['title' => WithheldTalks::RECORDING_MESSAGE]);
        }

        return redirect()->route('admin.conference.abstracts.edit', [$conference, $abstract])->with('status', match ($gone) {
            0 => 'Saved.',
            1 => 'Saved. One person is no longer connected with this abstract in the atlas.',
            default => 'Saved. '.$gone.' people are no longer connected with this abstract in the atlas.',
        });
    }

    public function publish(Request $request, Conference $conference, ConferenceAbstract $abstract): RedirectResponse
    {
        $back = redirect()->route('admin.conference.abstracts.edit', [$conference, $abstract]);

        try {
            [$message, $fromHidden, $created] = DB::transaction(function () use ($abstract, $request): array {
                $row = ConferenceAbstract::query()->whereKey($abstract->id)->lockForUpdate()->firstOrFail();
                if ($row->status === ConferenceAbstract::PUBLISHED) {
                    return ['This abstract is public already.', false, 0];
                }
                $fromHidden = $row->status === ConferenceAbstract::HIDDEN;
                $row->forceFill(['status' => ConferenceAbstract::PUBLISHED])->save();
                ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::PUBLISHED, $request->user()->id, $row->id);

                return ['Published.', $fromHidden, (int) $row->created_at?->getTimestamp()];
            });
        } catch (WithheldTalkException $e) {
            return $back->withErrors(['title' => $e->getMessage()]);
        }

        // After the commit (R4-37): a later "shown" ends an earlier "hidden" in the record, so a restore does not hide it again.
        if ($fromHidden) {
            WithdrawalRecord::appendAbstractSafely([[$abstract->id, $created, 'shown']]);
        }

        return $back->with('status', $message);
    }

    /** A take-down always works: on a withheld title the recording fields (they can never be valid there) are emptied too. */
    public function hide(Request $request, Conference $conference, ConferenceAbstract $abstract): RedirectResponse
    {
        [$message, $changed, $created] = DB::transaction(function () use ($abstract, $request): array {
            $row = ConferenceAbstract::query()->whereKey($abstract->id)->lockForUpdate()->firstOrFail();
            if ($row->status === ConferenceAbstract::HIDDEN) {
                return ['This abstract is hidden already.', false, 0];
            }
            AbstractTakeDown::hide($row);
            $row->save();
            ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::HIDDEN, $request->user()->id, $row->id);

            return ['Hidden. The abstract is no longer on the conference pages.', true, (int) $row->created_at?->getTimestamp()];
        });

        // After the commit (R4-37): the restore hides it again when the backup is older. A failure never blocks the hide.
        if ($changed) {
            WithdrawalRecord::appendAbstractSafely([[$abstract->id, $created, 'hidden']]);
        }

        return redirect()->route('admin.conference.abstracts.edit', [$conference, $abstract])->with('status', $message);
    }

    public function confirmPublishDrafts(Conference $conference): View
    {
        return view('admin.conference.abstracts.publish-drafts', [
            'conference' => $conference,
            'drafts' => $conference->abstracts()->where('status', ConferenceAbstract::DRAFT)->count(),
        ]);
    }

    /** Every draft is saved through the model on its own (no mass update). Hidden abstracts are never touched. */
    public function publishDrafts(Request $request, Conference $conference): RedirectResponse
    {
        $expected = $request->validate(['count' => ['required', 'integer', 'min:0']], [
            'count.required' => 'Open the confirmation page again.',
            'count.integer' => 'Open the confirmation page again.',
            'count.min' => 'Open the confirmation page again.',
        ])['count'];
        $list = redirect()->route('admin.conference.abstracts.index', $conference);

        $result = DB::transaction(function () use ($conference, $request, $expected): array {
            $drafts = $conference->abstracts()->where('status', ConferenceAbstract::DRAFT)->lockForUpdate()->get();
            if ($drafts->count() !== (int) $expected) {
                return ['changed' => true, 'published' => 0, 'skipped' => 0];
            }
            $published = 0;
            $skipped = 0;
            foreach ($drafts as $draft) {
                try {
                    $draft->forceFill(['status' => ConferenceAbstract::PUBLISHED])->save();
                    ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::PUBLISHED, $request->user()->id, $draft->id);
                    $published++;
                } catch (WithheldTalkException) {
                    $skipped++;
                }
            }

            return ['changed' => false, 'published' => $published, 'skipped' => $skipped];
        });

        if ($result['changed']) {
            return $list->with('status', 'The number of drafts changed since you opened the page. Check the list and try again.');
        }
        if ($result['published'] === 0 && $result['skipped'] === 0) {
            return $list->with('status', 'There are no drafts to publish.');
        }
        $message = 'Published '.$result['published'].' '.($result['published'] === 1 ? 'abstract' : 'abstracts').'.';
        if ($result['skipped'] > 0) {
            $message .= ' '.$result['skipped'].' could not be published: '.WithheldTalks::RECORDING_MESSAGE;
        }

        return $list->with('status', $message);
    }
}
