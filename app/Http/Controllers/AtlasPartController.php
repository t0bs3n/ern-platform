<?php

namespace App\Http\Controllers;

use App\Atlas\Countries;
use App\Atlas\GapTable;
use App\Atlas\Topics;
use App\Atlas\WorkPart;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The atlas as plain pages (R9-22): one for each topic, theme and country, and the tables of the gaps. No scripts are needed. */
class AtlasPartController extends Controller
{
    public function topic(string $key): View
    {
        abort_unless(Topics::exists($key), 404);

        return $this->part('topic', $key, (string) Topics::label($key), Topics::about($key), 'topic-'.$key);
    }

    public function theme(string $key): View|RedirectResponse
    {
        if (! Topics::themeExists($key)) {
            $today = Topics::themeByEarlierKey($key);
            abort_if($today === null, 404);

            return redirect()->route('atlas.theme', $today, 301);
        }

        return $this->part('theme', $key, (string) Topics::themeLabel($key), null, 'theme-'.$key);
    }

    public function country(string $code): View
    {
        $key = strtoupper($code);
        abort_unless(Countries::exists($key), 404);

        return $this->part('country', $key, (string) Countries::label($key), null, 'country-'.$code);
    }

    public function gaps(Request $request): View
    {
        $by = $request->query('by');

        return view('atlas.gaps', ['table' => GapTable::by(is_string($by) && isset(GapTable::BY[$by]) ? $by : 'method')]);
    }

    private function part(string $kind, string $key, string $name, ?string $about, string $drawing): View
    {
        $part = new WorkPart($kind, $key);
        $numbers = $part->numbers();
        // A topic always has its page, because the list of the topics is fixed.
        abort_if($numbers['works'] === 0 && $kind !== 'topic', 404);
        $works = $part->paged($numbers['works']);

        return view('atlas.part', [
            'kind' => $kind, 'key' => $key, 'name' => $name, 'about' => $about, 'drawing' => $drawing, 'numbers' => $numbers, 'recent' => WorkPart::recent(),
            'topics' => $kind === 'topic' ? [] : $part->count('topic'),
            'themes' => $part->count('theme'),
            'methods' => $part->methods(),
            'countries' => $part->count('country'),
            'people' => $part->people(),
            'works' => $works,
        ]);
    }
}
