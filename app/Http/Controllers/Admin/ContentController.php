<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\News;
use App\Models\Notice;
use App\Models\Page;
use App\Models\PressSource;
use Illuminate\View\View;

/** The Content tab: news and pages (R1-01). Routes carry can:edit-content. */
class ContentController extends Controller
{
    public function index(): View
    {
        return view('admin.content.index', [
            // Only the columns the lists show: no long texts are loaded.
            'news' => News::select(['id', 'title', 'slug', 'status', 'published_at', 'category'])->orderByDesc('published_at')->orderByDesc('id')->get(),
            'pages' => Page::select(['id', 'title', 'slug', 'updated_at'])->orderBy('title')->get(),
            'notices' => Notice::select(['id', 'kind', 'title', 'status', 'published_at'])->orderByDesc('id')->get(),
            'events' => Event::select(['id', 'title', 'kind', 'date'])->orderByDesc('date')->get(),
            'pressSources' => PressSource::select(['id', 'name', 'status'])->orderBy('name')->orderBy('id')->get(),
        ]);
    }
}
