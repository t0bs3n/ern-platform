<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Teaching\UnitSlides;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Deleting a teaching unit (R3-05). Admins only, with the fresh password check (both on the routes; the
 * gate comes first). The row, its readings and its speaker line go in one transaction, the files after it.
 * A unit with a withheld title may be deleted too. The log keeps the id only.
 */
class TeachingUnitDeleteController extends Controller
{
    public function confirm(TeachingUnit $unit): View
    {
        return view('admin.teaching.delete', ['unit' => $unit]);
    }

    public function destroy(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $id = $unit->id;
        $actor = $request->user()->id;

        $slides = [];
        DB::transaction(function () use ($id, $actor, &$slides): void {
            // The proposal first, then the unit: the order of "Accept the changes".
            $proposalId = TeachingUnit::query()->whereKey($id)->value('lecture_proposal_id');
            $proposal = $proposalId === null ? null : LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->first();
            $locked = TeachingUnit::query()->whereKey($id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            // What the team accepted went into this unit and goes with it: a new unit can take the materials again (R3-35).
            if ($proposal !== null && $proposal->materials_accepted_at !== null && (int) $locked->lecture_proposal_id === (int) $proposal->id) {
                // The time stays as the last activity: the clock of ProposalRetention must not jump back.
                $last = max($proposal->materials_accepted_at, $proposal->step_changed_at ?? $proposal->materials_accepted_at);
                $proposal->forceFill(['materials_accepted_at' => null, 'step_changed_at' => $last])->save();
            }
            $slides = UnitSlides::paths($locked);
            $locked->publications()->detach();
            $locked->delete();
            TeachingLog::write(TeachingLog::UNIT_DELETED, $actor, $id);
        });

        // After the commit, so that no file goes for a deletion that was rolled back.
        UnitSlides::deleteOwn($id, $slides);

        return redirect()->route('admin.teaching.library')->with('status', 'The teaching unit is deleted.');
    }
}
