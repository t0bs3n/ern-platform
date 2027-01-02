<?php

namespace App\Console\Commands;

use App\Atlas\BuildStatus;
use App\Console\Concerns\NotesTrialRuns;
use App\Console\Concerns\ReportsImportRows;
use App\Database\PublicationImportFile;
use App\Members\MemberImportException;
use App\Members\TrialRun;
use App\Models\DatabaseLog;
use App\Models\Publication;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings the entries of the earlier database into the platform (R2-06). Started only by the GitHub workflow
 * "Import the old database", on staging first and then on live, against the file Tobi placed there himself
 * (PublicationImportFile::PATH).
 *
 * All rows or none. An entry whose DOI, or whose title and year, is in the database already is never changed,
 * except that an empty abstract and empty keywords are filled from the row (R2-27, "completing"); a filled field
 * is never overwritten. The output holds counts, row numbers and fixed words: never a title, a name, a DOI or any other cell.
 */
#[Signature('ern:import-publications {--dry-run : Check the file and report, write nothing}')]
#[Description('Import the entries of the earlier database from the CSV file on the server')]
class ImportPublications extends Command
{
    use NotesTrialRuns, ReportsImportRows;

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        // A database error would print the values of the query, so only fixed texts and the class name are shown.
        try {
            if ($dry) {
                TrialRun::forget(PublicationImportFile::PATH);
            }
            $file = PublicationImportFile::read();
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('The database or the file could not be used ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->line('Trial run: nothing was written.');
        }
        $this->report($file, $dry);

        if ($file['problems'] !== []) {
            $this->error($dry ? 'Fix the rows above in the spreadsheet, place the file again and start with a trial run.'
                : 'Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was imported.');

            return self::FAILURE;
        }
        if ($dry) {
            return $this->noteTrialRun(PublicationImportFile::PATH, PublicationImportFile::plan($file)) ? self::SUCCESS : self::FAILURE;
        }

        return $this->import($file);
    }

    /** @param  array{rows: array<int, array<string, mixed>>, problems: array<int, string>, complete: array<int, array{id: int, abstract: ?string, keywords: ?string}>, existing: list<int>, ambiguous: list<int>, other_doi: list<int>, twice: list<int>, known: array<int, int>, empty: int, records: int}  $file */
    private function report(array $file, bool $dry): void
    {
        $this->line('Rows read: '.$file['records']);
        $this->line('Ready to import: '.count($file['rows']));
        if ($file['existing'] !== []) {
            $this->line('Already in the database (skipped): rows '.$this->numbers($file['existing']));
        }
        if ($file['complete'] !== []) {
            $abstracts = count(array_filter($file['complete'], fn (array $fill) => $fill['abstract'] !== null));
            $keywords = count(array_filter($file['complete'], fn (array $fill) => $fill['keywords'] !== null));
            $this->line('Already there, to complete: '.count($file['complete']).' (abstract '.$abstracts.', keywords '.$keywords.')');
        }
        if ($file['ambiguous'] !== []) {
            $this->line('Matches more than one entry (skipped): rows '.$this->numbers($file['ambiguous']));
        }
        if ($file['other_doi'] !== []) {
            $this->line('Same title and year as an entry or an earlier row, but another DOI (skipped, check by hand): rows '.$this->numbers($file['other_doi']));
        }
        if ($file['twice'] !== []) {
            $this->line('Twice in the file (skipped): rows '.$this->numbers($file['twice']));
        }
        if ($file['empty'] > 0) {
            $this->line('Empty rows skipped: '.$file['empty']);
        }

        $kinds = [];
        foreach (Publication::TYPES as $key => $label) {
            $kinds[] = $label.' '.count(array_filter($file['rows'], fn (array $row) => $row['type'] === $key));
        }
        $this->line('New entries by type: '.implode(', ', $kinds));
        $this->line('New entries with an abstract: '.count(array_filter($file['rows'], fn (array $row) => $row['abstract'] !== null)));
        $this->line('New entries with keywords: '.count(array_filter($file['rows'], fn (array $row) => $row['keywords'] !== null)));

        $this->problems($file['problems']);
    }

    /** @param  array{rows: array<int, array<string, mixed>>, problems: array<int, string>, complete: array<int, array{id: int, abstract: ?string, keywords: ?string}>, existing: list<int>, ambiguous: list<int>, other_doi: list<int>, twice: list<int>, known: array<int, int>, empty: int, records: int}  $file */
    private function import(array $file): int
    {
        $current = 0;
        $created = 0;
        $completed = 0;
        $skipped = count($file['existing']) + count($file['ambiguous']) + count($file['other_doi']) + count($file['twice']);

        try {
            DB::transaction(function () use ($file, &$current, &$created, &$completed, &$skipped) {
                // Lock first, then look again, then compare with the trial run (R1-94): the team can have corrected the title or the DOI
                // of an entry since this command read the file. In MySQL no plain read may come before the lock, or it fixes what is seen later.
                // In small portions: with one long list the database locks the whole table.
                foreach (array_chunk(Arr::sort(array_column($file['complete'], 'id')), 200) as $ids) {
                    Publication::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->pluck('id');
                }
                $file = PublicationImportFile::read();
                if (! TrialRun::use(PublicationImportFile::PATH, PublicationImportFile::plan($file))) {
                    throw new MemberImportException(TrialRun::refusal(PublicationImportFile::PATH));
                }
                $created = 0;
                $completed = 0;
                $skipped = count($file['existing']) + count($file['ambiguous']) + count($file['other_doi']) + count($file['twice']);

                foreach ($file['rows'] as $number => $values) {
                    $current = $number;
                    $publication = Publication::createWithUniqueSlug([
                        'type' => $values['type'],
                        'title' => $values['title'],
                        'authors' => $values['authors'],
                        'year' => $values['year'],
                        'venue' => $values['venue'],
                        'doi' => $values['doi'],
                        'url' => $values['url'],
                        'language' => $values['language'],
                        'open_access' => $values['open_access'],
                        'abstract' => $values['abstract'],
                        'keywords' => $values['keywords'],
                        'source' => 'import',
                        'source_id' => null,
                        'legacy_id' => null,
                        'added_at' => null,
                        'checked_at' => now(),
                    ], ['review' => Publication::REVIEWED]); // By the team, as every entry of the earlier database; nobody noted who and when.
                    if ($values['topic'] !== null) {
                        $publication->setTopics([$values['topic']]);
                    }
                    $created++;
                    if ($values['abstract'] !== null) {
                        $publication->abstract_source = 'table';
                        $publication->abstract_loaded_at = now();
                        $publication->save();
                    }
                    unset($publication);
                }

                // Completing: only what is empty is filled, and only in an entry that is not merged. The guard sits in
                // the query itself, so an entry that was filled since the trial run is left as it is. No date of the
                // entry changes: a filled abstract is no edit by a person.
                foreach ($file['complete'] as $number => $fill) {
                    $current = $number;
                    $changed = false;
                    if ($fill['abstract'] !== null) {
                        $changed = $this->guarded($fill['id'], 'abstract', ['abstract' => $fill['abstract'], 'abstract_source' => 'table', 'abstract_loaded_at' => now()]) || $changed;
                    }
                    if ($fill['keywords'] !== null) {
                        $changed = $this->guarded($fill['id'], 'keywords', ['keywords' => $fill['keywords']]) || $changed;
                    }
                    $changed ? $completed++ : $skipped++;
                }

                if ($created > 0) {
                    BuildStatus::stale();
                    DatabaseLog::write(DatabaseLog::IMPORTED, null, null, null, (string) $created);
                }
                if ($completed > 0) {
                    DatabaseLog::write(DatabaseLog::COMPLETED, null, null, null, (string) $completed);
                }
            });
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            // Never the message: it holds the values of the row.
            $this->error('The database refused row '.$current.' ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        $summary = 'Imported '.$created.($created === 1 ? ' entry.' : ' entries.').' Completed '.$completed.'. Skipped '.$skipped.'.';

        if (! PublicationImportFile::delete() && PublicationImportFile::exists()) {
            $this->error($summary.' '.PublicationImportFile::leftBehind());

            return self::FAILURE;
        }

        $this->info($summary.' The file was deleted from the server. Next: the database team sorts the topics under Database, Entries.');

        return self::SUCCESS;
    }

    /**
     * One guarded write: the field must still be empty and the entry must not be merged. Without touching
     * updated_at or checked_at.
     *
     * @param  array<string, mixed>  $values
     */
    private function guarded(int $id, string $field, array $values): bool
    {
        $query = Publication::query()->whereKey($id)->where('status', '!=', Publication::MERGED)->whereNull($field);
        if ($field === 'abstract') {
            // An abstract the team emptied on purpose (source `editor`) stays empty.
            $query->where(fn ($q) => $q->whereNull('abstract_source')->orWhere('abstract_source', '!=', 'editor'));
        }

        return $query->toBase()->update($values) > 0;
    }
}
