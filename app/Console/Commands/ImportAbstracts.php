<?php

namespace App\Console\Commands;

use App\Conference\AbstractImportFile;
use App\Console\Concerns\RunsOnLiveOnly;
use App\Members\MemberImportException;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings the accepted abstracts of one conference into the platform as drafts (R4-08). Started only by the
 * GitHub workflow "Import abstracts", on the live site, against the file Tobi placed there himself
 * (AbstractImportFile::PATH).
 *
 * All rows or none. An abstract whose ID is on the conference already is skipped and never changed. The output
 * holds counts, row numbers and fixed words: never a title, a name, a cell or a column's text.
 */
#[Signature('ern:import-abstracts {conference : The short name in small letters, like ernc27} {--dry-run : Check the file and report, write nothing}')]
#[Description('Import the accepted abstracts of a conference from the CSV file on the live server')]
class ImportAbstracts extends Command
{
    use RunsOnLiveOnly;

    private const LIST_CAP = 50;

    public function handle(): int
    {
        if ($this->refusesOutsideLive()) {
            return self::FAILURE;
        }

        $short = (string) $this->argument('conference');
        if (preg_match('/^[a-z0-9]{2,20}\z/', $short) !== 1) {
            $this->error("Type the conference's short name in small letters, like ernc27.");

            return self::FAILURE;
        }

        // A database error would print the values of the query, so only fixed texts and the class name are shown.
        try {
            $conference = Conference::query()->where('slug', $short)->first();
            if ($conference === null) {
                $this->error('There is no conference with this short name. Nothing was imported.');

                return self::FAILURE;
            }

            $file = AbstractImportFile::read($conference);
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

        return $this->import($conference, $file);
    }

    /** @param  array{rows: array<int, array<string, mixed>>, problems: array<int, string>, existing: list<int>, empty: int, records: int, notes: list<int>, session: int}  $file */
    private function report(array $file): void
    {
        $this->line('Rows read: '.$file['records']);
        $this->line('Ready to import: '.count($file['rows']));
        if ($file['existing'] !== []) {
            $this->line('Already imported (skipped): rows '.$this->numbers($file['existing']));
        }
        if ($file['empty'] > 0) {
            $this->line('Empty rows skipped: '.$file['empty']);
        }
        $withheld = count(array_filter($file['rows'], fn (array $row) => $row['withheld']));
        if ($withheld > 0) {
            $this->line($withheld.' withheld '.($withheld === 1 ? 'talk' : 'talks').': no recording can be added');
        }
        if ($file['session'] > 0) {
            $this->line('Session details are not read yet: '.$file['session'].($file['session'] === 1 ? ' row' : ' rows'));
        }
        $this->line('Notes: '.count($file['notes']));
        foreach (array_slice($file['notes'], 0, self::LIST_CAP) as $row) {
            $this->line('Row '.$row.': '.AbstractImportFile::NOTE_NAMES);
        }
        if (count($file['notes']) > self::LIST_CAP) {
            $this->line('and '.(count($file['notes']) - self::LIST_CAP).' more');
        }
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

    /** @param  array{rows: array<int, array<string, mixed>>, problems: array<int, string>, existing: list<int>, empty: int, records: int, notes: list<int>, session: int}  $file */
    private function import(Conference $conference, array $file): int
    {
        $current = 0;
        $created = 0;
        $withheld = 0;
        $skipped = count($file['existing']);

        try {
            DB::transaction(function () use ($conference, $file, &$current, &$created, &$withheld, &$skipped) {
                $created = 0;
                $withheld = 0;
                $skipped = count($file['existing']);

                // A second run at the same moment waits here, then sees the refs of the first.
                $locked = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
                $have = array_flip(AbstractImportFile::existingRefs($locked));

                foreach ($file['rows'] as $number => $values) {
                    $current = $number;
                    if (isset($have[mb_strtolower(trim($values['ref']))])) {
                        $skipped++;

                        continue;
                    }

                    $abstract = new ConferenceAbstract;
                    $abstract->conference()->associate($locked);
                    $abstract->fill([
                        'ref' => $values['ref'],
                        'position' => $values['position'],
                        'title' => $values['title'],
                        'byline' => $values['byline'],
                        'authors' => $values['authors'],
                        'sections' => $values['sections'],
                        'keywords' => $values['keywords'],
                        'references' => $values['references'],
                        'format' => $values['format'],
                        'book_page' => $values['book_page'],
                    ]);
                    $abstract->forceFill(['status' => ConferenceAbstract::DRAFT]);
                    $abstract->save();
                    $created++;
                    if ($values['withheld']) {
                        $withheld++;
                    }
                }

                if ($created > 0) {
                    ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::IMPORTED, null, $locked->id);
                }
            });
        } catch (Throwable $e) {
            // Never the message: it holds the values of the row.
            $this->error('The database refused row '.$current.' ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        $summary = 'Imported '.$created.($created === 1 ? ' abstract as a draft.' : ' abstracts as drafts.').' Skipped '.$skipped.' already imported.'
            .($withheld > 0 ? ' '.$withheld.' withheld '.($withheld === 1 ? 'talk' : 'talks').': no recording can be added.' : '');

        if (! AbstractImportFile::delete() && AbstractImportFile::exists()) {
            $this->error($summary.' The file could not be deleted: delete it now with the file manager.');

            return self::FAILURE;
        }

        $this->info($summary.' The file was deleted from the server. Next: the conference team checks the drafts under Conference, Abstracts, and publishes them.');

        return self::SUCCESS;
    }
}
