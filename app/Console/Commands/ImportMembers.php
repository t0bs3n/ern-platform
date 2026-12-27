<?php

namespace App\Console\Commands;

use App\Console\Concerns\NotesTrialRuns;
use App\Console\Concerns\RunsOnLiveOnly;
use App\Enums\Role;
use App\Members\MemberImportException;
use App\Members\MemberImportFile;
use App\Members\MembershipKind;
use App\Members\TrialRun;
use App\Models\MemberAdminLog;
use App\Models\SystemValue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Brings the members of the old member list into the platform (R1-19). Started only by the GitHub workflow
 * "Import members", on the live site, against the file Tobi placed there himself (MemberImportFile::PATH).
 *
 * All rows or none, and once only. Members are created approved, without a password and not in the directory.
 * The output holds counts, row numbers and fixed words: never a name, an address, a cell or a column's text.
 * No mail is sent here: the invitations are a second command.
 */
#[Signature('ern:import-members {--dry-run : Check the file and report, write nothing}')]
#[Description('Import the members of the old member list from the CSV file on the live server')]
class ImportMembers extends Command
{
    use NotesTrialRuns, RunsOnLiveOnly;

    private const LIST_CAP = 50;

    public function handle(): int
    {
        if ($this->refusesOutsideLive()) {
            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        // A database error would print the values of the query (up to 500 addresses), so only fixed texts and the
        // class name are shown, and nothing goes to the log.
        try {
            $done = SystemValue::time(SystemValue::MEMBERS_IMPORTED_AT);
            if ($done !== null) {
                // A second file could bring back a member whose membership was ended: the address is gone from
                // that row, so no duplicate check could see it.
                $gone = MemberImportFile::delete() && ! MemberImportFile::exists();
                $this->error('The members were imported on '.$done->toDateString().' already. The import runs once.'
                    .($gone ? ' The file was deleted.' : ' The file could not be deleted: delete it now with the file manager.'));

                return self::FAILURE;
            }

            if ($dry) {
                TrialRun::forget(MemberImportFile::PATH);
            }
            $file = MemberImportFile::read();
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
        $this->report($file);

        if ($file['problems'] !== []) {
            $this->error($dry ? 'Fix the rows above in the spreadsheet, place the file again and start with a trial run.'
                : 'Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was imported.');

            return self::FAILURE;
        }
        // The import runs once, so an empty list must not use it up (R1-66).
        if ($file['rows'] === []) {
            $this->error('The file has no new member. Nothing was imported, and the import can still be run.');

            return self::FAILURE;
        }
        if ($dry) {
            return $this->noteTrialRun(MemberImportFile::PATH, MemberImportFile::plan($file['rows'])) ? self::SUCCESS : self::FAILURE;
        }

        return $this->import($file);
    }

    /** @param  array{rows: array<int, array<string, ?string>>, problems: array<int, string>, existing: list<int>, empty: int, records: int}  $file */
    private function report(array $file): void
    {
        $this->line('Rows read: '.$file['records']);
        $this->line('Ready to import: '.count($file['rows']));
        if ($file['empty'] > 0) {
            $this->line('Empty rows skipped: '.$file['empty']);
        }
        if ($file['existing'] !== []) {
            $this->line('Already on the platform (skipped): rows '.$this->numbers($file['existing']));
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

    /** @param  array{rows: array<int, array<string, ?string>>, problems: array<int, string>, existing: list<int>, empty: int, records: int}  $file */
    private function import(array $file): int
    {
        $now = CarbonImmutable::now();
        $current = 0;
        $created = [];

        try {
            DB::transaction(function () use ($file, $now, &$current, &$created) {
                if (! TrialRun::use(MemberImportFile::PATH, MemberImportFile::plan($file['rows']))) {
                    throw new MemberImportException(TrialRun::refusal(MemberImportFile::PATH));
                }
                // A plain insert first: a second run at the same moment fails on the key and rolls back.
                SystemValue::create(['key' => SystemValue::MEMBERS_IMPORTED_AT, 'value' => $now->toDateString()]);

                foreach ($file['rows'] as $number => $values) {
                    $current = $number;
                    $email = Str::lower(trim($values['email']));

                    // The database may treat two addresses as equal that PHP does not (utf8mb4_unicode_ci: "ß" and "ss").
                    $hit = User::where('email', $email)->value('id');
                    if ($hit !== null) {
                        if (isset($created[$hit])) {
                            throw new ImportRowRefused('same e-mail address as row '.$created[$hit]);
                        }
                        // Approved or changed since the file was read. The trial run has shown this row as a new member, and the
                        // import runs once: it must not be used up with less than that (R1-93).
                        throw new ImportRowRefused('this address is on the platform since a moment ago. Start again with a trial run');
                    }

                    $since = $values['member_since'] === null ? $now : CarbonImmutable::createFromFormat('!Y-m-d', $values['member_since'], 'UTC');
                    $kind = $values['kind'] === null ? null : MembershipKind::from($values['kind']);
                    $honorary = $values['honorary'] === 'yes';
                    $member = (new User)->forceFill([
                        'first_name' => $values['first_name'],
                        'last_name' => $values['last_name'],
                        'slug' => User::uniqueSlug($values['first_name'], $values['last_name']),
                        'email' => $email,
                        'password' => null,
                        'institution' => $values['institution'],
                        'country' => $values['country'],
                        'city' => $values['city'],
                        'career_stage' => $values['career_stage'],
                        'interests' => $values['interests'],
                        'orcid' => $values['orcid'],
                        'discord_name' => $values['discord_name'],
                        'membership_kind' => $kind,
                        'honorary' => $honorary,
                        'listed_in_directory' => false,
                        'open_to_collaboration' => false,
                        'show_discord_in_directory' => false,
                        'approved_at' => $since,
                        'imported_at' => $now,
                    ]);
                    $member->save();
                    $member->giveRole(Role::Member);
                    if ($kind !== null) {
                        MemberAdminLog::write(MemberAdminLog::KIND_SET, null, $member->id, null, $kind->value);
                    }
                    if ($honorary) {
                        MemberAdminLog::write(MemberAdminLog::HONORARY_SET, null, $member->id);
                    }
                    $created[$member->id] = $number;
                }

                MemberAdminLog::write(MemberAdminLog::MEMBERS_IMPORTED, null, null, null, 'rows:'.count($created));
            });
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (ImportRowRefused $e) {
            $this->error('Row '.$current.': '.$e->getMessage().'. Nothing was imported.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // Never the message: it holds the values of the row.
            $this->error('The database refused row '.$current.' ('.class_basename($e).'). Nothing was imported.');

            return self::FAILURE;
        }

        if (! MemberImportFile::delete() && MemberImportFile::exists()) {
            $this->error('Imported '.count($created).' members. '.MemberImportFile::leftBehind());

            return self::FAILURE;
        }

        $this->info('Imported '.count($created).' members. Skipped '.count($file['existing']).' already on the platform. The file was deleted from the server. Next: send the invitations.');

        return self::SUCCESS;
    }
}
