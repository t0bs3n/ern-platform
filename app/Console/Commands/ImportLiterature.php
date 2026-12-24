<?php

namespace App\Console\Commands;

use App\Atlas\ImportPeople;
use App\Atlas\ImportWorks;
use App\Atlas\LiteraturePeopleFile;
use App\Atlas\LiteratureWorksFile;
use App\Console\Concerns\ReportsImportRows;
use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Models\DatabaseLog;
use App\Models\Publication;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings the people and the works of the literature database into the platform (R9-09), against the files Tobi placed on
 * the server himself. All rows or none; the same file can come again and changes nothing the second time.
 *
 * The output can be read by anybody: it holds counts, row numbers and fixed words, never a name, a title or a DOI. Whoever
 * is held or objected is only counted, without a row number.
 */
#[Signature('ern:import-literature {part : people or works} {--dry-run : Check the file and report, write nothing}')]
#[Description('Import the people or the works of the literature database from the CSV file on the server')]
class ImportLiterature extends Command
{
    use ReportsImportRows;

    public function handle(): int
    {
        $part = $this->argument('part');
        if (! in_array($part, ['people', 'works'], true)) {
            $this->error('This part does not exist. Use people or works.');

            return self::FAILURE;
        }
        $csv = $part === 'people' ? LiteraturePeopleFile::csv() : LiteratureWorksFile::csv();
        $import = $part === 'people' ? new ImportPeople : new ImportWorks;

        // A database error would print the values of the query, so only fixed texts and the class name are shown.
        try {
            $file = $part === 'people' ? LiteraturePeopleFile::read() : LiteratureWorksFile::read();
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('The file could not be used ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        if ($dry) {
            $this->line('Trial run: nothing was written.');
        }
        $this->line('Rows read: '.$file['records']);
        if ($file['empty'] > 0) {
            $this->line('Empty rows skipped: '.$file['empty']);
        }

        $done = null;
        try {
            // One try only: after a clash the whole run starts again by hand, with a trial run.
            $plan = DB::transaction(function () use ($import, $file, $dry, $part, &$done): array {
                $plan = $import->plan($file['rows']);
                if (! $dry && $file['problems'] === [] && $plan['problems'] === []) {
                    $done = $import->write($plan);
                    $this->log($part, $done);
                }

                return $plan;
            });
        } catch (Throwable $e) {
            // Never the message: it holds the values of the rows.
            $this->error($import->at === ''
                ? 'The database could not be read ('.class_basename($e).'). Nothing was imported.'
                : 'The database refused rows '.$import->at.' ('.class_basename($e).'). Nothing was imported. Start again with a trial run.');

            return $this->stays($csv);
        }

        $part === 'people' ? $this->people($plan) : $this->works($plan);
        $problems = $file['problems'] + $plan['problems'];
        ksort($problems);
        $this->problems($problems);
        if ($problems !== []) {
            $this->error('Fix the rows above in the table, place the file again and start with a trial run. Nothing was imported.');

            return $this->stays($csv);
        }
        if ($dry) {
            $this->stays($csv);

            return self::SUCCESS;
        }

        if (! $csv->delete() && $csv->exists()) {
            $this->error('Imported. '.$csv->leftBehind());

            return self::FAILURE;
        }
        $this->info('Imported. The file was deleted from the server.');

        return self::SUCCESS;
    }

    private function stays(StrictCsv $csv): int
    {
        if ($csv->exists()) {
            $this->line('The file is still on the server and holds real names. Delete it with the file manager if you do not go on.');
        }

        return self::FAILURE;
    }

    /** @param  array<string, int>  $done */
    private function log(string $part, array $done): void
    {
        $words = $part === 'people'
            ? ['new' => $done['new'] + $done['held'], 'updated' => $done['updated'], 'objected' => $done['objected']]
            : ['new' => $done['new'], 'completed' => $done['completed']];
        $words = array_filter($words);
        if ($words !== []) {
            DatabaseLog::write(DatabaseLog::LITERATURE_IMPORTED, null, null, null, $part.': '.implode(', ', array_map(fn (string $word, int $number) => $number.' '.$word, array_keys($words), $words)));
        }
    }

    /** @param  array<string, mixed>  $plan */
    private function people(array $plan): void
    {
        $counts = $plan['counts'];
        $this->line('New people: '.($counts['new'] + $counts['held'] + $this->newObjections($plan)));
        $this->line('Of these held, because the name could be somebody who objected: '.$counts['held']);
        $this->line('Objections in this file that are new: '.$counts['objected']);
        $this->line('Known people with changes: '.$counts['updated']);
        $this->line('Known people without changes: '.$counts['unchanged']);
        if ($plan['foreign'] !== []) {
            $this->line('Same id or ORCID, but not the same name and ORCID (name and institution left as they are, check by hand before the works): rows '.$this->numbers($plan['foreign']));
        }
        if ($plan['fits'] > 0) {
            $this->line('People already shown whose name fits a new objection: '.$plan['fits'].'. Look at them under Database, People.');
        }
    }

    /** @param  array<string, mixed>  $plan */
    private function newObjections(array $plan): int
    {
        return count(array_filter($plan['new'], fn (array $row) => $row['objected']));
    }

    /** @param  array<string, mixed>  $plan */
    private function works(array $plan): void
    {
        $counts = $plan['counts'];
        if (! ImportWorks::publishesUnreviewed()) {
            $this->line('Works nobody has reviewed are not published (the first import is over): they wait in the review list.');
        }
        $this->line('New works: '.count($plan['new']).' (public and reviewed '.$counts['standing']['reviewed'].', public and not reviewed yet '.$counts['standing']['open'].', hidden '.$counts['standing']['hidden'].')');
        $this->line('By type: '.implode(', ', array_map(fn (string $type, int $number) => Publication::TYPES[$type].' '.$number, array_keys($counts['types']), $counts['types'])));
        $this->line('Already in the database: '.count($plan['known']).' (found by id '.$counts['how']['id'].', by DOI '.$counts['how']['doi'].', by title '.$counts['how']['title'].')');
        $this->line('Of these completed: '.$counts['completed'].' ('.implode(', ', array_map(fn (string $kind, int $number) => ImportWorks::FILLS[$kind].' '.$number, array_keys($counts['filled']), $counts['filled'])).'), unchanged: '.$counts['unchanged']);
        $this->line('People connected with works: '.$counts['connected']);
        $this->line('Left out because somebody objected: '.$counts['left_out']);
        foreach ([
            'merged' => 'Merged into an entry with an id or a row of its own (skipped)',
            'other_id' => 'The DOI belongs to an entry with another id (skipped, check by hand)',
            'ambiguous' => 'Several entries for one row, or several rows for one entry (skipped, check by hand)',
            'same_title' => 'Same title and year as another work (imported as its own, see Duplicates)',
        ] as $list => $words) {
            if ($plan[$list] !== []) {
                $this->line($words.': rows '.$this->numbers($plan[$list]));
            }
        }
    }
}
