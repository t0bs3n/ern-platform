<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeachingUnitCreateRequest;
use App\Http\Requests\Admin\TeachingUnitDraftRequest;
use App\Models\ConferenceAbstract;
use App\Models\LectureProposal;
use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Support\Like;
use App\Teaching\AbstractLink;
use App\Teaching\Chapters;
use App\Teaching\DraftSaver;
use App\Teaching\MaterialsAcceptance;
use App\Teaching\Recording;
use App\Teaching\UnitDraft;
use App\Teaching\UnitFromProposal;
use App\Teaching\UnitPermissions;
use App\Teaching\UnitPublisher;
use App\Teaching\UnitSlides;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The teaching library in the Teaching tab (R3-02): the list, "New teaching unit", the editor with
 * its drafts, the essential readings, publishing, taking a unit offline, and the preview (R3-02, R3-03). Every route sits behind `can:manage-teaching` (the lecture team and
 * admins). Saving a draft never touches the published columns.
 */
class TeachingUnitAdminController extends Controller
{
    private const CHOOSE_PUBLICATION = 'Choose a publication from the search.';

    public function library(): View
    {
        // Never the draft or the transcript: the page stays small however long they grow.
        $units = TeachingUnit::query()
            ->select(['id', 'title', 'status', 'version_minor', 'permission_recording', 'recording_id', 'recording_minutes', 'draft_saved_at', 'lecture_proposal_id'])
            // Only the times of the materials, never a name or an address (R3-24).
            ->with(['proposal' => fn ($q) => $q->select(MaterialsAcceptance::COLUMNS)])
            ->orderBy('title')->orderBy('id')
            ->paginate(50);

        // Proposals from "Materials in preparation" onward that have no unit yet, on the first page above the units (R3-24).
        $proposals = $units->onFirstPage()
            ? LectureProposal::query()->select([...MaterialsAcceptance::COLUMNS, 'title', 'step', 'perm_recording'])
                ->where('step', '>=', UnitFromProposal::FIRST_STEP)->whereNull('outcome')
                // Written with a named column, so that the page never reads a whole unit row to know that one exists.
                ->whereNotExists(fn ($q) => $q->select('teaching_units.id')->from('teaching_units')->whereColumn('teaching_units.lecture_proposal_id', 'lecture_proposals.id'))
                ->orderBy('step')->orderBy('id')->limit(100)->get()
            : collect();

        return view('admin.teaching.library', ['units' => $units, 'proposals' => $proposals]);
    }

    public function store(TeachingUnitCreateRequest $request): RedirectResponse
    {
        try {
            $unit = DB::transaction(function () use ($request): TeachingUnit {
                // The three text columns have no default in the table, so they are set to empty on purpose.
                $unit = TeachingUnit::createWithUniqueSlug(
                    ['title' => $request->validated('title'), 'speaker_line' => '', 'topic' => '', 'level' => ''],
                    ['status' => TeachingUnit::DRAFT],
                );
                TeachingLog::write(TeachingLog::UNIT_CREATED, $request->user()->id, $unit->id);

                return $unit;
            });
        } catch (WithheldTalkException) {
            return back()->withInput()->withErrors(['title' => WithheldTalks::MESSAGE]);
        }

        return redirect()->route('admin.teaching.units.edit', $unit)
            ->with('status', 'The teaching unit is created. Nothing is public until you publish.');
    }

    public function edit(Request $request, TeachingUnit $unit): View
    {
        return view('admin.teaching.edit', $this->editorData($unit) + $this->readingsData($request, $unit) + $this->abstractData($request, $unit) + $this->versionsData($unit));
    }

    public function update(TeachingUnitDraftRequest $request, TeachingUnit $unit): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $error = DraftSaver::save($request, $unit, $validated['draft_saved_at'] ?? null, fn (TeachingUnit $locked): array => UnitDraft::merge($locked, $validated, $request->recordingValues()));
        } catch (WithheldTalkException) {
            return back()->withInput()->withErrors(['title' => WithheldTalks::MESSAGE]);
        }

        if ($error !== null) {
            return back()->withInput()->withErrors(['draft_saved_at' => $error]);
        }

        return redirect()->route('admin.teaching.units.edit', $unit)->with('status', 'Draft saved. Nothing is public until you publish.');
    }

    public function addReading(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'publication_id' => ['bail', 'required', 'integer', Rule::exists('publications', 'id')->where('status', Publication::PUBLISHED)],
            'draft_saved_at' => ['present', 'nullable', 'integer'],
        ], ['publication_id.*' => self::CHOOSE_PUBLICATION, 'draft_saved_at.*' => DraftSaver::STALE]);
        if ($input->fails()) {
            return $this->readingsBack($request, $unit)->withErrors(['readings' => $input->errors()->first()]);
        }
        $id = (int) $input->validated()['publication_id'];

        return $this->changeReadings($request, $unit, $input->validated()['draft_saved_at'], function (TeachingUnit $locked) use ($id) {
            $ids = UnitDraft::readingIds($locked);
            if (in_array($id, $ids, true)) {
                return 'It is in the readings already.';
            }
            if (count($ids) >= UnitDraft::READINGS_MAX) {
                return 'At most '.UnitDraft::READINGS_MAX.' essential readings.';
            }

            return $this->draftWithReadings($locked, [...$ids, $id]);
        }, 'Added to the readings of the draft.');
    }

    public function moveReading(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'publication_id' => ['bail', 'required', 'integer'],
            'direction' => ['required', 'string', Rule::in(['up', 'down'])],
            'draft_saved_at' => ['present', 'nullable', 'integer'],
        ], ['publication_id.*' => self::CHOOSE_PUBLICATION, 'direction.*' => 'Please choose one.', 'draft_saved_at.*' => DraftSaver::STALE]);
        if ($input->fails()) {
            return $this->readingsBack($request, $unit)->withErrors(['readings' => $input->errors()->first()]);
        }
        $id = (int) $input->validated()['publication_id'];
        $step = $input->validated()['direction'] === 'up' ? -1 : 1;

        return $this->changeReadings($request, $unit, $input->validated()['draft_saved_at'], function (TeachingUnit $locked) use ($id, $step) {
            $ids = UnitDraft::readingIds($locked);
            $from = array_search($id, $ids, true);
            if ($from === false) {
                return 'Nothing changed: it was not in the readings.';
            }
            $to = $from + $step;
            if ($to < 0 || $to >= count($ids)) {
                return 'Nothing changed: it cannot move further.';
            }
            [$ids[$from], $ids[$to]] = [$ids[$to], $ids[$from]];

            return $this->draftWithReadings($locked, $ids);
        }, 'The order is saved in the draft.');
    }

    public function removeReading(Request $request, TeachingUnit $unit, int $publication): RedirectResponse
    {
        $input = Validator::make($request->all(), ['draft_saved_at' => ['present', 'nullable', 'integer']], ['draft_saved_at.*' => DraftSaver::STALE]);
        if ($input->fails()) {
            return $this->readingsBack($request, $unit)->withErrors(['readings' => $input->errors()->first()]);
        }

        return $this->changeReadings($request, $unit, $input->validated()['draft_saved_at'], function (TeachingUnit $locked) use ($publication) {
            $ids = UnitDraft::readingIds($locked);
            if (! in_array($publication, $ids, true)) {
                return 'Nothing changed: it was not in the readings.';
            }

            return $this->draftWithReadings($locked, array_values(array_diff($ids, [$publication])));
        }, 'Removed from the readings of the draft.');
    }

    /** @param  Closure(TeachingUnit): (array<string, mixed>|string)  $change */
    private function changeReadings(Request $request, TeachingUnit $unit, mixed $stamp, Closure $change, string $done): RedirectResponse
    {
        try {
            $error = DraftSaver::save($request, $unit, $stamp, $change);
        } catch (WithheldTalkException) {
            $error = WithheldTalks::MESSAGE;
        }

        return $error === null
            ? $this->readingsBack($request, $unit)->with('status', $done)
            : $this->readingsBack($request, $unit)->withErrors(['readings' => $error]);
    }

    /**
     * The draft with this list of readings: an existing draft keeps all its keys, a unit without a
     * draft gets one from its published values and readings.
     *
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private function draftWithReadings(TeachingUnit $locked, array $ids): array
    {
        $draft = UnitDraft::merge($locked, []);
        $draft['publication_ids'] = array_values($ids);

        return $draft;
    }

    /** Back to the readings card of the editor, with the search kept. */
    private function readingsBack(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $q = self::cleanQuery($request->input('q'));

        return redirect()->to(route('admin.teaching.units.edit', ['unit' => $unit] + ($q === '' ? [] : ['q' => $q])).'#readings');
    }

    /** What the editor shows below the form is chosen here, so it works on a page that kept its search. */
    private static function cleanQuery(mixed $q): string
    {
        if (! is_string($q) || ! mb_check_encoding($q, 'UTF-8')) {
            return '';
        }

        return mb_substr(trim($q), 0, 200);
    }

    public function publish(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $back = redirect()->to(route('admin.teaching.units.edit', $unit).'#unit-publish');
        $input = Validator::make($request->all(), [
            'status' => ['required', 'string', Rule::in(TeachingUnit::STATUSES)],
            'draft_saved_at' => ['present', 'nullable', 'integer'],
        ], ['status.*' => 'Please choose one.', 'draft_saved_at.*' => DraftSaver::STALE]);
        if ($input->fails()) {
            $status = $request->input('status');

            return $back->withErrors($input->errors())->withInput(is_string($status) ? ['status' => $status] : []);
        }
        $status = $input->validated()['status'];
        $submitted = $input->validated()['draft_saved_at'];
        $actor = $request->user()->id;

        $minor = null;
        $replacedFile = null;
        try {
            $errors = DB::transaction(function () use ($unit, $status, $submitted, $actor, &$minor, &$replacedFile): array {
                $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
                if (UnitDraft::isWithheld($locked)) {
                    return ['title' => WithheldTalks::MESSAGE];
                }
                // A second press, or a unit that never had a draft, finds nothing to publish.
                if (! is_array($locked->draft)) {
                    return ['draft' => UnitPublisher::NEEDS_DRAFT];
                }
                if (UnitDraft::stamp($locked) !== ($submitted === null ? null : (int) $submitted)) {
                    return ['draft_saved_at' => DraftSaver::STALE];
                }
                $errors = UnitPublisher::check($locked, $status);
                if ($errors !== []) {
                    return $errors;
                }

                $minor = UnitPublisher::publish($locked, $status, $actor, $replacedFile);
                TeachingLog::write(TeachingLog::PUBLISHED, $actor, $locked->id, null, '1.'.$minor);

                return [];
            });
        } catch (WithheldTalkException) {
            $errors = ['title' => WithheldTalks::MESSAGE];
        }

        if ($errors !== []) {
            return $back->withErrors($errors)->withInput(['status' => $status]);
        }

        // The file that the published slides replaced goes after the commit (R3-05).
        UnitSlides::deleteFiles([$replacedFile]);

        if ($status === TeachingUnit::DRAFT) {
            return $back->with('status', 'Version 1.'.$minor.' is saved. Nothing is public.');
        }

        return $back->with('status', 'Version 1.'.$minor.' is published. Teachers see it on the unit page and in the package.');
    }

    public function offline(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $back = redirect()->to(route('admin.teaching.units.edit', $unit).'#unit-publish');
        $actor = $request->user()->id;

        try {
            $message = DB::transaction(function () use ($unit, $actor): ?string {
                $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
                if (WithheldTalks::isWithheld($locked->title)) {
                    throw new WithheldTalkException;
                }
                if ($locked->status === TeachingUnit::DRAFT) {
                    return 'The unit is offline already.';
                }
                $locked->forceFill(['status' => TeachingUnit::DRAFT]);
                // A draft with a withheld title (raw data) must not stop the unit from going offline: it is dropped.
                if (UnitDraft::isWithheld($locked)) {
                    $locked->forceFill(['draft' => null, 'draft_saved_at' => null, 'draft_saved_by' => null]);
                }
                $locked->save();
                TeachingLog::write(TeachingLog::OFFLINE, $actor, $locked->id, null, $locked->version_minor === null ? null : '1.'.$locked->version_minor);

                return null;
            });
        } catch (WithheldTalkException) {
            return $back->withErrors(['draft' => WithheldTalks::MESSAGE]);
        }

        return $back->with('status', $message ?? 'The unit is offline. Nothing is deleted.');
    }

    public function preview(TeachingUnit $unit): View
    {
        return view('admin.teaching.preview', [
            'unit' => $unit,
            'withheld' => UnitDraft::isWithheld($unit),
            'content' => UnitDraft::current($unit),
            'next' => UnitDraft::nextMinor($unit),
        ]);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /** @return array<string, mixed> */
    private function editorData(TeachingUnit $unit): array
    {
        $content = UnitDraft::current($unit);
        // The link is shown back as the plain address of the video, never as what was typed.
        $content['recording_url'] = Recording::fromStored(self::text($content['recording_provider']), self::text($content['recording_id']))?->canonicalUrl();
        $content['chapters_text'] = Chapters::format($content['chapters']);

        return [
            'unit' => $unit,
            'withheld' => UnitDraft::isWithheld($unit),
            'content' => $content,
            'stamp' => UnitDraft::stamp($unit),
            'next' => UnitDraft::nextMinor($unit),
            'permissionStamp' => UnitPermissions::fingerprint($unit),
            'slides' => UnitSlides::state($unit),
            'fromSpeaker' => MaterialsAcceptance::fromSpeaker($unit),
            'isAdmin' => Gate::allows('administer'),
            'topics' => TeachingUnit::query()->whereNotNull('topic')->where('topic', '!=', '')->distinct()->orderBy('topic')->pluck('topic'),
        ];
    }

    /**
     * The search and the list of the readings card. The search looks only at published publications,
     * as the reading lists of the Database tab do, and leaves out those already chosen.
     *
     * @return array<string, mixed>
     */
    private function readingsData(Request $request, TeachingUnit $unit): array
    {
        if (UnitDraft::isWithheld($unit)) {
            return [];
        }
        $q = self::cleanQuery($request->query('q'));
        $ids = UnitDraft::readingIds($unit);

        $found = collect();
        if ($q !== '') {
            $pattern = Like::contains($q);
            $found = Publication::published()
                ->whereNotIn('id', $ids)
                ->where(fn ($w) => $w->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("authors LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("doi LIKE ? ESCAPE '!'", [$pattern]))
                ->orderByDesc('year')->orderBy('id')->limit(10)->get(['id', 'title', 'authors', 'year', 'review']);
        }
        $known = Publication::query()->whereIn('id', $ids)->get(['id', 'title', 'authors', 'year', 'status', 'review'])->keyBy('id');

        return [
            'q' => $q,
            'found' => $found,
            'readings' => array_map(fn (int $id): array => ['id' => $id, 'publication' => $known->get($id)], $ids),
        ];
    }

    /**
     * The card "From the abstract" (R4-21): the abstract that is linked now, and the search for another one.
     *
     * @return array<string, mixed>
     */
    private function abstractData(Request $request, TeachingUnit $unit): array
    {
        if (UnitDraft::isWithheld($unit)) {
            return [];
        }
        $q = self::cleanQuery($request->query('aq'));
        $linked = $unit->conference_abstract_id === null ? null
            : ConferenceAbstract::query()->with('conference:id,name,slug,status')->find($unit->conference_abstract_id, ['id', 'conference_id', 'title', 'status']);

        return [
            'abstractQuery' => $q,
            'abstractFound' => AbstractLink::search($q),
            'abstractLinked' => $linked,
            'abstractLinkedPublic' => $linked !== null && AbstractLink::mayLink($linked),
        ];
    }

    /**
     * The "Versions" list: the current version from the unit itself, then the log lines of earlier
     * publishing, newest first. Log lines go after two years, so the list can say that older
     * versions are not listed (docs/DECISIONS.md, "Teaching archive").
     *
     * @return array<string, mixed>
     */
    private function versionsData(TeachingUnit $unit): array
    {
        if ($unit->version_minor === null || UnitDraft::isWithheld($unit)) {
            return ['versions' => null];
        }
        $lines = TeachingLog::query()
            ->where('teaching_unit_id', $unit->id)->where('action', TeachingLog::PUBLISHED)
            ->where('detail', '!=', '1.'.$unit->version_minor)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(21)->get(['id', 'detail', 'created_at']);
        $hasFirst = $unit->version_minor === 0 || TeachingLog::query()
            ->where('teaching_unit_id', $unit->id)->where('action', TeachingLog::PUBLISHED)->where('detail', '1.0')->exists();

        return ['versions' => ['older' => $lines->take(20), 'notAllListed' => $lines->count() > 20 || ! $hasFirst]];
    }
}
