<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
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

        DB::transaction(function () use ($id, $actor): void {
            $locked = TeachingUnit::query()->whereKey($id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $locked->publications()->detach();
            $locked->delete();
            TeachingLog::write(TeachingLog::UNIT_DELETED, $actor, $id);
        });

        // After the commit, so that no file goes for a deletion that was rolled back.
        UnitSlides::deleteFolder($id);

        return redirect()->route('admin.teaching.library')->with('status', 'The teaching unit is deleted.');
    }
}
