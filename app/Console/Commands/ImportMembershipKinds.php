<?php

namespace App\Console\Commands;

use App\Console\Concerns\NotesTrialRuns;
use App\Console\Concerns\RunsOnLiveOnly;
use App\Members\MemberImportException;
use App\Members\MembershipKind;
use App\Members\MembershipKindsFile;
use App\Members\TrialRun;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sets the kind of membership (and the honorary mark) of the members on the live site from the board's file
 * (R8-02). Started only by the GitHub workflow "Set kinds of membership", against the file Tobi placed there
 * himself (MembershipKindsFile::PATH).
 *
 * All rows or none. Members that are not in the file stay as they are. The output holds counts, row numbers and
 * fixed words: never a name, an address, a cell or a column's text. Nothing is written to the log file.
 */
#[Signature('ern:import-membership-kinds {--dry-run : Check the file and report, write nothing}')]
#[Description('Set the kinds of membership from the CSV file of the board on the live server')]
class ImportMembershipKinds extends Command
{
    use NotesTrialRuns, RunsOnLiveOnly;

    private const LIST_CAP = 50;

    public function handle(): int
    {
        if ($this->refusesOutsideLive()) {
            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        // A database error would print the values of the query (addresses), so only fixed texts and the class
        // name are shown.
        try {
            if ($dry) {
                TrialRun::forget(MembershipKindsFile::PATH);
            }
            $file = MembershipKindsFile::read();
            $would = $file['problems'] === [] ? $this->wouldChange($file['rows']) : 0;
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (Throwable $e) {
            $this->error('The database or the file could not be used ('.class_basename($e).'). Nothing was changed.');

            return self::FAILURE;
        }

        if ($dry) {
            $this->line('Trial run: nothing was written.');
        }
        $this->report($file, $dry ? $would : null);

        if ($file['problems'] !== []) {
            $this->error('Fix the rows above in the spreadsheet, place the file again and start with a trial run. Nothing was changed.');

            return self::FAILURE;
        }
        if ($dry) {
            return $this->noteTrialRun(MembershipKindsFile::PATH) ? self::SUCCESS : self::FAILURE;
        }
        if ($file['rows'] === []) {
            $this->error('The file has no rows. Nothing was changed.');

            return self::FAILURE;
        }

        return $this->apply($file);
    }

    /** @param  array<int, array{email: string, kind: string, honorary: string, id: int}>  $rows */
    private function wouldChange(array $rows): int
    {
        $count = 0;
        foreach ($rows as $values) {
            $member = User::find($values['id']);
            if ($member !== null && $this->differs($member, $values)) {
                $count++;
            }
        }

        return $count;
    }

    /** @param  array{email: string, kind: string, honorary: string, id: int}  $values */
    private function differs(User $member, array $values): bool
    {
        return $member->membership_kind?->value !== $values['kind']
            || ($values['honorary'] !== MembershipKindsFile::KEEP && $member->honorary !== ($values['honorary'] === 'yes'));
    }

    /** @param  array{rows: array<int, array{email: string, kind: string, honorary: string, id: int}>, problems: array<int, string>, empty: int, records: int}  $file */
    private function report(array $file, ?int $would): void
    {
        $this->line('Rows read: '.$file['records']);
        $ordinary = count(array_filter($file['rows'], fn ($r) => $r['kind'] === MembershipKind::Ordinary->value));
        $this->line('Ready: '.count($file['rows']).' ('.$ordinary.' ordinary, '.(count($file['rows']) - $ordinary).' extraordinary)');
        if ($would !== null && $file['problems'] === []) {
            $this->line('Would change: '.$would);
        }
        if ($file['empty'] > 0) {
            $this->line('Empty rows skipped: '.$file['empty']);
        }
        $this->line('Problems: '.count($file['problems']));
        foreach (array_slice($file['problems'], 0, self::LIST_CAP, true) as $row => $reason) {
            $this->line('Row '.$row.': '.$reason);
        }
        if (count($file['problems']) > self::LIST_CAP) {
            $this->line('and '.(count($file['problems']) - self::LIST_CAP).' more');
        }
    }

    /** @param  array{rows: array<int, array{email: string, kind: string, honorary: string, id: int}>, problems: array<int, string>, empty: int, records: int}  $file */
    private function apply(array $file): int
    {
        $current = 0;
        $changed = 0;

        try {
            DB::transaction(function () use ($file, &$current, &$changed) {
                if (! TrialRun::use(MembershipKindsFile::PATH)) {
                    throw new MemberImportException(TrialRun::MISSING);
                }
                foreach ($file['rows'] as $number => $values) {
                    $current = $number;
                    // Locked, and checked again: the member may have been ended since the file was read.
                    $member = User::whereKey($values['id'])->whereNotNull('approved_at')->whereNull('membership_ended_at')->lockForUpdate()->first();
                    if ($member === null) {
                        throw new ImportRowRefused('no member with this e-mail address');
                    }
                    if (! $this->differs($member, $values)) {
                        continue;
                    }

                    $kindChanged = $member->membership_kind?->value !== $values['kind'];
                    $honoraryChanged = $values['honorary'] !== MembershipKindsFile::KEEP && $member->honorary !== ($values['honorary'] === 'yes');
                    $member->forceFill([
                        'membership_kind' => MembershipKind::from($values['kind']),
                        'honorary' => $honoraryChanged ? $values['honorary'] === 'yes' : $member->honorary,
                    ])->save();
                    if ($kindChanged) {
                        MemberAdminLog::write(MemberAdminLog::KIND_SET, null, $member->id, null, $values['kind']);
                    }
                    if ($honoraryChanged) {
                        MemberAdminLog::write($values['honorary'] === 'yes' ? MemberAdminLog::HONORARY_SET : MemberAdminLog::HONORARY_REMOVED, null, $member->id);
                    }
                    $changed++;
                }

                // Past the rows: an error from here on (the closing log line, the commit) is not a row's.
                $current = 0;
                MemberAdminLog::write(MemberAdminLog::KINDS_IMPORTED, null, null, null, 'rows:'.count($file['rows']));
            });
        } catch (MemberImportException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } catch (ImportRowRefused $e) {
            $this->error('Row '.$current.': '.$e->getMessage().'. Nothing was changed.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // Never the message: it holds the values of the row.
            $this->error($current > 0
                ? 'The database refused row '.$current.' ('.class_basename($e).'). Nothing was changed.'
                : 'The database refused the change ('.class_basename($e).'). Nothing was changed.');

            return self::FAILURE;
        }

        $unchanged = count($file['rows']) - $changed;
        $this->line('Changed: '.$changed.'. Unchanged: '.$unchanged.'.');
        if (! MembershipKindsFile::delete() && MembershipKindsFile::exists()) {
            $this->error('Set the kinds. '.MembershipKindsFile::leftBehind());

            return self::FAILURE;
        }

        $this->info('Set the kinds of membership: '.$changed.' changed, '.$unchanged.' unchanged. The file was deleted from the server.');

        return self::SUCCESS;
    }
}
