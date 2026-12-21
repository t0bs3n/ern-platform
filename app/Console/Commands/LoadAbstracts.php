<?php

namespace App\Console\Commands;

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

        $asked = $limit === null ? $toAsk : min($toAsk, $limit);
        $this->line('About '.max(1, (int) ceil($asked * self::SECONDS_PER_ENTRY / 60)).' minutes; each run stops after '.self::RUN_MINUTES.' minutes.');

        return self::SUCCESS;
    }

    private function load(Crossref $crossref, OpenAlex $openalex, ?int $limit): int
    {
        $stopAt = CarbonImmutable::now()->addMinutes(self::RUN_MINUTES);
        $count = ['asked' => 0, 'crossref' => 0, 'openalex' => 0, 'none' => 0, 'mismatch' => 0, 'errors' => 0];
        $mismatched = [];
        $inARow = 0;
        $lastError = null;
        $stopped = null;

        foreach ($this->toAsk()->select(['id', 'title', 'doi'])->lazyById(100) as $entry) {
            if ($limit !== null && $count['asked'] >= $limit) {
                break;
            }
            if (CarbonImmutable::now()->greaterThanOrEqualTo($stopAt)) {
                $stopped = 'Stopped after '.self::RUN_MINUTES.' minutes. Start the workflow again to go on.';
                break;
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
            $this->mark($count, (int) $entry->id, $result);
        }

        $this->report($count, $mismatched, $lastError, $stopped);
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
     * The title of the source fits the entry when, after folding, at least 60 % of the words (three letters or
     * more) of the shorter title are in the other, or one title starts with the other (a subtitle is left out).
     */
    public static function titlesFit(string $mine, string $theirs): bool
    {
        $a = WithheldTalks::fold($mine);
        $b = WithheldTalks::fold($theirs);
        if ($a === '' || $b === '') {
            return false;
        }
        if (str_starts_with($a.' ', $b.' ') || str_starts_with($b.' ', $a.' ')) {
            return true;
        }

        $words = fn (string $text) => array_values(array_unique(array_filter(explode(' ', $text), fn (string $w) => strlen($w) >= 3)));
        $wa = $words($a);
        $wb = $words($b);
        $smaller = min(count($wa), count($wb));
        if ($smaller === 0) {
            return false;
        }

        return count(array_intersect($wa, $wb)) / $smaller >= 0.6;
    }

    /**
     * Writes what the entry was asked: the abstract and its source when found, only the time when not. The guard is
     * in the query: an abstract written meanwhile, or an entry asked meanwhile, is left alone. Neither checked_at
     * nor updated_at changes: loading is no edit by a person.
     *
     * @param  array<string, int>  $count
     * @param  array{status: string, source?: string, abstract?: string}  $result
     */
    private function mark(array &$count, int $id, array $result): void
    {
        $values = ['abstract_loaded_at' => now()];
        if ($result['status'] === 'found') {
            $values += ['abstract' => $result['abstract'], 'abstract_source' => $result['source']];
        }

        $written = Publication::query()->whereKey($id)->whereNull('abstract')->whereNull('abstract_loaded_at')->toBase()->update($values);
        if ($written > 0 && $result['status'] === 'found') {
            $count[$result['source']]++;
        }
    }

    /**
     * @param  array<string, int>  $count
     * @param  list<int>  $mismatched
     */
    private function report(array $count, array $mismatched, ?string $lastError, ?string $stopped): void
    {
        $this->line('Asked: '.$count['asked']);
        $this->line('Found at Crossref: '.$count['crossref']);
        $this->line('Found at OpenAlex: '.$count['openalex']);
        $this->line('None found: '.$count['none']);
        $this->line('Title did not match: '.$count['mismatch']);
        $this->line('Errors: '.$count['errors']);
        $this->line('Still to ask: '.$this->toAsk()->count());
        if ($mismatched !== []) {
            $ids = implode(', ', array_slice($mismatched, 0, self::LIST_CAP));
            $this->line('Title did not match, entries: '.$ids.(count($mismatched) > self::LIST_CAP ? ' and '.(count($mismatched) - self::LIST_CAP).' more' : ''));
        }
        if ($lastError !== null) {
            $this->line('Last error: '.$lastError);
        }
        if ($stopped !== null) {
            $this->line($stopped);
        }
    }
}
