<?php

namespace App\Console\Commands;

use App\Atlas\BuildStatus;
use App\Atlas\ImportErnAbstracts;
use App\Atlas\ImportLinks;
use App\Atlas\ImportPeople;
use App\Atlas\ImportWorks;
use App\Atlas\LiteratureAbstractsFile;
use App\Atlas\LiteratureLinksFile;
use App\Atlas\LiteraturePeopleFile;
use App\Atlas\LiteratureWorksFile;
use App\Backup\UnfinishedRestore;
use App\Console\Concerns\NotesTrialRuns;
use App\Console\Concerns\ReportsImportRows;
use App\Members\MemberImportException;
use App\Members\StrictCsv;
use App\Members\TrialRun;
use App\Models\DatabaseLog;
use App\Models\Publication;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings the literature database into the platform: people and works (R9-09), what the ERN abstracts are about, and the
 * links between works (R9-10). It reads the files Tobi placed on the server himself. All rows or none; the same file can come again and changes nothing the second time.
 *
 * The output can be read by anybody: it holds counts, row numbers and fixed words, never a name, a title or a DOI. Whoever
 * is held or objected is only counted, without a row number.
 */
#[Signature('ern:import-literature {part : people, works, abstracts or links} {--dry-run : Check the file and report, write nothing}')]
#[Description('Import one part of the literature database from the CSV file on the server')]
class ImportLiterature extends Command
{
    use NotesTrialRuns, ReportsImportRows;

    /** The table whose entries a part looks up by title and DOI and then writes to. The people are read again under their own lock. */
    private const LOOKED_UP = ['works' => 'publications', 'abstracts' => 'conference_abstracts'];

    public function handle(): int
    {
        $part = $this->argument('part');
        [$reader, $import] = match ($part) {
            'people' => [LiteraturePeopleFile::class, new ImportPeople],
            'works' => [LiteratureWorksFile::class, new ImportWorks],
            'abstracts' => [LiteratureAbstractsFile::class, new ImportErnAbstracts],
            'links' => [LiteratureLinksFile::class, new ImportLinks],
            default => [null, null],
        };
        if ($reader === null) {
            $this->error('This part does not exist. Use people, works, abstracts or links.');

            return self::FAILURE;
        }
        if ($this->option('dry-run')) {
            return $this->bring($part, $reader, $import);
        }

        // The lock of the restore and of an upload (R9-14), until the lines about objections are written: a restore that reads them while
        // this runs would miss some. The queue on GitHub is not enough, a run can go on after its connection was lost.
        $lock = @fopen((string) config('ern.restore_lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error($lock === false
                ? 'The lock file of the restore could not be opened. Nothing was imported.'
                : 'A restore, an upload or another import is still running on the server. Wait ten minutes, then start again. Nothing was imported.');

            return self::FAILURE;
        }
        try {
            if (app(UnfinishedRestore::class)->exists()) {
                $this->error('A restore has not finished. Finish it first, see docs/DEPLOY.md. Nothing was imported.');

                return self::FAILURE;
            }

            return $this->bring($part, $reader, $import);
        } finally {
            fclose($lock);
        }
    }

    /** @param  class-string  $reader */
    private function bring(string $part, string $reader, ImportPeople|ImportWorks|ImportErnAbstracts|ImportLinks $import): int
    {
        $csv = $reader::csv();

        // A database error would print the values of the query, so only fixed texts and the class name are shown.
        $dry = (bool) $this->option('dry-run');
        try {
            if ($dry) {
                TrialRun::forget($reader::PATH);
            }
            $file = $reader::read();
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('The file could not be used ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->line('Trial run: nothing was written.');
        }
        $this->line('Rows read: '.$file['records']);
        if ($file['empty'] > 0) {
            $this->line('Empty rows skipped: '.$file['empty']);
        }

        $done = null;
        $tried = true;
        try {
            // One try only: after a clash the whole run starts again by hand, with a trial run.
            $plan = DB::transaction(function () use ($import, $file, $dry, $part, $reader, &$done, &$tried): array {
                // Lock first, then look (R1-94): a title or DOI corrected in between would give an entry the people and the id of another
                // work. In MySQL no plain read may come before the lock, or everything after it shows the state of that read.
                if (! $dry && isset(self::LOOKED_UP[$part])) {
                    DB::table(self::LOOKED_UP[$part])->orderBy('id')->lockForUpdate()->pluck('id');
                }
                $plan = $import->plan($file['rows']);
                if (! $dry && $file['problems'] === [] && $plan['problems'] === [] && ($plan['refused'] ?? null) === null && ($tried = TrialRun::use($reader::PATH, $import->decided($plan)))) {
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

        match ($part) {
            'people' => $this->people($plan),
            'works' => $this->works($plan),
            'abstracts' => $this->abstracts($plan),
            'links' => $this->links($plan, $file['twice']),
        };
        $problems = $file['problems'] + $plan['problems'];
        ksort($problems);
        $this->problems($problems);
        if ($problems !== []) {
            $this->error('Fix the rows above in the table, place the file again and start with a trial run. Nothing was imported.');

            return $this->stays($csv);
        }
        if (($plan['refused'] ?? null) !== null) {
            $this->error($plan['refused']);

            return $this->stays($csv);
        }
        if ($dry) {
            $noted = $this->noteTrialRun($reader::PATH, $import->decided($plan));
            $this->stays($csv);

            return $noted ? self::SUCCESS : self::FAILURE;
        }
        if (! $tried) {
            $this->error(TrialRun::refusal($reader::PATH));

            return $this->stays($csv);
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
            $this->line('The file is still on the server'.($this->argument('part') === 'links' ? '' : ' and holds real names').'. Delete it with the file manager if you do not go on.');
        }

        return self::FAILURE;
    }

    /** @param  array<string, int>  $done */
    private function log(string $part, array $done): void
    {
        $words = match ($part) {
            'people' => ['new' => $done['new'] + $done['held'], 'updated' => $done['updated'], 'objected' => $done['objected']],
            'works' => ['new' => $done['new'], 'completed' => $done['completed']],
            'abstracts' => ['completed' => $done['completed']],
            'links' => ['stored' => $done['stored']],
        };
        $words = array_filter($words);
        if ($words !== []) {
            // Bulk writes tell no model (R9-15).
            BuildStatus::stale();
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
        if ($counts['held_again'] > 0) {
            $this->line('Known people hidden now, because their new name could be somebody who objected: '.$counts['held_again'].'. Look at them under Database, People, "To check".');
        }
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

    /** @param  array<string, mixed>  $plan */
    private function abstracts(array $plan): void
    {
        $counts = $plan['counts'];
        $this->line('ERN abstracts found: '.count($plan['known']).' (by id '.$counts['how']['id'].', by title '.$counts['how']['title'].')');
        $this->line('Of these completed: '.$counts['completed'].' ('.implode(', ', array_map(fn (string $kind, int $number) => ImportErnAbstracts::FILLS[$kind].' '.$number, array_keys($counts['filled']), $counts['filled'])).'), unchanged: '.$counts['unchanged']);
        $this->line('People connected with abstracts: '.$counts['connected']);
        $this->line('Left out because somebody objected: '.$counts['left_out']);
        foreach ([
            'none' => 'No abstract with this conference and title (skipped)',
            'several' => 'Several abstracts for one row, or several rows for one abstract (skipped, check by hand)',
            'other_id' => 'The id and the title belong to two abstracts, or the abstract has another id (skipped, check by hand)',
            'retitled' => 'Found by id, but the title is another one (imported, check by hand)',
        ] as $list => $words) {
            if ($plan[$list] !== []) {
                $this->line($words.': '.count($plan[$list]).', rows '.$this->numbers($plan[$list]));
            }
        }
    }

    /** @param  array<string, mixed>  $plan */
    private function links(array $plan, int $twice): void
    {
        $this->line('Links to store: '.count($plan['links']).' (cites '.$plan['kinds']['cites'].', similar '.$plan['kinds']['similar'].')');
        $this->line('The same link twice (kept once): '.$twice);
        $this->line('Left out, because an id is not in the database: '.$plan['unknown']);
        $this->line($plan['same'] && $plan['links'] !== [] ? 'The links are the same as before: nothing to change.' : 'Links stored until now: '.$plan['before']);
    }
}
