<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProposal;
use App\Teaching\ProposalDeleter;
use App\Teaching\ProposalRefused;
use App\Teaching\ProposalWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Deleting a spam proposal (R3-18). The lecture team and admins, with the fresh password check (both on the routes;
 * the gate of the group comes first, so a wrong role gets 403 and never the password page). The rules are in ProposalDeleter.
 */
class ProposalDeleteController extends Controller
{
    public function confirm(LectureProposal $proposal): View|RedirectResponse
    {
        if (! ProposalDeleter::canDelete($proposal)) {
            return redirect()->route('admin.teaching.proposals.show', $proposal)->withErrors(['proposal' => ProposalDeleter::NOT_ALLOWED]);
        }

        return view('admin.teaching.proposal-delete', [
            'proposal' => $proposal,
            'hasLinks' => ProposalDeleter::hasLinks($proposal),
        ]);
    }

    public function destroy(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $seen = Validator::make($request->all(), [
            'at_step' => ['required', 'integer', 'between:0,7'],
            'at_outcome' => ['nullable', 'string', 'in:'.implode(',', LectureProposal::OUTCOMES)],
        ]);
        if ($seen->fails()) {
            return redirect()->route('admin.teaching.proposals.show', $proposal)->withErrors(['proposal' => ProposalWorkflow::STALE]);
        }
        $values = $seen->validated();

        try {
            ProposalDeleter::delete($proposal->id, (string) $values['at_step'], $values['at_outcome'] ?? null, $request->user()->id);
        } catch (ProposalRefused $e) {
            return redirect()->route('admin.teaching.proposals.show', $proposal)->withErrors([$e->field => $e->getMessage()]);
        }

        return redirect()->route('admin.teaching.proposals')->with('status', 'The proposal is deleted.');
    }
}
