<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeachingUnitCreateRequest;
use App\Http\Requests\Admin\TeachingUnitDraftRequest;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Teaching\UnitDraft;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The teaching library in the Teaching tab (R3-02): the list, "New teaching unit", the editor with
 * its drafts, and the preview. Every route sits behind `can:manage-teaching` (the lecture team and
 * admins). Saving a draft never touches the published columns.
 */
class TeachingUnitAdminController extends Controller
{
    private const STALE = 'Someone else saved this draft in the meantime. Reload the page.';

    public function library(): View
    {
        // Never the draft or the transcript: the page stays small however long they grow.
        $units = TeachingUnit::query()
            ->select(['id', 'title', 'status', 'version_minor', 'permission_recording', 'recording_id', 'recording_minutes', 'draft_saved_at'])
            ->orderBy('title')->orderBy('id')
            ->paginate(50);

        return view('admin.teaching.library', ['units' => $units]);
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

    public function edit(TeachingUnit $unit): View
    {
        return view('admin.teaching.edit', $this->editorData($unit));
    }

    public function update(TeachingUnitDraftRequest $request, TeachingUnit $unit): RedirectResponse
    {
        $validated = $request->validated();
        $submitted = $validated['draft_saved_at'] ?? null;

        try {
            $saved = DB::transaction(function () use ($request, $unit, $validated, $submitted): bool {
                $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
                if (UnitDraft::isWithheld($locked)) {
                    throw new WithheldTalkException;
                }
                // A form loaded before someone else saved is refused, so nobody's work is overwritten.
                if (UnitDraft::stamp($locked) !== ($submitted === null ? null : (int) $submitted)) {
                    return false;
                }

                // Strictly later than the stored time, so a form loaded in the same second still counts as old.
                $now = now();
                if ($locked->draft_saved_at !== null && $now->getTimestamp() <= $locked->draft_saved_at->getTimestamp()) {
                    $now = $locked->draft_saved_at->copy()->addSecond();
                }

                $locked->forceFill([
                    'draft' => UnitDraft::merge($locked, $validated),
                    'draft_saved_at' => $now,
                    'draft_saved_by' => $request->user()->id,
                ])->save();
                TeachingLog::write(TeachingLog::DRAFT_SAVED, $request->user()->id, $locked->id);

                return true;
            });
        } catch (WithheldTalkException) {
            return back()->withInput()->withErrors(['title' => WithheldTalks::MESSAGE]);
        }

        if (! $saved) {
            return back()->withInput()->withErrors(['draft_saved_at' => self::STALE]);
        }

        return redirect()->route('admin.teaching.units.edit', $unit)->with('status', 'Draft saved. Nothing is public until you publish.');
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

    /** @return array<string, mixed> */
    private function editorData(TeachingUnit $unit): array
    {
        return [
            'unit' => $unit,
            'withheld' => UnitDraft::isWithheld($unit),
            'content' => UnitDraft::current($unit),
            'stamp' => UnitDraft::stamp($unit),
            'next' => UnitDraft::nextMinor($unit),
            'topics' => TeachingUnit::query()->whereNotNull('topic')->where('topic', '!=', '')->distinct()->orderBy('topic')->pluck('topic'),
        ];
    }
}
