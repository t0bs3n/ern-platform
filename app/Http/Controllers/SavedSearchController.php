<?php

namespace App\Http\Controllers;

use App\Database\SavedSearches;
use App\Search\PublicationQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
        $query = PublicationQuery::fromArray($request->only(['q', 'type', 'topic', 'years', 'oa', 'author', 'lang']), member: false);

        $message = $query->isEmpty()
            ? 'Choose a word or a filter first, then save the search.'
            : match ($searches->add($request->user(), $query)) {
                'added' => 'Search saved in your library.',
                'already' => 'This search is already in your library.',
                'full' => 'Your library is full at '.SavedSearches::LIMIT.' searches. Remove one to save another.',
            };

        return redirect()->to($this->previousOnThisSite(route('database.index', $query->toParams())).'#save-search')
            ->with('status', $message)->with('search_status', true);
    }

    public function destroy(Request $request, string $search): RedirectResponse
    {
        // Looked up through the member's own rows: another member's id is a plain 404.
        $request->user()->savedSearches()->findOrFail($search)->delete();

        return redirect()->to(route('saved').'#searches')->with('searches_status', 'Search removed from your library.');
    }
}
