<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Deleting an abstract (R4-04). Admins only, with the fresh password check (both on the routes; the gate comes
 * first, so a conference team member gets 403 and never sees the password page). A row with a withheld title can be
 * deleted too. The program slot and the agenda rows go by their foreign keys (R4-12). The log keeps the id only.
 */
class ConferenceAbstractDeleteController extends Controller
{
    public function confirm(Conference $conference, ConferenceAbstract $abstract): View
    {
        return view('admin.conference.abstracts.delete', ['conference' => $conference, 'abstract' => $abstract]);
    }

    public function destroy(Request $request, Conference $conference, ConferenceAbstract $abstract): RedirectResponse
    {
        $id = $abstract->id;
        $actor = $request->user()->id;

        DB::transaction(function () use ($conference, $id, $actor): void {
            $locked = $conference->abstracts()->whereKey($id)->lockForUpdate()->first();
            if ($locked === null) {
                return;
            }
            $locked->delete();
            ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::DELETED, $actor, $id);
        });

        return redirect()->route('admin.conference.abstracts.index', $conference)->with('status', 'The abstract is deleted.');
    }
}
