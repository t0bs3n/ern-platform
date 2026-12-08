<?php

namespace App\Http\Controllers;

use App\Models\TeachingUnit;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The teaching library for every visitor (R3-06). Every read starts from `TeachingUnit::public()`, and only the
 * columns the cards need are loaded: a draft or a transcript can never reach the page. Filters run in PHP on
 * that small list. Nothing is cached, so a withdrawn permission acts on the next request.
 */
class TeachingController extends Controller
{
    public const LEVEL_FILTERS = ['Bachelor', 'Master'];

    public function index(Request $request): View
    {
        $units = TeachingUnit::public()
            ->orderByDesc('published_at')->orderBy('title')->orderBy('id')
            ->get(['id', 'slug', 'title', 'speaker_line', 'topic', 'level', 'status', 'recording_minutes']);

        $topics = $units->pluck('topic')->filter(fn ($t) => is_string($t) && $t !== '')->unique()->sort()->values()->all();

        $topic = $request->query('topic');
        $topic = is_string($topic) && in_array($topic, $topics, true) ? $topic : '';
        $level = $request->query('level');
        $level = is_string($level) && in_array($level, self::LEVEL_FILTERS, true) ? $level : '';
        $ready = $request->query('ready') === '1';

        $shown = $units->filter(fn (TeachingUnit $u) => ($topic === '' || $u->topic === $topic)
            && ($level === '' || str_contains((string) $u->level, $level))
            && (! $ready || $u->status === TeachingUnit::READY))->values();

        return view('teaching.index', [
            'units' => $shown,
            'anyUnit' => $units->isNotEmpty(),
            'topics' => $topics,
            'topic' => $topic,
            'level' => $level,
            'ready' => $ready,
        ]);
    }

    /**
     * The course guide (R3-10): fixed texts in the view. Only the "See one lecture" card reads data: the newest
     * public unit with status ready, with just the columns the link needs.
     */
    public function guide(): View
    {
        $example = TeachingUnit::public()
            ->where('status', TeachingUnit::READY)
            ->orderByDesc('published_at')->orderBy('title')->orderBy('id')
            ->first(['id', 'slug', 'title']);

        return view('teaching.guide', ['example' => $example]);
    }
}
