<?php

namespace App\Database;

use App\Database\Sources\FoundWork;
use App\Database\Sources\Source;
use App\Database\Sources\SourceError;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The nightly search for new articles (R2-16). It asks the three sources one after the other and
 * puts what is new into the queue `publication_candidates`. It never writes `publications`:
 * nothing is public before the Database Lead publishes it.
 */
final class ArticleSearch
{
    /** The search words (DECISIONS, release 2 question 4): in the title or the abstract. */
    public const TERMS = ['esports', 'e-sports', 'electronic sports', 'competitive gaming'];

    /** Each run starts this many days before the last successful run, so a late entry is not missed. */
    public const OVERLAP_DAYS = 3;

    /** The very first run looks back this many days. */
    public const FIRST_RUN_DAYS = 14;

    /** The whole run stops asking after this long. */
    public const RUN_MINUTES = 5;

    /** Does the title or the abstract contain one of the search words (as a word, not inside another)? */
    public static function matches(FoundWork $work): bool
    {
        $text = $work->title.' '.($work->abstract ?? '');
        // Every kind of dash (also the non-breaking hyphen) becomes "-"; spaces are collapsed.
        $text = (string) preg_replace(['/[\p{Pd}\x{00AD}\x{2212}]/u', '/\s+/u'], ['-', ' '], $text);
        $text = mb_strtolower($text);

        $words = implode('|', array_map(fn (string $term) => preg_quote($term, '/'), self::TERMS));

        return preg_match('/(?<![\p{Latin}\p{N}])('.$words.')(?![\p{Latin}\p{N}])/u', $text) === 1;
    }

    /**
     * Asks the sources, the one that waited longest first. One failing source never stops the others.
     *
     * @param  array<string, Source>  $sources  keyed by `crossref`, `openalex`, `pubmed`
     * @return array<string, array{new: int, known: int, skipped: int, error: ?string}>
     */
    public function run(array $sources, CarbonImmutable $deadline): array
    {
        $start = CarbonImmutable::now();
        $order = array_keys($sources);
        usort($order, function (string $a, string $b) {
            $ta = SearchStatus::time($a, 'last_success')?->getTimestamp() ?? 0;
            $tb = SearchStatus::time($b, 'last_success')?->getTimestamp() ?? 0;

            return $ta <=> $tb;
        });

        $result = [];
        foreach ($order as $key) {
            $result[$key] = $this->runOne($key, $sources[$key]->stopAt($deadline), $start, $deadline);
        }

        return $result;
    }

    /** @return array{new: int, known: int, skipped: int, error: ?string} */
    private function runOne(string $key, Source $source, CarbonImmutable $start, CarbonImmutable $deadline): array
    {
        $counts = ['new' => 0, 'known' => 0, 'skipped' => 0, 'error' => null];

        // The day is counted before the search, so a run that is cut off also counts as a failing day.
        $this->markAttempt($key);
        if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
            return $this->fail($key, $counts, $source->name().' was not asked: the run reached its 5-minute limit.');
        }

        $success = SearchStatus::time($key, 'last_success');
        $from = ($success === null ? $start->subDays(self::FIRST_RUN_DAYS) : $success->subDays(self::OVERLAP_DAYS))->startOfDay();

        try {
            foreach ($source->findSince($from, self::TERMS) as $work) {
                if (! self::matches($work)) {
                    $counts['skipped']++;

                    continue;
                }
                $this->store($work) ? $counts['new']++ : $counts['known']++;
            }
        } catch (SourceError $error) {
            return $this->fail($key, $counts, $error->getMessage());
        } catch (Throwable $error) {
            // Never the message: framework exceptions carry the address asked, with the contact address and keys.
            Log::error('Article search failed', ['source' => $key, 'exception' => $error::class, 'at' => basename($error->getFile()).':'.$error->getLine()]);

            return $this->fail($key, $counts, $source->name().': the search stopped with an unexpected error.');
        }

        SearchStatus::put($key, 'last_success', $start->utc()->toIso8601String());
        SearchStatus::put($key, 'last_found', (string) $counts['new']);
        SearchStatus::put($key, 'failures', '0');
        SearchStatus::forget($key, 'last_error');

        return $counts;
    }

    /** Raises the failing days by one, once per day (UTC), and keeps a note that stays if the run is killed. */
    private function markAttempt(string $key): void
    {
        $now = CarbonImmutable::now()->utc();
        $last = SearchStatus::time($key, 'last_attempt');
        if ($last === null || $last->utc()->toDateString() !== $now->toDateString()) {
            SearchStatus::put($key, 'failures', (string) (SearchStatus::failures($key) + 1));
        }
        SearchStatus::put($key, 'last_attempt', $now->toIso8601String());
        SearchStatus::put($key, 'last_error', 'The last search did not finish.');
    }

    /**
     * @param  array{new: int, known: int, skipped: int, error: ?string}  $counts
     * @return array{new: int, known: int, skipped: int, error: ?string}
     */
    private function fail(string $key, array $counts, string $message): array
    {
        SearchStatus::put($key, 'last_error', $message);
        SearchStatus::put($key, 'last_found', (string) $counts['new']);
        $counts['error'] = $message;

        return $counts;
    }

    /** True when a new candidate was stored; false when the work is already known. */
    private function store(FoundWork $work): bool
    {
        if ($this->known($work)) {
            return false;
        }

        $candidate = new PublicationCandidate;
        $candidate->forceFill([
            'source' => $work->source,
            'source_id' => $work->sourceId,
            'doi' => $work->doi,
            'type' => $work->type,
            'title' => $work->title,
            'authors' => $work->authors,
            'year' => $work->year,
            'venue' => $work->venue,
            // Crossref rarely knows the language; the Database Lead corrects it when publishing.
            'language' => $work->language ?? 'en',
            'open_access' => $work->openAccess,
            'url' => $work->url,
            'abstract' => $work->abstract,
            'status' => PublicationCandidate::NEW,
            'found_at' => now(),
        ]);

        try {
            $candidate->save();
        } catch (UniqueConstraintViolationException) {
            return false;
        } catch (QueryException $error) {
            // One work the database refuses must not block the source for good: skip it, log the class only.
            Log::warning('Article candidate skipped', ['source' => $work->source, 'exception' => $error::class]);

            return false;
        }

        return true;
    }

    /** The DOI or the source's own id is already a publication (any status) or a candidate (any status). */
    private function known(FoundWork $work): bool
    {
        if ($work->doi !== null
            && (Publication::where('doi', $work->doi)->exists() || PublicationCandidate::where('doi', $work->doi)->exists())) {
            return true;
        }

        return Publication::where('source', $work->source)->where('source_id', $work->sourceId)->exists()
            || PublicationCandidate::where('source', $work->source)->where('source_id', $work->sourceId)->exists();
    }
}
