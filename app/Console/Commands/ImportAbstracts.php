<?php

namespace App\Console\Commands;

use App\Conference\AbstractImportFile;
use App\Conference\ImportPlaceRefused;
use App\Conference\ImportPlaces;
use App\Console\Concerns\NotesTrialRuns;
use App\Console\Concerns\RunsOnLiveOnly;
use App\Members\MemberImportException;
use App\Members\TrialRun;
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
    use NotesTrialRuns, RunsOnLiveOnly;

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
        $dry = (bool) $this->option('dry-run');
        try {
            if ($dry) {
                TrialRun::forget(AbstractImportFile::PATH);
            }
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

        if ($dry) {
            $this->line('Trial run: nothing was written.');
        }
        $this->report($file, $conference->program_published_at !== null);

        if ($file['problems'] !== []) {
            $this->error($dry ? 'Fix the rows above in the spreadsheet, place the file again and start with a trial run.'
                : 'Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was imported.');

            return self::FAILURE;
        }
        if ($dry) {
            return $this->noteTrialRun(AbstractImportFile::PATH, AbstractImportFile::plan($conference, $file)) ? self::SUCCESS : self::FAILURE;
        }

        return $this->import($conference, $file);
    }

    /** @param  array<string, mixed>  $file */
    private function report(array $file, bool $public): void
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
        if ($file['places'] > 0) {
            $this->line('To place in the program: '.self::program(['talks' => $file['places'], 'rooms' => $file['rooms'], 'sessions' => $file['sessions']]));
        }
        if ($file['late'] !== []) {
            $this->line('Here already, placed now: rows '.$this->numbers(array_keys($file['late'])));
        }
        if ($file['already'] > 0) {
            $this->line('In the program already (place not changed): '.$file['already']);
        }
        if ($public && $file['places'] > 0) {
            $this->line('The program of this conference is public: a placed talk shows at once if its abstract is published, otherwise as soon as it is.');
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

    /** @param  array{talks: int, rooms: int, sessions: int}  $counts */
    private static function program(array $counts): string
    {
        $say = fn (int $count, string $word) => $count.' '.$word.($count === 1 ? '' : 's');

        return $say($counts['talks'], 'talk').', '.$say($counts['rooms'], 'new room').', '.$say($counts['sessions'], 'new session');
    }

    /** @param  list<int>  $rows */
    private function numbers(array $rows): string
    {
        $text = implode(', ', array_slice($rows, 0, self::LIST_CAP));

        return count($rows) > self::LIST_CAP ? $text.' and '.(count($rows) - self::LIST_CAP).' more' : $text;
    }

    /** @param  array<string, mixed>  $file */
    private function import(Conference $conference, array $file): int
    {
        $current = 0;
        $created = 0;
        $withheld = 0;
        $skipped = count($file['existing']);
        $program = ['talks' => 0, 'rooms' => 0, 'sessions' => 0];

        try {
            DB::transaction(function () use ($conference, $file, &$current, &$created, &$withheld, &$skipped, &$program) {
                // Lock first, then look again, then compare with the trial run (R1-94): the team can have changed something since
                // this command read the file. In MySQL no plain read may come before the locks, or it fixes what is seen later. A second run at the same moment waits here, then finds the note used up.
                $locked = Conference::query()->whereKey($conference->id)->lockForUpdate()->firstOrFail();
                // The times of the file were read in the conference's time zone.
                if ($locked->timezone !== $conference->timezone) {
                    throw new MemberImportException('The time zone of the conference was changed at the same moment. Nothing was imported. Start again with a trial run.');
                }
                $locked->sessions()->reorder('id')->lockForUpdate()->pluck('id');
                $locked->rooms()->reorder('id')->lockForUpdate()->pluck('id');
                $locked->abstracts()->orderBy('id')->lockForUpdate()->pluck('id');
                $file = AbstractImportFile::read($locked);
                if ($file['problems'] !== []) {
                    throw new ImportPlaceRefused(array_key_first($file['problems']), reset($file['problems']));
                }
                if (! TrialRun::use(AbstractImportFile::PATH, AbstractImportFile::plan($locked, $file))) {
                    throw new MemberImportException(TrialRun::refusal(AbstractImportFile::PATH));
                }
                $created = 0;
                $withheld = 0;
                $skipped = count($file['existing']);
                $talks = [];

                foreach ($file['rows'] as $number => $values) {
                    $current = $number;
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
                    if ($values['place'] !== null) {
                        $talks[$number] = ['place' => $values['place'], 'abstract' => $abstract];
                    }
                    if ($values['withheld']) {
                        $withheld++;
                    }
                }

                // Abstracts that are here already get their place only; their text is the team's.
                $here = $locked->abstracts()->whereKey($file['late_ids'])->get()->keyBy('id');
                foreach ($file['late_ids'] as $number => $id) {
                    $talks[$number] = ['place' => $file['late'][$number]['place'], 'abstract' => $here[$id]];
                }
                ksort($talks);
                $program = ImportPlaces::save($locked, $talks, $current);
                // A session or room renamed in this very moment: the talk would stand in a second one of the old name (R1-93).
                if ([$program['rooms'], $program['sessions']] !== [$file['rooms'], $file['sessions']]) {
                    throw new MemberImportException(TrialRun::CHANGED);
                }

                if ($created > 0 || $program['talks'] > 0) {
                    ContentLog::write(ContentLog::KIND_CONFERENCE, ContentLog::IMPORTED, null, $locked->id);
                }
            });
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (ImportPlaceRefused $e) {
            $this->error('Row '.$e->row.': '.$e->reason.'. Nothing was imported.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // Never the message: it holds the values of the row.
            $this->error('The database refused row '.$current.' ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        $summary = 'Imported '.$created.($created === 1 ? ' abstract as a draft.' : ' abstracts as drafts.').' Skipped '.$skipped.' already imported.'
            .($withheld > 0 ? ' '.$withheld.' withheld '.($withheld === 1 ? 'talk' : 'talks').': no recording can be added.' : '')
            .($program['talks'] > 0 ? ' Placed in the program: '.self::program($program).'.' : '');

        if (! AbstractImportFile::delete() && AbstractImportFile::exists()) {
            $this->error($summary.' '.AbstractImportFile::leftBehind());

            return self::FAILURE;
        }

        $this->info($summary.' The file was deleted from the server. Next: the conference team checks the drafts under Conference, Abstracts, and publishes them.');

        return self::SUCCESS;
    }
}
