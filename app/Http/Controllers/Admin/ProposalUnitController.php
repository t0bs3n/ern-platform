<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProposal;
use App\Models\TeachingUnit;
use App\Teaching\MaterialsAcceptance;
use App\Teaching\ProposalRefused;
use App\Teaching\UnitFromProposal;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * From proposal to teaching unit (R3-24): "Create the teaching unit" and "Accept the changes". The routes sit behind
 * `can:manage-teaching` (the lecture team and admins). The rules live in UnitFromProposal and MaterialsAcceptance;
 * every decision is made on the locked rows there. The answers are redirects to fixed addresses, never back().
 */
class ProposalUnitController extends Controller
{
    public function store(Request $request, LectureProposal $proposal): RedirectResponse
    {
        try {
            $unit = UnitFromProposal::create($proposal->id, $request->user()->id);
        } catch (ProposalRefused $e) {
            return $this->toLibrary()->withErrors([$e->field => $e->getMessage()]);
        } catch (WithheldTalkException) {
            return $this->toLibrary()->withErrors(['unit' => WithheldTalks::MESSAGE]);
        }

        return redirect()->route('admin.teaching.units.edit', $unit)->with('status', UnitFromProposal::CREATED);
    }

    public function accept(Request $request, TeachingUnit $unit): RedirectResponse
    {
        // A missing, listed or text value is not a time: it gives the stale message in the rules.
        $seen = $request->input('sent_at');

        try {
            MaterialsAcceptance::accept($unit->id, is_scalar($seen) ? $seen : null, $request->user()->id);
        } catch (ProposalRefused $e) {
            return $this->toLibrary()->withErrors([$e->field => $e->getMessage()]);
        }

        return redirect()->to(route('admin.teaching.units.edit', $unit).'#from-speaker')->with('status', MaterialsAcceptance::ACCEPTED);
    }

    private function toLibrary(): RedirectResponse
    {
        return redirect()->route('admin.teaching.library');
    }
}
