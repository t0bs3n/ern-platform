<?php

namespace App\Http\Controllers;

use App\Members\NewArticles;
use App\Members\PressHeadlines;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** "New articles" in the member area (R6-01). The routes carry the gate `use-member-area`. */
class MemberArticlesController extends Controller
{
    public function index(Request $request): View
    {
        return view('members.articles', [
            'since' => NewArticles::since(),
            'newArticlesCount' => NewArticles::count(),
            'pressCount' => PressHeadlines::count(),
            'articles' => NewArticles::query()->simplePaginate(NewArticles::PER_PAGE)->withQueryString(),
        ]);
    }
}
