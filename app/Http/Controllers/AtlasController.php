<?php

namespace App\Http\Controllers;

use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use App\Atlas\Countries;
use App\Atlas\PublicWorks;
use App\Models\Publication;
use Illuminate\View\View;

/** The atlas of esports research (R9-18). The page works without scripts; the drawings come from the generated files. */
class AtlasController extends Controller
{
    public function index(): View
    {
        $abstracts = PublicWorks::abstracts()->count();
        $publications = PublicWorks::publications()->count();
        $reviewed = PublicWorks::publications()->where('review', Publication::REVIEWED)->count();
        $build = BuildStatus::current();
        $works = $abstracts + $publications;
        $share = fn (int $some): int => $works > 0 ? (int) round($some / $works * 100) : 0;

        return view('atlas.index', [
            'works' => $works,
            'abstracts' => $abstracts,
            'reviewed' => $abstracts + $reviewed,
            'topics' => PublicWorks::rows('work_topics')->groupBy('topic')->selectRaw('topic, count(*) as n')->pluck('n', 'topic'),
            'countries' => PublicWorks::rows('work_countries')->groupBy('country')->selectRaw('country, count(*) as n')->pluck('n', 'country')
                ->filter(fn ($works, string $code) => Countries::exists($code))->sortKeysUsing(fn (string $a, string $b) => Countries::label($a) <=> Countries::label($b)),
            'withTopic' => $share(PublicWorks::rows('work_topics')->select('work_type', 'work_id')->distinct()->get()->count()),
            'withMethod' => $share(PublicWorks::publications()->whereNotNull('method')->count() + PublicWorks::abstracts()->whereNotNull('method')->count()),
            'withCountry' => $share(PublicWorks::rows('work_countries')->select('work_type', 'work_id')->distinct()->get()->count()),
            'build' => $build,
            // For the progress bar: the browser counts what arrives unpacked. Zero when the folder went away just now.
            'size' => $build !== null ? (int) @filesize(AtlasFiles::path($build, 'works.json')) : 0,
        ]);
    }
}
