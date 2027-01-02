<?php

namespace App\Console\Commands;

use App\Database\PublicationImportFile;
use App\Database\Sources\Crossref;
use App\Database\Sources\DoiAbstract;
use App\Database\Sources\OpenAlex;
use App\Database\Sources\SourceError;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Teaching\WithheldTalks;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Loads the abstract of published entries with a DOI from Crossref, and from OpenAlex when Crossref has none
 * (R2-27). Started only by the GitHub workflow "Load abstracts by DOI", by hand, on staging or live. Only the DOI
 * is sent to the sources, with the platform's contact address.
 *
 * Each entry is asked once: the time it was asked is stored, with or without an abstract, so a DOI without an
 * abstract is not asked again on every run. A source error marks nothing, so the entry is tried on the next run.
 * An abstract is stored only when the title of the source fits the entry, because a DOI from the old database can
 * be wrong. Nothing that is there is overwritten. The output holds counts and entry numbers: never a title, a DOI,
 * a keyword or an abstract.
 */
#[Signature('ern:load-abstracts {--dry-run : Count what would be asked, ask nothing and write nothing} {--limit= : Ask at most this many entries (1 to 5000)}')]
#[Description('Load the abstract of published entries with a DOI from Crossref or OpenAlex')]
class LoadAbstracts extends Command
{
    /** A run stops after this many minutes; started again, it goes on. */
    public const RUN_MINUTES = 15;

    /** After this many errors in a row the run stops: a source that is down would only be asked in vain. */
    private const MAX_ERRORS_IN_A_ROW = 5;

    /** Shorter texts are no abstract (a sentence or a stray word). */
    private const MIN_LENGTH = 50;

    private const LIST_CAP = 50;

    /** Words that say nothing about which work a title belongs to (see titlesFit), folded. */
    private const COMMON_WORDS = [
        'the', 'and', 'for', 'from', 'with', 'into', 'how', 'why', 'what', 'its', 'are', 'between', 'towards', 'toward',
        'der', 'die', 'das', 'und', 'von', 'den', 'dem', 'des', 'ein', 'eine', 'zur', 'zum', 'mit', 'fur', 'fuer', 'auf',
        'los', 'las', 'del', 'por', 'para', 'les', 'une', 'sur',
        'esport', 'esports', 'sports', 'electronic', 'gaming', 'games', 'game', 'study', 'analysis', 'research',
    ];

    /** What one entry costs in a real run, in seconds, for the estimate of the trial run. */
    private const SECONDS_PER_ENTRY = 2;

    public function handle(Crossref $crossref, OpenAlex $openalex): int
    {
        if (! $crossref->isConfigured()) {
            $this->error('The contact address for the public sources is not set (R2-21). Nothing was asked.');

            return self::FAILURE;
        }

        $limit = null;
        if ($this->option('limit') !== null) {
            $given = (string) $this->option('limit');
            if (preg_match('/^[1-9]\d{0,3}$/', $given) !== 1 || (int) $given > 5000) {
                $this->error('Use a whole number from 1 to 5000 for --limit. Nothing was asked.');

                return self::FAILURE;
            }
            $limit = (int) $given;
        }

        try {
            if ($this->option('dry-run')) {
                return $this->trial($limit);
            }

            return $this->load($crossref, $openalex, $limit);
        } catch (Throwable $e) {
            // Never the message: it can hold the values of a query or the address asked.
            $this->error('The run stopped with an unexpected error ('.class_basename($e).'). Nothing else was changed.');

            return self::FAILURE;
        }
    }

    /** Published entries with a DOI and no abstract that nobody has asked for yet. */
    private function toAsk(): Builder
    {
        return Publication::query()->published()->whereNotNull('doi')->where('doi', '!=', '')
            ->whereNull('abstract')->whereNull('abstract_loaded_at');
    }

    private function trial(?int $limit): int
    {
        $this->line('Trial run: nothing was asked and nothing was written.');
        $toAsk = $this->toAsk()->count();
        $this->line('Entries to ask: '.$toAsk);
        $this->line('Already with an abstract: '.Publication::query()->published()->whereNotNull('doi')->where('doi', '!=', '')->whereNotNull('abstract')->count());
        $this->line('Asked before, nothing found: '.Publication::query()->published()->whereNotNull('doi')->where('doi', '!=', '')->whereNull('abstract')->whereNotNull('abstract_loaded_at')->whereNull('abstract_source')->count());
        $this->line('Published without a DOI: '.Publication::query()->published()->where(fn (Builder $q) => $q->whereNull('doi')->orWhere('doi', ''))->count());

        // Only whether there is a key, never the key.
        $this->line(filled(config('services.sources.openalex_key')) ? 'OpenAlex key: set'
            : 'OpenAlex key: not set. Set it first (R2-21): without it OpenAlex may refuse, and the run then stops after a few errors.');

        $asked = $limit === null ? $toAsk : min($toAsk, $limit);
        $this->line('About '.max(1, (int) ceil($asked * self::SECONDS_PER_ENTRY / 60)).' minutes; each run stops after '.self::RUN_MINUTES.' minutes.');

        return self::SUCCESS;
    }

    private function load(Crossref $crossref, OpenAlex $openalex, ?int $limit): int
    {
        $stopAt = CarbonImmutable::now()->addMinutes(self::RUN_MINUTES);
        $count = ['asked' => 0, 'crossref' => 0, 'openalex' => 0, 'none' => 0, 'mismatch' => 0, 'errors' => 0];
        $found = [];
        $mismatched = [];
        $inARow = 0;
        $lastError = null;
        $stopped = null;

        // In random order: entries that fail every time would otherwise gather at the front, and the stop after five
        // errors in a row would then keep every later run from the entries behind them.
        foreach ($this->toAsk()->pluck('id')->shuffle() as $id) {
            if ($limit !== null && $count['asked'] >= $limit) {
                break;
            }
            if (CarbonImmutable::now()->greaterThanOrEqualTo($stopAt)) {
                $stopped = 'Stopped after '.self::RUN_MINUTES.' minutes. Start the workflow again to go on.';
                break;
            }
            // Read just before asking: the team may have changed it since the run began.
            $entry = $this->toAsk()->select(['id', 'title', 'doi'])->find($id);
            if ($entry === null) {
                continue;
            }
            $count['asked']++;

            try {
                $result = $this->lookUp($crossref, $openalex, (string) $entry->doi, (string) $entry->title);
            } catch (SourceError $e) {
                $count['errors']++;
                $inARow++;
                $lastError = $e->getMessage();
                if ($inARow >= self::MAX_ERRORS_IN_A_ROW) {
                    $stopped = 'Stopped after '.self::MAX_ERRORS_IN_A_ROW.' errors in a row.';
                    break;
                }

                continue;
            }
            $inARow = 0;

            if ($result['status'] === 'mismatch') {
                $count['mismatch']++;
                $mismatched[] = (int) $entry->id;
            }
            if ($result['status'] === 'none') {
                $count['none']++;
            }
            if ($this->mark($count, (int) $entry->id, (string) $entry->getRawOriginal('doi'), $result)) {
                $found[] = (int) $entry->id;
            }
        }

        $this->report($count, $found, $mismatched, $lastError, $stopped);
        if ($count['crossref'] + $count['openalex'] > 0) {
            DatabaseLog::write(DatabaseLog::ABSTRACTS_LOADED, null, null, null, (string) ($count['crossref'] + $count['openalex']));
        }

        return $inARow >= self::MAX_ERRORS_IN_A_ROW ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Crossref first, OpenAlex when Crossref has no abstract. A work whose title does not fit the entry is not
     * used, and the other source is not asked after it.
     *
     * @return array{status: 'found'|'none'|'mismatch', source?: string, abstract?: string}
     *
     * @throws SourceError
     */
    private function lookUp(Crossref $crossref, OpenAlex $openalex, string $doi, string $title): array
    {
        if (preg_match('#^10\.\d{4,9}/\S+$#', $doi) !== 1) {
            return ['status' => 'none'];
        }

        $work = $crossref->abstractByDoi($doi);
        if ($work !== null) {
            if (! self::titlesFit($title, $work->title)) {
                return ['status' => 'mismatch'];
            }
            if (($abstract = self::usable($work)) !== null) {
                return ['status' => 'found', 'source' => 'crossref', 'abstract' => $abstract];
            }
        }

        $work = $openalex->abstractByDoi($doi);
        if ($work !== null) {
            if (! self::titlesFit($title, $work->title)) {
                return ['status' => 'mismatch'];
            }
            if (($abstract = self::usable($work)) !== null) {
                return ['status' => 'found', 'source' => 'openalex', 'abstract' => $abstract];
            }
        }

        return ['status' => 'none'];
    }

    private static function usable(DoiAbstract $work): ?string
    {
        return $work->abstract !== null && mb_strlen($work->abstract) >= self::MIN_LENGTH ? $work->abstract : null;
    }

    /**
     * The title of the source fits the entry when both are the same after folding, when one starts with the other
     * (a subtitle is left out) and the shorter one says something, or when at least three telling words and 60 % of those of
     * the longer title are in the other. Words that nearly every title here has ("the", "and", "esports") tell
     * nothing: with them, two different works about esports would fit. In doubt it does not fit, and a person looks.
     */
    public static function titlesFit(string $mine, string $theirs): bool
    {
        $a = WithheldTalks::fold($mine);
        $b = WithheldTalks::fold($theirs);
        // Folding drops scripts such as Chinese: then, or without a letter left, only the very same title fits.
        if (PublicationImportFile::losesLetters($mine) || PublicationImportFile::losesLetters($theirs)
            || preg_match('/[a-z]/', $a) !== 1 || preg_match('/[a-z]/', $b) !== 1) {
            return trim($mine) !== '' && trim($mine) === trim($theirs);
        }
        // "Market report 2019" and "Market report 2020", "Part 1" and "Part 2" are different works.
        $numbers = fn (string $text) => collect(explode(' ', $text))->filter(fn (string $w) => ctype_digit($w))->unique()->sort()->values()->all();
        if ($numbers($a) !== [] && $numbers($b) !== [] && $numbers($a) !== $numbers($b)) {
            return false;
        }
        if ($a === $b) {
            return true;
        }

        $words = fn (string $text) => array_values(array_unique(array_filter(explode(' ', $text),
            fn (string $w) => strlen($w) >= 3 && ! in_array($w, self::COMMON_WORDS, true))));
        $wa = $words($a);
        $wb = $words($b);
        if (min(count($wa), count($wb)) < 2) {
            return false;
        }
        if (str_starts_with($a.' ', $b.' ') || str_starts_with($b.' ', $a.' ')) {
            return true;
        }

        $shared = count(array_intersect($wa, $wb));

        return $shared >= 3 && $shared / max(count($wa), count($wb)) >= 0.6;
    }

    /**
     * Writes what the entry was asked: the abstract and its source when found, only the time when not. The guard is
     * in the query: an abstract written meanwhile, an entry asked meanwhile, or one whose DOI was corrected
     * meanwhile is left alone. Neither checked_at nor updated_at changes: loading is no edit by a person.
     * Says whether an abstract was stored.
     *
     * @param  array<string, int>  $count
     * @param  array{status: string, source?: string, abstract?: string}  $result
     */
    private function mark(array &$count, int $id, string $doi, array $result): bool
    {
        $values = ['abstract_loaded_at' => now()];
        if ($result['status'] === 'found') {
            $values += ['abstract' => $result['abstract'], 'abstract_source' => $result['source']];
        }

        $written = Publication::query()->whereKey($id)->where('doi', $doi)->whereNull('abstract')->whereNull('abstract_loaded_at')->toBase()->update($values);
        if ($written > 0 && $result['status'] === 'found') {
            $count[$result['source']]++;

            return true;
        }

        return false;
    }

    /** @param  list<int>  $ids */
    private static function numbers(array $ids): string
    {
        return implode(', ', array_slice($ids, 0, self::LIST_CAP)).(count($ids) > self::LIST_CAP ? ' and '.(count($ids) - self::LIST_CAP).' more' : '');
    }

    /**
     * @param  array<string, int>  $count
     * @param  list<int>  $found
     * @param  list<int>  $mismatched
     */
    private function report(array $count, array $found, array $mismatched, ?string $lastError, ?string $stopped): void
    {
        $this->line('Asked: '.$count['asked']);
        $this->line('Found at Crossref: '.$count['crossref']);
        $this->line('Found at OpenAlex: '.$count['openalex']);
        $this->line('None found: '.$count['none']);
        $this->line('Title did not match: '.$count['mismatch']);
        $this->line('Errors: '.$count['errors']);
        $this->line('Still to ask: '.$this->toAsk()->count());
        if ($found !== []) {
            $this->line('Found, entries: '.self::numbers($found));
        }
        if ($mismatched !== []) {
            $this->line('Title did not match, entries: '.self::numbers($mismatched));
        }
        if ($lastError !== null) {
            $this->line('Last error: '.$lastError);
        }
        if ($stopped !== null) {
            $this->line($stopped);
        }
    }
}
