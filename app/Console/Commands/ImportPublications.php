<?php

namespace App\Console\Commands;

use App\Database\PublicationImportFile;
use App\Members\MemberImportException;
use App\Models\DatabaseLog;
use App\Models\Publication;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings the entries of the earlier database into the platform (R2-06). Started only by the GitHub workflow
 * "Import the old database", on staging first and then on live, against the file Tobi placed there himself
 * (PublicationImportFile::PATH).
 *
 * All rows or none. An entry whose DOI, or whose title and year, is in the database already is skipped and never
 * changed. The output holds counts, row numbers and fixed words: never a title, a name, a DOI or any other cell.
 */
#[Signature('ern:import-publications {--dry-run : Check the file and report, write nothing}')]
#[Description('Import the entries of the earlier database from the CSV file on the server')]
class ImportPublications extends Command
{
    private const LIST_CAP = 50;

    public function handle(): int
    {
        // A database error would print the values of the query, so only fixed texts and the class name are shown.
        try {
            $file = PublicationImportFile::read();
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('The database or the file could not be used ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        if ($dry) {
            $this->line('Trial run: nothing was written.');
        }
        $this->report($file);

        if ($file['problems'] !== []) {
            $this->error($dry ? 'Fix the rows above in the spreadsheet, place the file again and start with a trial run.'
                : 'Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was imported.');

            return self::FAILURE;
        }
        if ($dry) {
            return self::SUCCESS;
        }

        return $this->import($file);
    }

    /** @param  array{rows: array<int, array<string, mixed>>, problems: array<int, string>, existing: list<int>, twice: list<int>, empty: int, records: int}  $file */
    private function report(array $file): void
    {
        $this->line('Rows read: '.$file['records']);
        $this->line('Ready to import: '.count($file['rows']));
        if ($file['existing'] !== []) {
            $this->line('Already in the database (skipped): rows '.$this->numbers($file['existing']));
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
        $this->line('By type: '.implode(', ', $kinds));
        $this->line('With an abstract: '.count(array_filter($file['rows'], fn (array $row) => $row['abstract'] !== null)));

        $this->line('Problems: '.count($file['problems']));
        foreach (array_slice($file['problems'], 0, self::LIST_CAP, true) as $row => $reason) {
            $this->line('Row '.$row.': '.$reason);
        }
        if (count($file['problems']) > self::LIST_CAP) {
            $this->line('and '.(count($file['problems']) - self::LIST_CAP).' more');
        }
    }

    /** @param  list<int>  $rows */
    private function numbers(array $rows): string
    {
        $text = implode(', ', array_slice($rows, 0, self::LIST_CAP));

        return count($rows) > self::LIST_CAP ? $text.' and '.(count($rows) - self::LIST_CAP).' more' : $text;
    }

    /** @param  array{rows: array<int, array<string, mixed>>, problems: array<int, string>, existing: list<int>, twice: list<int>, empty: int, records: int}  $file */
    private function import(array $file): int
    {
        $current = 0;
        $created = 0;
        $skipped = count($file['existing']) + count($file['twice']);

        try {
            DB::transaction(function () use ($file, &$current, &$created, &$skipped) {
                $created = 0;
                $skipped = count($file['existing']) + count($file['twice']);

                // The same checks again, now inside the transaction: an entry added since the trial run is skipped.
                $have = PublicationImportFile::existingKeys();

                foreach ($file['rows'] as $number => $values) {
                    $current = $number;
                    $title = PublicationImportFile::titleKey($values);
                    if (($values['doi'] !== null && isset($have['doi'][$values['doi']])) || ($title !== null && isset($have['title'][$title]))) {
                        $skipped++;

                        continue;
                    }

                    $publication = Publication::createWithUniqueSlug([
                        'type' => $values['type'],
                        'title' => $values['title'],
                        'authors' => $values['authors'],
                        'year' => $values['year'],
                        'venue' => $values['venue'],
                        'doi' => $values['doi'],
                        'url' => $values['url'],
                        'language' => $values['language'],
                        'topic' => $values['topic'],
                        'open_access' => $values['open_access'],
                        'abstract' => $values['abstract'],
                        'source' => 'import',
                        'source_id' => null,
                        'legacy_id' => null,
                        'added_at' => null,
                        'checked_at' => now(),
                    ]);
                    $created++;
                    if ($values['doi'] !== null) {
                        $have['doi'][$values['doi']] = true;
                    }
                    if ($title !== null) {
                        $have['title'][$title] = true;
                    }
                    unset($publication);
                }

                if ($created > 0) {
                    DatabaseLog::write(DatabaseLog::IMPORTED, null, null, null, (string) $created);
                }
            });
        } catch (Throwable $e) {
            // Never the message: it holds the values of the row.
            $this->error('The database refused row '.$current.' ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        $summary = 'Imported '.$created.($created === 1 ? ' entry.' : ' entries.').' Skipped '.$skipped.'.';

        if (! PublicationImportFile::delete() && PublicationImportFile::exists()) {
            $this->error($summary.' The file could not be deleted: delete it now with the file manager.');

            return self::FAILURE;
        }

        $this->info($summary.' The file was deleted from the server. Next: the database team sorts the topics under Database, Entries.');

        return self::SUCCESS;
    }
}
