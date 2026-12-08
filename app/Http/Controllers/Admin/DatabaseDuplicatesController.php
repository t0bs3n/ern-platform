<?php

namespace App\Http\Controllers\Admin;

use App\Database\DuplicateFinder;
use App\Database\PublicationMerger;
use App\Http\Controllers\Controller;
use App\Models\Publication;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Merging duplicates (R2-20): the list of possible pairs, the comparison, the confirmation and the
 * merge. Every route sits behind `can:manage-database`; the confirmation and the merge also ask for
 * the password. The rules live in App\Database\PublicationMerger.
 */
class DatabaseDuplicatesController extends Controller
{
    public function index(DuplicateFinder $finder): View
    {
        return view('admin.database.duplicates', ['pairs' => $finder->pairs()]);
    }

    public function compare(Publication $first, Publication $second, PublicationMerger $merger): View
    {
        $stats = fn (Publication $p) => ['saved' => $merger->savedBy($p), 'lists' => $merger->inLists($p)];

        return view('admin.database.duplicates-compare', [
            'first' => $first, 'second' => $second,
            'firstStats' => $stats($first), 'secondStats' => $stats($second),
            'refusal' => $merger->refusal($first, $second) ?? $merger->refusal($second, $first),
        ]);
    }

    public function confirm(Publication $duplicate, Publication $kept, PublicationMerger $merger): View|RedirectResponse
    {
        $refusal = $merger->refusal($duplicate, $kept);
        if ($refusal !== null) {
            return $this->back($refusal);
        }

        return view('admin.database.duplicates-confirm', ['duplicate' => $duplicate, 'kept' => $kept, 'preview' => $merger->preview($duplicate, $kept)]);
    }

    public function merge(Request $request, Publication $duplicate, Publication $kept, PublicationMerger $merger): RedirectResponse
    {
        return $this->back($merger->merge($duplicate->id, $kept->id, $request->user()) ?? PublicationMerger::DONE_MESSAGE);
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('admin.database.duplicates')->with('status', $message);
    }
}
