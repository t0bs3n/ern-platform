<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProposal;
use App\Teaching\ProposalContact;
use App\Teaching\ProposalDeleter;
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
        $proposal->load(['series', 'owner']);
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
        ]);
    }

    public function next(Request $request, LectureProposal $proposal): RedirectResponse
    {
        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal): string {
            $step = ProposalWorkflow::next($proposal->id, $seen[0], $seen[1], $request->user()->id);

            return 'Moved to: '.LectureProposal::STEPS[$step].'.';
        });
    }

    public function back(Request $request, LectureProposal $proposal): RedirectResponse
    {
        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal): string {
            $step = ProposalWorkflow::back($proposal->id, $seen[0], $seen[1], $request->user()->id);

            return 'Moved back to: '.LectureProposal::STEPS[$step].'.';
        });
    }

    public function outcome(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $input = Validator::make($request->all(), ['outcome' => ['required', 'string', 'in:'.implode(',', LectureProposal::OUTCOMES)]], ['outcome.*' => 'Please choose one.']);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withErrors($input);
        }

        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal, $input): string {
            $outcome = ProposalWorkflow::setOutcome($proposal->id, $seen[0], $seen[1], (string) $input->validated()['outcome'], $request->user()->id);

            return 'Outcome set: '.ProposalStatus::OUTCOME_LABELS[$outcome].'. The speaker sees it in “My lectures”.';
        });
    }

    public function reopen(Request $request, LectureProposal $proposal): RedirectResponse
    {
        return $this->change($request, $proposal, function (array $seen) use ($request, $proposal): string {
            ProposalWorkflow::reopen($proposal->id, $seen[0], $seen[1], $request->user()->id);

            return 'The proposal is open again.';
        });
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
     * @param  callable(array{0: mixed, 1: mixed}): string  $change  Returns the message of success.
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
            $message = $change([(string) $values['at_step'], $values['at_outcome'] ?? null]);
        } catch (ProposalRefused $e) {
            return $this->toProposal($proposal)->withErrors([$e->field => $e->getMessage()]);
        }

        return $this->toProposal($proposal)->with('status', $message);
    }

    /** The fixed address of one proposal. Every answer of an action goes here. */
    private function toProposal(LectureProposal $proposal): RedirectResponse
    {
        return redirect()->route('admin.teaching.proposals.show', $proposal);
    }
}
