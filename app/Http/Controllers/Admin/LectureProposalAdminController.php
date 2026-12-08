<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProposal;
use App\Teaching\ProgramDates;
use App\Teaching\ProposalContact;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalNews;
use App\Teaching\ProposalOwners;
use App\Teaching\ProposalRefused;
use App\Teaching\ProposalStatus;
use App\Teaching\ProposalWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * The proposals in the Teaching tab (R3-17): the list, one proposal, the eight steps, the outcomes, the ERN owner
 * and the internal notes. Every route sits behind `can:manage-teaching`. The rules are in ProposalWorkflow; this
 * class reads the form, calls it and answers with a redirect to the proposal's own address, never back().
 */
class LectureProposalAdminController extends Controller
{
    public function index(): View
    {
        // Open proposals first, then newest first. Fixed SQL, no input.
        $proposals = LectureProposal::query()
            ->orderByRaw('CASE WHEN outcome IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['id', 'name', 'level', 'title', 'step', 'outcome']);

        return view('admin.teaching.proposals', ['proposals' => $proposals]);
    }

    public function show(LectureProposal $proposal): View
    {
        $proposal->load(['series', 'owner', 'feedback', 'seriesLecture.series']);
        $lecture = $proposal->seriesLecture;
        $now = now();
        $scheduled = (int) $proposal->step >= 3 && $proposal->outcome === null;
        $owners = ProposalOwners::query()->get(['id', 'first_name', 'last_name'])->pluck('full_name', 'id')->all();
        $ownerGone = $proposal->owner_id !== null && ! array_key_exists((int) $proposal->owner_id, $owners);

        return view('admin.teaching.proposal', [
            'proposal' => $proposal,
            'owners' => $owners,
            'ownerGone' => $ownerGone,
            'ownerName' => $ownerGone ? $proposal->owner?->full_name : null,
            'notesHash' => ProposalWorkflow::notesHash($proposal->internal_notes),
            'contactHash' => ProposalContact::contactHash($proposal->name, $proposal->email),
            'canDelete' => ProposalDeleter::canDelete($proposal),
            'allowed' => ProposalWorkflow::allowedOutcomes((int) $proposal->step),
            'lecture' => $lecture,
            'lectureStarted' => $lecture?->hasStarted($now) ?? false,
            'dateOptions' => $scheduled ? ProgramDates::options($lecture?->id, $proposal->id, $now) : collect(),
        ]);
    }

    public function next(Request $request, LectureProposal $proposal): RedirectResponse
    {
        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal): array {
            ['step' => $step, 'dated' => $dated] = ProposalWorkflow::next($proposal->id, $seen[0], $seen[1], $request->user()->id);
            $kind = ProposalNews::forStep($step - 1, $step);
            $program = $step === 3 ? ($dated ? ProgramDates::SCHEDULED : ProgramDates::NO_FREE_DATE) : '';

            return ['Moved to: '.LectureProposal::STEPS[$step].'.'.$program, $kind === null || ProposalNews::send($proposal->id, $kind)];
        });
    }

    public function back(Request $request, LectureProposal $proposal): RedirectResponse
    {
        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal): string {
            ['step' => $step, 'freed' => $freed] = ProposalWorkflow::back($proposal->id, $seen[0], $seen[1], $request->user()->id);

            return 'Moved back to: '.LectureProposal::STEPS[$step].'.'.($freed ? ProgramDates::FREED : '');
        });
    }

    public function outcome(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $input = Validator::make($request->all(), ['outcome' => ['required', 'string', 'in:'.implode(',', LectureProposal::OUTCOMES)]], ['outcome.*' => 'Please choose one.']);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withErrors($input);
        }

        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal, $input): array {
            ['outcome' => $outcome, 'freed' => $freed, 'cleared' => $cleared] = ProposalWorkflow::setOutcome($proposal->id, $seen[0], $seen[1], (string) $input->validated()['outcome'], $request->user()->id);

            $kind = ProposalNews::forOutcome($outcome);
            $program = $cleared ? ProgramDates::FREED_AND_PUBLIC : ($freed ? ProgramDates::FREED : '');

            return ['Outcome set: '.ProposalStatus::OUTCOME_LABELS[$outcome].'. The speaker sees it in “My lectures”.'.$program, $kind === null || ProposalNews::send($proposal->id, $kind)];
        });
    }

    /** The date of the draft program (R3-21). An empty `lecture_id` is "No date". Everything else is checked under the lock. */
    public function date(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'lecture_id' => ['nullable', 'integer', 'min:1'],
            'at_lecture' => ['nullable', 'integer', 'min:1'],
        ], ['lecture_id.*' => ProgramDates::BAD, 'at_lecture.*' => ProposalWorkflow::STALE]);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withErrors($input);
        }
        $values = $input->validated();
        $lectureId = ($values['lecture_id'] ?? null) === null ? null : (int) $values['lecture_id'];
        $seenLecture = ($values['at_lecture'] ?? null) === null ? null : (int) $values['at_lecture'];

        return $this->change($request, $proposal, fn (array $seen): string => ProgramDates::change($proposal->id, $seen[0], $seen[1], $lectureId, $seenLecture, $request->user()->id, now()));
    }

    public function reopen(Request $request, LectureProposal $proposal): RedirectResponse
    {
        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal): string {
            ProposalWorkflow::reopen($proposal->id, $seen[0], $seen[1], $request->user()->id);

            return 'The proposal is open again.';
        });
    }

    /** Feedback for the speaker (R3-19): stored, then one news e-mail. The text itself is never mailed. */
    public function feedback(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $text = $request->input('feedback');
        if (is_string($text)) {
            $request->merge(['feedback' => str_replace(["\r\n", "\r"], "\n", $text)]);
        }
        $input = Validator::make($request->all(), ['feedback' => ['required', 'string', 'max:3000']], [
            'feedback.max' => 'This is too long. At most 3,000 characters.',
            'feedback.*' => 'Write the feedback first.',
        ]);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withInput($request->only('feedback'))->withErrors($input);
        }

        $stored = ProposalWorkflow::addFeedback($proposal->id, (string) $input->validated()['feedback'], $request->user()->id);
        $mailed = ! $stored || ProposalNews::send($proposal->id, 'feedback');

        return $this->toProposal($proposal)
            ->with('status', 'Feedback recorded. The speaker reads it in “My lectures”. Internal notes are never sent.')
            ->with('mail_failed', ! $mailed);
    }

    public function owner(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $input = Validator::make($request->all(), ['owner_id' => ['nullable', 'integer', 'min:1']], ['owner_id.*' => 'Choose a person from the lecture team.']);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withErrors($input);
        }
        $ownerId = $input->validated()['owner_id'] ?? null;

        try {
            ProposalWorkflow::setOwner($proposal->id, $ownerId === null ? null : (int) $ownerId, $request->user()->id);
        } catch (ProposalRefused $e) {
            return $this->toProposal($proposal)->withErrors([$e->field => $e->getMessage()]);
        }

        return $this->toProposal($proposal)->with('status', 'The ERN owner is saved.');
    }

    public function notes(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'notes_hash' => ['required', 'string', 'size:64'],
        ], ['internal_notes.*' => 'This is too long.', 'notes_hash.*' => ProposalWorkflow::STALE]);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withInput($request->only('internal_notes'))->withErrors($input);
        }
        $values = $input->validated();

        try {
            ProposalWorkflow::saveNotes($proposal->id, $values['internal_notes'] ?? null, $values['notes_hash'], $request->user()->id);
        } catch (ProposalRefused $e) {
            return $this->toProposal($proposal)->withInput($request->only('internal_notes'))->withErrors([$e->field => $e->getMessage()]);
        }

        return $this->toProposal($proposal)->with('status', 'The notes are saved.');
    }

    /**
     * Runs one state change. The hidden `at_step` and `at_outcome` say what the page showed; anything else (a list, a
     * missing value) gets the same answer as a stale page.
     *
     * @param  callable(array{0: mixed, 1: mixed}): (string|array{0: string, 1: bool})  $change  The message of success, or the
     *                                                                                           message and whether the news e-mail (if any) went out.
     */
    private function change(Request $request, LectureProposal $proposal, callable $change): RedirectResponse
    {
        $seen = Validator::make($request->all(), [
            'at_step' => ['required', 'integer', 'between:0,7'],
            'at_outcome' => ['nullable', 'string', 'in:'.implode(',', LectureProposal::OUTCOMES)],
        ]);
        if ($seen->fails()) {
            return $this->toProposal($proposal)->withErrors(['proposal' => ProposalWorkflow::STALE]);
        }
        $values = $seen->validated();

        try {
            $result = $change([(string) $values['at_step'], $values['at_outcome'] ?? null]);
        } catch (ProposalRefused $e) {
            return $this->toProposal($proposal)->withErrors([$e->field => $e->getMessage()]);
        }

        [$message, $mailed] = is_array($result) ? $result : [$result, true];

        return $this->toProposal($proposal)->with('status', $message)->with('mail_failed', ! $mailed);
    }

    /** The fixed address of one proposal. Every answer of an action goes here. */
    private function toProposal(LectureProposal $proposal): RedirectResponse
    {
        return redirect()->route('admin.teaching.proposals.show', $proposal);
    }
}
