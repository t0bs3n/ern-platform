<?php

namespace App\Http\Controllers;

use App\Members\NewArticles;
use App\Members\PressHeadlines;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** "Press" in the member area (R6-05). The routes carry the gate `use-member-area`. */
class MemberPressController extends Controller
{
    public function index(Request $request): View
    {
        $sources = PressHeadlines::sources();
        $sourceId = PressHeadlines::filter($request->query('source'), $sources);

        return view('members.press', [
            'sources' => $sources,
            'sourceId' => $sourceId,
            'lastCollected' => PressHeadlines::lastCollected(),
            'pressCount' => PressHeadlines::count(),
            'newArticlesCount' => NewArticles::count(),
            'items' => PressHeadlines::query($sourceId)->simplePaginate(PressHeadlines::PER_PAGE)->withQueryString(),
        ]);
    }
}
