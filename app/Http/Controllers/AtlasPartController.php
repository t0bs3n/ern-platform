<?php

namespace App\Http\Controllers;

use App\Atlas\Countries;
use App\Atlas\GapTable;
use App\Atlas\PublicWorks;
use App\Atlas\Topics;
use App\Atlas\WorkPart;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

/** The atlas as plain pages (R9-22): one for each topic, theme and country, and the tables of the gaps. No scripts are needed. */
class AtlasPartController extends Controller
{
    private const PAGE = 50;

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
        $page = LengthAwarePaginator::resolveCurrentPage();
        abort_if($page > max(1, (int) ceil($numbers['works'] / self::PAGE)), 404);

        return view('atlas.part', [
            'kind' => $kind, 'key' => $key, 'name' => $name, 'about' => $about, 'drawing' => $drawing, 'numbers' => $numbers, 'recent' => WorkPart::recent(),
            'topics' => $kind === 'topic' ? [] : $part->count('topic'),
            'themes' => $part->count('theme'),
            'methods' => $part->methods(),
            'countries' => $part->count('country'),
            'people' => $part->people(),
            'works' => new LengthAwarePaginator($this->works($part, $page), $numbers['works'], self::PAGE, $page, ['path' => LengthAwarePaginator::resolveCurrentPath()]),
        ]);
    }

    /** @return list<Model> Publications and abstracts, most cited first. */
    private function works(WorkPart $part, int $page): array
    {
        $rows = $part->byCitations()->forPage($page, self::PAGE)->get();
        $ids = fn (string $type) => $rows->where('work_type', $type)->pluck('work_id');
        $found = [
            'publication' => PublicWorks::publications()->whereKey($ids('publication'))->get()->keyBy('id'),
            'abstract' => $ids('abstract')->isEmpty() ? collect() : PublicWorks::abstracts()->whereKey($ids('abstract'))->with('conference')->get()->keyBy('id'),
        ];

        // Something may have been hidden a moment ago.
        return $rows->map(fn ($row) => $found[$row->work_type][$row->work_id] ?? null)->filter()->values()->all();
    }
}
