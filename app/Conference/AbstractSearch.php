<?php

namespace App\Conference;

use App\Database\Citation;
use App\Models\ConferenceAbstract;
use App\Teaching\TranscriptSearch;
use Illuminate\Support\Collection;

/**
 * Search and filters of the list "Abstracts and talks" (R4-05), as the mockup's bookFilter() and score().
 *
 * It works on the public abstracts of one conference, already loaded (a few hundred at most). Words are folded
 * like the transcript search (`TranscriptSearch::words()`); every word must appear somewhere in the title, the
 * byline, the authors, the keywords or the sections. With words the list is ordered by score (a word in the
 * title counts 3, in the keywords 2, anywhere else 1), otherwise by the order of the book. Unknown filter
 * values are ignored.
 */
final class AbstractSearch
{
    public const KEYWORD_MAX = 60;

    /** A value of `day` besides the days of the program (R4-13): the pre-recorded talks. */
    public const DAY_ONLINE = 'online';

    /**
     * The filters of a request's query string, cleaned.
     *
     * @param  array<string, mixed>  $query
     * @param  list<string>  $days  the days of the published program (YYYY-MM-DD); any other `day` value is ignored
     * @return array{q: string, words: list<string>, keyword: string, day: string, video: bool}
     */
    public static function filters(array $query, array $days = []): array
    {
        $text = fn (string $key, int $max): string => is_string($query[$key] ?? null) ? mb_substr(trim($query[$key]), 0, $max) : '';
        $q = $text('q', TranscriptSearch::QUERY_MAX);
        $day = $text('day', 20);

        return [
            'q' => $q,
            'words' => TranscriptSearch::words($q),
            'keyword' => $text('keyword', self::KEYWORD_MAX),
            'day' => $day === self::DAY_ONLINE || in_array($day, $days, true) ? $day : '',
            'video' => ($query['video'] ?? null) === '1',
        ];
    }

    /** Whether any filter is on (the line says "N of M entries" and offers "Clear all filters"). */
    public static function isActive(array $filters): bool
    {
        return $filters['q'] !== '' || $filters['keyword'] !== '' || $filters['day'] !== '' || $filters['video'];
    }

    /**
     * @param  Collection<int, ConferenceAbstract>  $all  in the order of the book
     * @param  array{q: string, words: list<string>, keyword: string, day: string, video: bool}  $filters
     * @param  array<int, array{day: string, starts: int}>  $placements  by abstract id, from ProgramPage::placements()
     * @return Collection<int, ConferenceAbstract>
     */
    public static function apply(Collection $all, array $filters, array $placements = []): Collection
    {
        $keyword = Citation::fold($filters['keyword']);
        $rows = [];
        foreach ($all->values() as $index => $abstract) {
            if ($filters['video'] && ! $abstract->showsRecording()) {
                continue;
            }
            if ($filters['day'] === self::DAY_ONLINE && $abstract->format !== 'online') {
                continue;
            }
            if ($filters['day'] !== '' && $filters['day'] !== self::DAY_ONLINE && ($placements[$abstract->id]['day'] ?? null) !== $filters['day']) {
                continue;
            }
            if ($keyword !== '' && ! in_array($keyword, array_map(fn ($k) => Citation::fold(trim((string) $k)), $abstract->keywords ?? []), true)) {
                continue;
            }
            $score = self::score($abstract, $filters['words']);
            if ($score === 0) {
                continue;
            }
            $rows[] = [$abstract, $score, $index];
        }
        if ($filters['words'] !== []) {
            usort($rows, fn (array $a, array $b) => [$b[1], $a[2]] <=> [$a[1], $b[2]]);
        } elseif ($filters['day'] !== '' && $filters['day'] !== self::DAY_ONLINE) {
            // A day of the program: in the order of the day.
            usort($rows, fn (array $a, array $b) => [$placements[$a[0]->id]['starts'] ?? 0, $a[2]] <=> [$placements[$b[0]->id]['starts'] ?? 0, $b[2]]);
        }

        return collect(array_column($rows, 0));
    }

    /** 1 without words; 0 when a word is missing; otherwise the sum over the words. */
    public static function score(ConferenceAbstract $abstract, array $words): int
    {
        if ($words === []) {
            return 1;
        }
        $title = Citation::fold((string) $abstract->title);
        $keywords = Citation::fold(implode(' ', array_map('strval', $abstract->keywords ?? [])));
        $sections = [];
        foreach ($abstract->sections ?? [] as $section) {
            $sections[] = (string) ($section['heading'] ?? '').' '.(string) ($section['text'] ?? '');
        }
        $rest = Citation::fold((string) $abstract->byline.' '.implode(' ', array_map('strval', $abstract->authors ?? [])).' '.implode(' ', $sections));

        $score = 0;
        foreach ($words as $word) {
            if (str_contains($title, $word)) {
                $score += 3;
            } elseif (str_contains($keywords, $word)) {
                $score += 2;
            } elseif (str_contains($rest, $word)) {
                $score += 1;
            } else {
                return 0;
            }
        }

        return $score;
    }
}
