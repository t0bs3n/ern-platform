<?php

namespace App\Console\Commands;

use App\Atlas\BuildStatus;
use App\Atlas\ReapplyObjections;
use App\Backup\BeforeRestore;
use App\Backup\BeforeRestoreException;
use App\Backup\SqlDumper;
use App\Backup\UnfinishedRestore;
use App\Conference\DecisionSender;
use App\Conference\ReapplyAbstractTakeDowns;
use App\Conference\ReapplySubmissionDeletions;
use App\Conference\SubmissionNumberFloor;
use App\Database\ReapplyStoppedDigests;
use App\Enums\Role;
use App\Members\ErasureList;
use App\Members\ErasureListException;
use App\Members\MemberSwitches;
use App\Members\MemberSwitchesException;
use App\Members\PrivilegedRoles;
use App\Members\ReapplyEndedMemberships;
use App\Members\TrialRun;
use App\Models\AssemblyVote;
use App\Models\MemberMailing;
use App\Models\RestoreRoleDifference;
use App\Models\SystemValue;
use App\Models\User;
use App\Press\ReapplyPressTakeDowns;
use App\Teaching\ReapplyWithdrawals;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithdrawalRecordException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Puts a backup back into the database (R0-12). On live it refuses unless confirmed with --force.
 * It first saves the current state, so a wrong restore can be undone. Afterwards it runs the
 * clean-up jobs again, so a restore does not bring back data the platform had already deleted, and it applies
 * the list of ended memberships (R1-32) and the withdrawn permissions (R3-32) and the take-downs on abstracts (R4-37) again, and stops every e-mail to all members that was going out (R8-06). It deletes again the submissions and drafts that were deleted after the backup (R5-19), takes every decision out of the sending so that nothing goes out by itself (the final editor presses "Send all saved decisions" again after checking), and never lets a conference's reference number counter go back. It switches saved-search e-mails off again that a member stopped after the backup and takes press headlines down again that an editor took down after it, and sets every running saved search to count "new" from now (R6-10). Press headlines and stop links that ran out of their keeping period since the backup are deleted again (R6-09). From the moment the database is emptied until the restore is complete, a mark outside the database keeps the site closed (R1-62, UnfinishedRestore). Whoever objected to being named in the atlas after the backup is taken out again (R9-14). What a member had switched off (photo on About Us, directory, Discord name) is off again afterwards (R1-63, MemberSwitches). The output is public: it holds numbers, never a member's id or name.
 */
#[Signature('ern:restore-backup {file=latest : The file name in storage/app/backups, or "latest"} {--force : Needed on the live site}')]
#[Description('Replace the database with a backup (refuses on live without --force)')]
class RestoreBackup extends Command
{
    use ConfirmableTrait;

    private const NAME = '/^db-\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$/';

    /** Clean-up steps that ended with an error code. @var list<string> */
    private array $failedCleanUps = [];

    /**
     * One restore at a time. A lost connection to GitHub does not always end the run on the server: a second one would then empty the
     * database while the first one opens the site (R1-62). The lock ends with the process. An upload and going back hold the same lock
     * for their whole run (scripts/server.sh, take_the_lock).
     */
    public function handle(): int
    {
        $lock = @fopen((string) config('ern.restore_lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error($lock === false
                ? 'The lock file of the restore could not be opened. Nothing was changed.'
                : 'Another restore or an upload is still running on the server. Wait ten minutes, then look at the site. Nothing was changed.');

            return self::FAILURE;
        }
        try {
            return $this->restoreBackup();
        } finally {
            fclose($lock);
        }
    }

    private function restoreBackup(): int
    {
        $disk = Storage::disk('backups');
        $file = (string) $this->argument('file');
        // After a failed restore the newest copy can be one of the half-filled database, made by a second try (R1-58).
        // The mark of an unfinished restore (R1-62) counts like the maintenance page, also if something ended that page.
        $mark = app(UnfinishedRestore::class);
        $marked = $mark->exists();
        $closed = app()->isDownForMaintenance();
        $wasDown = $marked || $closed;
        if ($file === 'latest' && $wasDown) {
            $this->error('The site is on the maintenance page, so an earlier restore may have failed. Type the name of the safety copy that its red step named'.($mark->safetyCopy() !== null ? ', '.$mark->safetyCopy() : '').', not "latest".'.($mark->safetyCopy() === null ? ' If its name begins with "unsure-", do not type it: tell Claude.' : '').' Nothing was changed.');

            return self::FAILURE;
        }
        if ($file === 'latest') {
            $file = collect($disk->files())->filter(fn ($f) => preg_match(self::NAME, $f))->sort()->last() ?? '';
        }
        if (! preg_match(self::NAME, $file) || ! $disk->exists($file)) {
            $this->error('There is no such backup. Nothing was changed.');

            return self::FAILURE;
        }

        // The whole file is read once before anything changes: a cut-off backup would otherwise
        // load part of the database and open the site on it. It stays open until it is loaded, so that what was checked is what is
        // loaded: the nightly clean-up can delete an old backup in between (R1-93).
        $in = gzopen($disk->path($file), 'rb');
        try {
            app(SqlDumper::class)->verify($in);
            gzrewind($in);
        } catch (\Throwable) {
            $this->error('The backup '.$file.' is incomplete or damaged. Nothing was changed.');

            return self::FAILURE;
        }

        // Before anything changes: a wrong key or a damaged list stops the restore here.
        $list = app(ErasureList::class);
        $stage = 'ended';
        try {
            $list->assertUsable(forWriting: false);
            $list->entries();
            $stage = 'withdrawn';
            app(WithdrawalRecord::class)->entries();
            app(WithdrawalRecord::class)->abstractEntries();
            app(WithdrawalRecord::class)->submissionEntries();
            app(WithdrawalRecord::class)->searchEntries();
            app(WithdrawalRecord::class)->pressEntries();
            app(WithdrawalRecord::class)->researcherEntries();
        } catch (\Throwable $e) {
            $this->error($this->listProblem($e, $stage));
            if (! str_contains($this->listProblem($e, $stage), 'Nothing was changed')) {
                $this->error('Nothing was changed.');
            }

            return self::FAILURE;
        }

        if (! $this->confirmToProceed('This replaces the whole database of the LIVE site with '.$file.'.')) {
            $this->error('Not confirmed. Nothing was changed.');

            return self::FAILURE;
        }

        // The maintenance page first, so nothing is written between the safety copy and the restore.
        // After a failed restore the site is down on purpose, over a half-filled database: then nothing here may open it (R1-58).
        // On a full disk the command can throw, and its half-written mark can close the site (R1-83).
        $down = rescue(fn () => Artisan::call('down', ['--retry' => 60]), report: false);
        if ($down !== self::SUCCESS || ! app()->isDownForMaintenance()) {
            $this->reopen($wasDown);
            $this->error('The maintenance page could not be shown. Nothing was changed.');

            return self::FAILURE;
        }
        // Before the safety copy, which may stop this run: what members had switched off (R1-63).
        $switches = app(MemberSwitches::class);
        try {
            ['off' => $switchesOff, 'known' => $switchesKnown] = $switches->collect($marked, $closed);
        } catch (\Throwable $e) {
            $this->reopen($wasDown);
            $this->error($this->listProblem($e, 'switches'));
            $this->error('The database was not changed.');

            return self::FAILURE;
        }
        // Without the clean-up: it could delete the old backup that is about to be restored.
        // Only a database without tables has nothing to save. One with tables and without a single member is mostly a new server after a
        // total loss, where the upload has made the tables: its copy must never be named as a way back (R1-86). But somebody can have
        // applied there already, or the settings name a wrong database, so it is saved all the same (R1-92). It gets the name that nothing
        // takes for a backup, like the copy of a site that was down, whose database can be half filled.
        $nothing = false;
        $nobody = false;
        try {
            // Not when an earlier restore stopped after emptying it: the mark knows the way back then.
            $nothing = ! $marked && app(SqlDumper::class)->isEmpty();
            $nobody = ! $nothing && ! $wasDown && (! Schema::hasTable('users') || ! DB::table('users')->exists());
            $had = $disk->files();
            $this->info($nothing ? 'The database has no tables, so there is no current state to save.' : 'Saving the current state first.');
            // A site that was down may have a half-filled database: then the copy gets a name that nothing takes for a backup (R1-65).
            if (! $nothing) {
                Artisan::call('ern:backup-database', ['--no-prune' => true, '--unsure' => $wasDown || $nobody]);
            }
        } catch (\Throwable $e) {
            $this->reopen($wasDown);
            $this->error('The safety copy could not be saved ('.class_basename($e).'). Nothing was changed.');

            return self::FAILURE;
        }
        // The file that was just made, not simply the newest name: a clock that was wrong once can have left a later one.
        $safety = $nothing ? null : collect($disk->files())->diff($had)->filter(fn ($f) => preg_match($wasDown || $nobody ? BackupDatabase::UNSURE_PATTERN : self::NAME, $f))->sort()->last();
        // Without a new file there is no way back, and the database is not emptied (R1-93).
        if (! $nothing && $safety === null) {
            $this->reopen($wasDown);
            $this->error('The safety copy was not found after it was saved. Nothing was changed.');

            return self::FAILURE;
        }
        if ($nobody) {
            // Said now: a second try after a stop makes another copy, and only this one holds what was there.
            $this->info('There is no member in the database. What else is there is saved as '.$safety.'.');
        }

        // The site is down, so the list and the roles are final now.
        $stage = 'ended';
        try {
            $entries = $list->entries();
            $stage = 'withdrawn';
            $withdrawals = app(WithdrawalRecord::class)->entries();
            $abstractLines = app(WithdrawalRecord::class)->abstractEntries();
            $submissionLines = app(WithdrawalRecord::class)->submissionEntries();
            $searchLines = app(WithdrawalRecord::class)->searchEntries();
            $pressLines = app(WithdrawalRecord::class)->pressEntries();
            $researcherLines = app(WithdrawalRecord::class)->researcherEntries();
            $stage = 'before';
            $before = app(BeforeRestore::class)->collect($marked, $closed);
        } catch (\Throwable $e) {
            $this->reopen($wasDown);
            $this->error($this->listProblem($e, $stage));
            $this->error('The database was not changed.'.($wasDown || $nothing ? '' : ' The safety copy '.$safety.' was saved before.'));

            return self::FAILURE;
        }

        // From here on the database is not whole until the end. The mark is written first, so that also a killed restore leaves it (R1-62).
        // If the site was down before without a mark, nobody knows whether the state saved now is a good one.
        try {
            $switches->write($switchesOff, $switchesKnown);
            app(BeforeRestore::class)->write($before);
            // After a total loss the only way on is the backup that is being restored now.
            $mark->begin($nothing || $nobody ? $file : ($wasDown ? null : $safety));
            // Once more, directly before the database is emptied: somebody can have opened the site by hand while the safety copy was written.
            if (Artisan::call('down', ['--retry' => 60]) !== self::SUCCESS || ! app()->isDownForMaintenance()) {
                throw new \RuntimeException('The maintenance page could not be shown.');
            }
        } catch (\Throwable $e) {
            if (! $marked) {
                rescue(fn () => $mark->finish(), report: false);
                rescue(fn () => $switches->delete(), report: false);
                rescue(fn () => app(BeforeRestore::class)->delete(), report: false);
            }
            $this->reopen($wasDown);
            $this->error('The restore could not be prepared ('.class_basename($e).'). The database was not changed.');

            return self::FAILURE;
        }

        try {
            $this->mustRun('db:wipe');
            try {
                app(SqlDumper::class)->restore($in);
            } finally {
                gzclose($in);
            }
            // The rows were written in UTC just now. A backup from before R1-60 still has the old columns: without this line the
            // migration would read them in the server's own zone, and every time would move by an hour or two.
            config(['database.stored_times_zone' => '+00:00']);
            $this->mustRun('migrate');
            // R9-15: the files of the atlas belong to the database of before. New ones are made after the site has opened.
            BuildStatus::close();
            // Before the clean-ups, so that a proposal deleted by rule leaves a unit that is already offline (R3-32).
            $backupTime = CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
            $withdrawn = app(ReapplyWithdrawals::class)($withdrawals, $backupTime);
            // Presenters' agreements withdrawn, abstracts hidden or deleted after the backup (R4-37).
            $abstracts = app(ReapplyAbstractTakeDowns::class)($abstractLines, $backupTime);
            // Submissions and drafts deleted after the backup (R5-13, R5-39), then no decision waits to be sent (R5-19). Both before
            // every clean-up and long before the site comes back: while it is down, the every-minute job does not run.
            $numbersRaised = SubmissionNumberFloor::apply($before['numbers']);
            $submissionsDeleted = app(ReapplySubmissionDeletions::class)($submissionLines, $backupTime);
            DecisionSender::unmarkAfterRestore();
            // Saved-search e-mails stopped and press headlines taken down after the backup (R6-10), then every running saved search counts
            // "new" from now. Before every clean-up (a restored take-down counts its 30 days from its line) and before the site comes back:
            // while it is down, the scheduler starts no digest and no collection.
            $digests = app(ReapplyStoppedDigests::class)($searchLines, $backupTime);
            $press = app(ReapplyPressTakeDowns::class)($pressLines, $backupTime);
            ReapplyStoppedDigests::restartAfterRestore();
            // Who objected to being named in the atlas after the backup (R9-14), before the clean-up of researchers without works.
            $people = app(ReapplyObjections::class)($researcherLines, $backupTime);
            $this->cleanUp('ern:delete-declined-applications');
            $this->cleanUp('ern:clear-expired-email-changes');
            $this->cleanUp('ern:delete-closed-reports');
            // Refused author claims that ran out of their keeping period since the backup (R4-35).
            $this->cleanUp('ern:delete-old-claims');
            // Agenda rows of conferences that ended more than 90 days ago do not come back (R4-14).
            $this->cleanUp('ern:delete-old-agendas');
            $this->cleanUp('auth:clear-resets');
            // Lines that ran out of their keeping period since the backup do not come back (R1-39).
            $this->cleanUp('ern:delete-old-logs');
            // Proposals that ran out of their keeping period since the backup do not come back (R3-26). Their slides stay for 60 days:
            // the backup may not know that a proposal is still in use, and this restore may be undone (R1-65).
            $this->cleanUp('ern:delete-old-proposals', ['--keep-files' => true]);
            // Submissions that ran out of their keeping period since the backup do not come back (R5-18).
            $this->cleanUp('ern:delete-old-submissions');
            // Press headlines and stop links that ran out of their keeping period since the backup do not come back (R6-09).
            // The reapply steps for stopped e-mails and taken-down headlines (R6-10) run earlier, before every clean-up.
            $this->cleanUp('ern:delete-old-press');
            $this->cleanUp('ern:delete-old-stop-links');
            // Researchers who had lost their last work 90 days ago do not come back (R9-08).
            $this->cleanUp('ern:delete-old-researchers');
            // Every saved decision that is not sent, as the final editor will find it (R5-19).
            $unsent = DecisionSender::unsentCount();

            $applicationsDeleted = app(ReapplyEndedMemberships::class)->applications($entries);
            $reapplied = app(ReapplyEndedMemberships::class)($entries);
            // After the ended memberships, whose switches are off already, and before the site comes back (R1-63).
            $switchedOff = $switches->apply($switchesOff);
            $wishes = $switches->applyWishes($switchesOff, $backupTime);
            $hidden = $switches->hideUnknown($switchesOff);
            // The cursor of a mailing that was going out is as old as the backup: going on would send to many members a
            // second time. So every open e-mail to all members is stopped (R8-06, decided by Tobi on 9 December 2026).
            $stoppedMailings = MemberMailing::query()->whereIn('status', MemberMailing::ACTIVE)
                ->update(MemberMailing::stopValues());
            // Old e-mails and lists of members who could not be reached do not come back (R1-65). After the stop: open ones are left alone.
            $this->cleanUp('ern:delete-old-mailings');
            $canceledVotes = $this->cancelOpenVotes();
            $confirmedVotes = $this->confirmClosedVotes();
            $differences = PrivilegedRoles::compare($before['roles'], PrivilegedRoles::snapshot());
            $noAdminLeft = ! $this->anAdminRemains();
            $this->recordRestore($file, $reapplied, $differences);
            $switches->keepMissing($switchesOff);
            // Last: from here on the database is whole. If the mark cannot be deleted, the site stays closed. The list goes only after
            // the mark: the next run needs it as long as the mark is there.
            $mark->finish();
            rescue(fn () => $switches->delete(), report: false);
            rescue(fn () => app(BeforeRestore::class)->delete(), report: false);
        } catch (\Throwable $e) {
            // Never open the site on a half-filled database.
            $this->error('The restore failed ('.class_basename($e).'). The site stays on the maintenance page.');
            $good = $mark->safetyCopy() ?? ($nothing || $nobody ? $file : ($wasDown ? null : $safety));
            $this->error($good !== null
                ? ($good === $file ? 'Restore '.$good.' again.' : 'To go back to the state before, restore '.$good.'.')
                : 'To go back to the state before, restore the safety copy that the first red step named. If its name begins with "unsure-", do not type it: tell Claude.');
            if ($nobody) {
                $this->error('There was no member before. What else was there is saved as '.$safety.'. Tell Claude before you use it.');
            }
            if ($wasDown && ! $nothing) {
                $this->error($marked
                    ? 'The newest copy, '.$safety.', holds the half-filled database. Do not use it.'
                    : 'The newest copy, '.$safety.', may hold a half-filled database. Tell Claude before you use it.');
            }

            return self::FAILURE;
        }

        Artisan::call('up');
        if ($this->failedCleanUps !== []) {
            $this->warn('Data that had run out of its keeping period may be back until the next nightly clean-up. These steps failed: '.implode(', ', $this->failedCleanUps).'. Tell Claude.');
        }
        // Fixed text, nothing from the database (R3-26, security review P4).
        $this->warn('Teaching: changes made after the backup date are lost. Private links that were renewed, speaker addresses that were changed and proposals that were deleted by hand are back as they were. Check them by hand, see docs/DEPLOY.md.');
        $this->info('Ended memberships applied again: '.$reapplied.'. Applications of ended members deleted again: '.$applicationsDeleted.'.');
        $this->warn('Applications that were decided after the backup are open again. Decide them again.');
        if (! $before['known']) {
            $this->warn('The reference numbers and roles of before may not be known. Check every role on the System page, and tell Claude before new submissions come in.');
        }
        $this->info('Switches that members had turned off are off again (photo on About Us, directory, Discord name, messages from members, link to the atlas): '.$switchedOff.' members.');
        $this->info('Requests to end the membership put back: '.$wishes['left'].'. Invitations by post switched on again: '.$wishes['post'].'.');
        if ($wishes['left_again'] + $wishes['post_again'] > 0) {
            $this->warn('From the backup, and not so before the restore: '.$wishes['left_again'].' members marked as leaving, '.$wishes['post_again'].' members with invitations by post. They may have taken it back since. Ask them before you end a membership or send a letter.');
        }
        if ($wishes['left_dropped'] > 0) {
            $this->warn('Members who were marked as leaving before the restore and are not in this backup, although it is newer: '.$wishes['left_dropped'].'. That is right if you undo a wrong restore. Otherwise compare the members with the e-mails about it in the board\'s mailbox.');
        }
        if (! $switchesKnown || $wishes['unknown'] > 0) {
            $this->warn('Requests to end a membership and to get invitations by post may be missing. Compare the members with the e-mails about them in the board\'s mailbox.');
        }
        if (! $switchesKnown) {
            $this->warn('Not all switches that were off before may be known, so something hidden may be visible again. Ask the members to check "My details".');
        }
        if ($hidden > 0) {
            $this->warn('What some members had switched off is lost, so everything of theirs is hidden now: photo on About Us, directory, Discord name, messages from members and link to the atlas. Members changed: '.$hidden.'. Tell the members today to switch on again under "My details" what they want to show.');
        }
        $this->warn('E-mail addresses that members changed after the backup are back to the old ones, and a new password link would go there. Ask the members today to check their address under "My profile".');
        $this->info('E-mails to all members that were going out and are stopped now: '.$stoppedMailings.'. Tell the members again if one is missing.');
        $this->info('Votes that were open in the backup and are canceled now: '.$canceledVotes.'. Hold them again.');
        $this->info('Votes that were closed in the backup are confirmed now with their counts: '.$confirmedVotes.'.');
        $this->warn('General Assembly: results, attendance and changes made after the backup date are lost. If an assembly took place after it, do not hold a vote again. Tell Claude first, see docs/DEPLOY.md.');
        $this->info('Permissions withdrawn again: '.$withdrawn['units'].' units, '.$withdrawn['proposals'].' proposals.');
        $this->info('Presenters\' agreements withdrawn again: '.$abstracts['withdrawn'].'. Abstracts hidden again: '.$abstracts['hidden'].'. Abstracts deleted again: '.$abstracts['deleted'].'.');
        if ($backupTime->lessThan(CarbonImmutable::now('UTC')->subDays(WithdrawalRecord::KEEP_DAYS))) {
            $this->warn('The backup is older than the record of withdrawn permissions. Ask the lecture team which speakers withdrew a permission and check those units.');
            $this->warn('The backup is older than the record of withdrawn agreements and hidden abstracts. Ask the conference team which presenters withdrew their agreement and which abstracts were hidden or deleted, and check those abstracts.');
            $this->warn('The backup is older than the record of deleted submissions. Ask the admins which submissions they deleted on request, and delete them again.');
            $this->warn('The backup is older than the record of objections to the atlas. Compare the people with the board\'s mailbox and take everybody out again who objected.');
            $this->warn('The backup is older than the record of stopped saved-search e-mails and taken-down press headlines. Ask the editors which headlines they took down and take them down again. A member who gets an unwanted saved-search e-mail can stop it with the link in that e-mail.');
        }
        if ($noAdminLeft) {
            $this->warn('No admin is left. Run "Create the first admin".');
        }
        $this->info('Submissions deleted again: '.$submissionsDeleted.'. Decisions waiting to be sent: '.$unsent.' (press Send again after checking).');
        $this->info('Saved-search e-mails stopped again: '.$digests['searches'].' searches, '.$digests['members'].' members. Press headlines taken down again: '.$press.'.');
        $this->warn('Press and saved searches: changes made after the backup date are lost. Headlines shown, left out or collected after it, and press sources added, changed or removed after it, are back as they were: the editors check "Press headlines" and "Press sources" before the next collection at 05:30 UTC. Saved searches made or switched on after it are gone or off again. Links in saved-search e-mails sent after it no longer work. See docs/DEPLOY.md.');
        $this->info('Objections to the atlas applied again: '.$people['objected'].'. Objections that found nobody: '.$people['missing'].'. People to check again: '.$people['undecided'].'.');
        if ($people['missing'] > 0) {
            $this->warn('Some objections belong to people who are not in this backup: they came in after it, or they had been separated from somebody after it. Then their works may be back under the other name. See docs/DEPLOY.md today.');
        }
        // Always: whoever came in as objected after the backup is not counted above, because no line was written.
        $this->warn('Do not import the people file again before everybody who objected is marked in it, see docs/DEPLOY.md.');
        $this->warn('Atlas: changes made after the backup date are lost. Imports, reviews, separated works and people who were released are back as they were. A person\'s row that an admin deleted is back too: delete it again. See docs/DEPLOY.md.');
        $this->info('Reference number counters kept from before the restore: '.$numbersRaised.'.');
        $this->warn('Submissions: changes made after the backup date are lost. Submissions, drafts and revisions sent after it are gone, and their authors must send them again. Decisions sent after it are unsent again, and the links in those e-mails no longer work. Renewed links, changed addresses, reviews, handed-back reviews and declared conflicts are back as they were. The final editor checks every saved decision before pressing Send again, see docs/DEPLOY.md.');
        $this->info('Members whose roles differ from before the restore: '.count($differences).'. Admins see them on the System page.');
        $this->info($nothing ? 'Restored '.$file.'. The database had no tables before it.' : ($nobody
            ? 'Restored '.$file.'. There were no members before it. What else was there, for example an application, is saved as '.$safety.', and "latest" never takes it. Tell Claude if you need it.' : ($wasDown
            ? 'Restored '.$file.'. The state before this restore may be half filled. It is saved as '.$safety.', and "latest" never takes it. Tell Claude before you use it.'
            : 'Restored '.$file.'. The state before the restore is saved as '.$safety.'.')));

        return self::SUCCESS;
    }

    /** A step without which the database is not whole: its error code counts as a failure, not only an exception. */
    private function mustRun(string $command): void
    {
        if (Artisan::call($command, ['--force' => true]) !== self::SUCCESS) {
            throw new \RuntimeException('The step '.$command.' failed.');
        }
    }

    /** A clean-up runs again every day by itself, so its error code does not keep the site closed. It is said at the end. @param array<string, bool> $options */
    private function cleanUp(string $command, array $options = []): void
    {
        if (Artisan::call($command, $options) !== self::SUCCESS) {
            $this->failedCleanUps[] = $command;
        }
    }

    /** Ends the maintenance page after a stop that changed nothing, unless the site was down before this run started. */
    private function reopen(bool $wasDown): void
    {
        if ($wasDown) {
            $this->warn('The site was on the maintenance page before and stays there: an earlier restore may have left it half filled.');

            return;
        }
        Artisan::call('up');
    }

    /**
     * A vote that was open in the backup has no ballots and no voter rows there (the backup leaves them out), so the members
     * who voted could vote again and the count could be wrong. It is canceled (R8-11, decided by Tobi on 9 December 2026), and
     * the rest of the secret record of every vote (voters, ballots, exclusions) is deleted with it. A vote that was closed in the
     * backup keeps its counts and is confirmed (see below). Returns the number of votes canceled. No name, no wording.
     */
    private function cancelOpenVotes(): int
    {
        return DB::transaction(function (): int {
            $open = DB::table('assembly_votes')->where('status', AssemblyVote::OPEN)->pluck('id')->all();
            if ($open !== []) {
                DB::table('assembly_voters')->whereIn('vote_id', $open)->delete();
                DB::table('assembly_ballots')->whereIn('vote_id', $open)->delete();
                DB::table('assembly_vote_exclusions')->whereIn('vote_id', $open)->delete();
                DB::table('assembly_votes')->whereIn('id', $open)->update(['status' => AssemblyVote::CANCELED, 'updated_at' => now()]);
            }

            return count($open);
        });
    }

    /**
     * A vote that was closed but not confirmed in the backup cannot be confirmed by counting: its ballots are not in the backup, so
     * "Confirm the result" would find no ballots and refuse for good, and the assembly could never end (R8-14, decided by Tobi on
     * 9 December 2026: "restore confirms it"). It is confirmed here with the counts written at closing, without a recount. Its
     * exclusions and any voter or ballot rows are deleted, confirmed_at is now and confirmed_by stays empty (nobody confirmed it).
     * Returns the number of votes confirmed. No name, no wording.
     */
    private function confirmClosedVotes(): int
    {
        return DB::transaction(function (): int {
            $closed = DB::table('assembly_votes')->where('status', AssemblyVote::CLOSED)->pluck('id')->all();
            if ($closed !== []) {
                DB::table('assembly_voters')->whereIn('vote_id', $closed)->delete();
                DB::table('assembly_ballots')->whereIn('vote_id', $closed)->delete();
                DB::table('assembly_vote_exclusions')->whereIn('vote_id', $closed)->delete();
                DB::table('assembly_votes')->whereIn('id', $closed)->update([
                    'status' => AssemblyVote::CONFIRMED, 'confirmed_at' => now(), 'confirmed_by' => null, 'updated_at' => now(),
                ]);
            }

            return count($closed);
        });
    }

    /** A fixed text for a list that could not be read. Never the message of an unknown error: it can hold a path. */
    private function listProblem(\Throwable $e, string $stage): string
    {
        if ($e instanceof ErasureListException || $e instanceof WithdrawalRecordException || $e instanceof MemberSwitchesException || $e instanceof BeforeRestoreException) {
            return $e->getMessage();
        }

        return match ($stage) {
            'withdrawn' => 'The list of withdrawn permissions could not be read. Nothing was changed. Tell the person who maintains the platform.',
            'switches' => 'The switches that members had turned off could not be read.',
            'before' => 'The reference number counters or the roles of the members could not be read.',
            default => 'The list of ended memberships could not be read.',
        };
    }

    /**
     * What the System page shows about the last restore. Ids and role words only.
     *
     * @param  array<int, array{before: string, after: string}>  $differences
     */
    private function recordRestore(string $file, int $reapplied, array $differences): void
    {
        $existing = User::query()->whereIn('id', array_keys($differences))->pluck('id')->all();

        DB::transaction(function () use ($file, $reapplied, $differences, $existing) {
            RestoreRoleDifference::query()->delete();
            foreach ($differences as $id => $roles) {
                // A member made after the backup no longer exists: counted in the output, nothing to check on the page.
                if (in_array($id, $existing, true)) {
                    (new RestoreRoleDifference)->forceFill([
                        'member_id' => $id, 'roles_before' => $roles['before'], 'roles_after' => $roles['after'], 'created_at' => now(),
                    ])->save();
                }
            }
            // The database is not the one that a trial run has seen (R1-92).
            TrialRun::forgetAll();
            SystemValue::put(SystemValue::LAST_RESTORE_AT, now()->utc()->toIso8601String());
            SystemValue::put(SystemValue::LAST_RESTORE_FILE, $file);
            SystemValue::put(SystemValue::LAST_RESTORE_REAPPLIED, (string) $reapplied);
        });
    }

    /** Whether an approved member holds the admin role. Numbers only: nobody is named. */
    private function anAdminRemains(): bool
    {
        return User::query()->whereNotNull('approved_at')->whereNull('membership_ended_at')
            ->whereIn('id', DB::table('user_roles')->where('role', Role::Admin->value)->select('user_id'))
            ->exists();
    }
}
