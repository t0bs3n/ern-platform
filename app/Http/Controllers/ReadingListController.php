<?php

namespace App\Http\Controllers;

use App\Models\ReadingList;
use App\Search\PublicationQuery;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The reading lists of the database, for every reader (R2-07). */
class ReadingListController extends Controller
{
    public function index(): View
    {
        $lists = ReadingList::published()->orderBy('position')->orderBy('name')
            ->withCount(['publications as entries_count' => fn ($q) => $q->published()])->get();

        return view('database.lists', ['lists' => $lists]);
    }

    public function show(Request $request, string $slug): View
    {
        $list = ReadingList::where('slug', $slug)->firstOrFail();
        abort_unless($list->isPublished(), 404);

        return view('database.list', [
            'list' => $list,
            'entries' => $list->entries()->load('workTopics'),
            'member' => (bool) $request->user()?->can('use-member-area'),
            'newSince' => now()->subDays(PublicationQuery::NEW_DAYS),
        ]);
    }
}
