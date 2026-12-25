<?php

namespace App\Http\Controllers;

use App\Database\SavedSearches;
use App\Models\SavedSearch;
use App\Search\PublicationQuery;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * A member's saved searches (R2-12). The search words reveal what a person reads, so nothing here
 * is logged, nothing is validated into the session (no old input), and the words travel in the body.
 */
class SavedSearchController extends Controller
{
    public function store(Request $request, SavedSearches $searches): RedirectResponse
    {
        // No $request->validate(): the query drops anything unknown or too long, and a refused
        // validation would flash the words into the session as old input.
        $query = PublicationQuery::fromArray($request->only(['q', 'type', 'topic', 'years', 'oa', 'author', 'lang', 'theme', 'reviewed']), member: false);

        $message = $query->isEmpty()
            ? 'Choose a word or a filter first, then save the search.'
            : match ($searches->add($request->user(), $query)) {
                'added' => 'Search saved in your library. You get an e-mail when new entries match.',
                'already' => 'This search is already in your library.',
                'full' => 'Your library is full at '.SavedSearches::LIMIT.' searches. Remove one to save another.',
            };

        return redirect()->to($this->previousOnThisSite(route('database.index', $query->toParams())).'#save-search')
            ->with('status', $message)->with('search_status', true);
    }

    public function destroy(Request $request, string $search, SavedSearches $searches): RedirectResponse
    {
        // Looked up through the member's own rows: another member's id is a plain 404.
        abort_unless($searches->remove($request->user(), (int) $search), 404);

        return redirect()->to(route('saved').'#searches')->with('searches_status', 'Search removed from your library.');
    }

    /** How often a member wants an e-mail about this search (R6-06). The word is read without old input, nothing is logged. */
    public function emails(Request $request, string $search, SavedSearches $searches): RedirectResponse
    {
        // The row first: another member's id, an unknown and a removed one answer the same 404, whatever the value is.
        abort_unless($request->user()->savedSearches()->whereKey($search)->exists(), 404);

        $back = route('saved').'#emails-'.$search;
        $check = Validator::make($request->only('emails'), ['emails' => ['required', 'string', Rule::in(array_keys(SavedSearch::FREQUENCIES))]]);
        if ($check->fails()) {
            return redirect()->to($back)->withErrors(['emails' => 'Choose "Every week", "Every month" or "No e-mail".'], 'emails-'.$search);
        }

        $frequency = Input::text($request->input('emails'));
        abort_if($searches->setFrequency($request->user(), (int) $search, $frequency) === null, 404);

        return redirect()->to($back)->with('searches_status', 'Saved: '.lcfirst(SavedSearch::FREQUENCIES[$frequency]).'.');
    }
}
