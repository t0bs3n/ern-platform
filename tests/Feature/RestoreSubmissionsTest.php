<?php

namespace Tests\Feature;

use App\Conference\DecisionSender;
use App\Conference\SubmissionNumber;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\RestoreRoleDifference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\SystemValue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/**
 * R5-19: a restore deletes again the submissions and drafts that were deleted after the backup, takes every decision out of the
 * sending, and never lets a reference number counter go back. The clock is pinned to 1 December 2028, 12:00 UTC (the backup is made at
 * that time). Invented people and addresses only. The restore runs the real commands on the test database.
 */
class RestoreSubmissionsTest extends TestCase
{
    use ChangesSubmissionContact;
    use DatabaseMigrations;

    private const FIXED_WARNING = 'Submissions: changes made after the backup date are lost. Submissions, drafts and revisions sent after it are gone, and their authors must send them again. Decisions sent after it are unsent again, and the links in those e-mails no longer work. Renewed links, changed addresses, reviews, handed-back reviews and declared conflicts are back as they were. The final editor checks every saved decision before pressing Send again, see docs/DEPLOY.md.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->setUpContact();
    }

    private function backup(): string
    {
        $this->artisan('ern:backup-database')->assertSuccessful();

        return collect(Storage::disk('backups')->files())->sort()->last();
    }

    private function restore(string $file): string
    {
        $this->travel(1)->minutes();
        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        return $buffer->fetch();
    }

    private function recordFile(): string
    {
        return config('ern.withdrawal_folder').'/submissions-2028-12.txt';
    }

    private function record(): string
    {
        return is_file($this->recordFile()) ? (string) file_get_contents($this->recordFile()) : '';
    }

    /** Writes lines by hand, to place them at an exact time. @param list<array{0: int, 1: Submission}> $lines time, submission */
    private function writeLines(array $lines): void
    {
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), collect($lines)->map(fn (array $l) => $l[0].' submission '.$l[1]->id.' '.$l[1]->created_at->getTimestamp().' deleted')->implode("\n")."\n");
    }

    private function backupTime(string $file): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
    }

    private function deleteAsAdmin(Submission $submission): void
    {
        $this->sure()->delete($this->base($submission))->assertRedirect()->assertSessionHas('status', 'The submission is deleted.');
        $this->app['auth']->forgetGuards();
    }

    public function test_a_submission_an_admin_deleted_after_the_backup_is_deleted_again(): void
    {
        $other = $this->another();
        $this->finished();
        $this->openReview();
        $this->saved('accept');
        $abstract = ConferenceAbstract::factory()->create(['conference_id' => $this->conference->id]);
        $this->submission->forceFill(['conference_abstract_id' => $abstract->id, 'abstract_made_at' => now()])->save();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->deleteAsAdmin($this->submission);
        $this->assertFalse(Submission::query()->whereKey($this->submission->id)->exists());

        $output = $this->restore($file);

        $this->assertFalse(Submission::query()->whereKey($this->submission->id)->exists());
        $this->assertSame(0, SubmissionReview::query()->where('submission_id', $this->submission->id)->count());
        $this->assertSame(0, SubmissionDecision::query()->where('submission_id', $this->submission->id)->count());
        $this->assertTrue(ConferenceAbstract::query()->whereKey($abstract->id)->exists());
        $this->assertTrue(Submission::query()->whereKey($other->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 1.', $output);
    }

    public function test_a_draft_the_author_deleted_after_the_backup_is_deleted_again(): void
    {
        $token = 'DraftTokenDraftTokenDraftTokenDraftTokenDraftTok';
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token), 'email' => 'wren.draft@example.test']);
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->post('/submissions/'.$token, ['do' => 'delete-now'])->assertOk()->assertSee('The draft is deleted.');
        $this->assertFalse(Submission::query()->whereKey($draft->id)->exists());
        $this->assertStringContainsString(' submission '.$draft->id.' '.$draft->created_at->getTimestamp().' deleted', $this->record());

        $output = $this->restore($file);

        $this->assertFalse(Submission::query()->whereKey($draft->id)->exists());
        $this->assertTrue(Submission::query()->whereKey($this->submission->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 1.', $output);
    }

    public function test_a_deletion_before_the_backup_changes_nothing(): void
    {
        $other = $this->another();
        $file = $this->backup();
        // Six minutes before the backup: older than the margin of five minutes.
        $this->writeLines([[$this->backupTime($file)->subMinutes(6)->getTimestamp(), $other]]);

        $output = $this->restore($file);

        $this->assertTrue(Submission::query()->whereKey($other->id)->exists());
        $this->assertTrue(Submission::query()->whereKey($this->submission->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 0.', $output);
    }

    public function test_a_deletion_within_the_margin_before_the_backup_is_applied(): void
    {
        $other = $this->another();
        $file = $this->backup();
        $this->writeLines([[$this->backupTime($file)->subMinutes(4)->getTimestamp(), $other]]);

        $output = $this->restore($file);

        $this->assertFalse(Submission::query()->whereKey($other->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 1.', $output);
    }

    public function test_a_row_with_another_creation_time_is_left_alone(): void
    {
        $other = $this->another();
        $file = $this->backup();
        $at = $this->backupTime($file)->addMinutes(2)->getTimestamp();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), $at.' submission '.$other->id.' '.($other->created_at->getTimestamp() + 1).' deleted'."\n");

        $output = $this->restore($file);

        $this->assertTrue(Submission::query()->whereKey($other->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 0.', $output);
        $this->assertSame(0, ContentLog::query()->where('kind', ContentLog::KIND_SUBMISSION)->where('action', ContentLog::DELETED)->count());
    }

    public function test_a_line_for_a_missing_row_changes_nothing(): void
    {
        $file = $this->backup();
        $at = $this->backupTime($file)->addMinutes(2)->getTimestamp();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), $at.' submission 99999 '.$at.' deleted'."\n");

        $output = $this->restore($file);

        $this->assertSame(1, Submission::query()->count());
        $this->assertStringContainsString('Submissions deleted again: 0.', $output);
        $this->assertSame(0, ContentLog::query()->where('kind', ContentLog::KIND_SUBMISSION)->count());
    }

    public function test_a_submission_without_a_line_stays(): void
    {
        $this->saved('accept');
        $other = $this->another();
        $file = $this->backup();
        $this->writeLines([[$this->backupTime($file)->addMinutes(2)->getTimestamp(), $other]]);
        $before = DB::table('submissions')->where('id', $this->submission->id)->get()->toJson();

        $this->restore($file);

        $this->assertFalse(Submission::query()->whereKey($other->id)->exists());
        $this->assertSame($before, DB::table('submissions')->where('id', $this->submission->id)->get()->toJson());
        $this->assertSame(1, SubmissionDecision::query()->count());
    }

    public function test_the_re_delete_writes_a_log_line_with_the_id_only_and_no_actor(): void
    {
        $other = $this->another();
        $file = $this->backup();
        $this->writeLines([[$this->backupTime($file)->addMinutes(2)->getTimestamp(), $other]]);

        $this->restore($file);

        $line = ContentLog::query()->where('kind', ContentLog::KIND_SUBMISSION)->where('action', ContentLog::DELETED)->sole();
        $this->assertNull($line->actor_id);
        $this->assertSame($other->id, $line->item_id);
        $this->assertStringNotContainsString('Invented', json_encode($line->toArray()));
        // The record is only read: it holds the one line it had.
        $this->assertSame(1, substr_count($this->record(), "\n"));
    }

    public function test_waiting_decisions_are_unmarked(): void
    {
        $row = $this->saved('accept', null, ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id, 'send_failures' => 2]);
        SystemValue::put(SystemValue::DECISIONS_UNCONFIRMED_AT, now()->toIso8601String());
        SystemValue::put(SystemValue::DECISIONS_WAIT_UNTIL, now()->addHour()->toIso8601String());
        $file = $this->backup();

        $output = $this->restore($file);

        $row = $row->fresh();
        $this->assertNull($row->send_requested_at);
        $this->assertNull($row->send_requested_by);
        $this->assertSame(0, $row->send_failures);
        $this->assertNull($row->sent_at);
        $this->assertFalse(DecisionSender::isPaused());
        $this->assertStringContainsString('Decisions waiting to be sent: 1 (press Send again after checking).', $output);
    }

    public function test_a_listed_decision_stays_listed(): void
    {
        $row = $this->saved('accept', null, ['send_failures' => 3]);
        $file = $this->backup();

        $output = $this->restore($file);

        $row = $row->fresh();
        $this->assertNull($row->send_requested_at);
        $this->assertSame(3, $row->send_failures);
        $this->assertStringContainsString('Decisions waiting to be sent: 1 ', $output);
    }

    public function test_a_sent_decision_keeps_its_marks_and_its_sent_time(): void
    {
        $row = $this->saved('accept', null, ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id, 'sent_at' => now()]);
        $file = $this->backup();

        $output = $this->restore($file);

        $row = $row->fresh();
        $this->assertSame('2028-12-01 12:00:00', $row->send_requested_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->editor->id, $row->send_requested_by);
        $this->assertSame('2028-12-01 12:00:00', $row->sent_at->format('Y-m-d H:i:s'));
        $this->assertStringContainsString('Decisions waiting to be sent: 0 ', $output);
    }

    public function test_the_job_sends_nothing_after_a_restore(): void
    {
        $this->saved('accept');
        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertRedirect();
        $this->assertNotNull(SubmissionDecision::query()->sole()->send_requested_at);
        $file = $this->backup();
        $this->app['auth']->forgetGuards();

        $this->restore($file);
        $this->artisan('ern:send-decisions')->assertSuccessful();

        $this->assertSame([], $this->transport->messages);
        $row = SubmissionDecision::query()->sole();
        $this->assertNull($row->sent_at);
        $this->assertNull($row->send_requested_at);
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
    }

    public function test_a_decision_sent_after_the_backup_is_unsent_again_and_counted(): void
    {
        $this->saved('accept');
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
        $token = $this->tokenOf();
        $this->assertNotNull($token);
        $this->get('/submissions/'.$token)->assertOk();
        $this->assertNotNull(SubmissionDecision::query()->sole()->sent_at);

        $output = $this->restore($file);

        $this->assertNull(SubmissionDecision::query()->sole()->sent_at);
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
        $this->get('/submissions/'.$token)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->assertStringContainsString('Decisions waiting to be sent: 1 (press Send again after checking).', $output);
        $this->assertStringContainsString('Decisions sent after it are unsent again, and the links in those e-mails no longer work.', $output);
    }

    public function test_the_unmarking_counts_all_conferences(): void
    {
        $second = Conference::factory()->upcoming()->create(['slug' => 'ernc29', 'name' => 'ERNC29']);
        $foreign = Submission::factory()->create(['conference_id' => $second->id]);
        $this->saved('accept', $foreign, ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);
        $this->saved('reject');
        $file = $this->backup();

        $output = $this->restore($file);

        $this->assertSame(0, SubmissionDecision::query()->whereNotNull('send_requested_at')->count());
        $this->assertStringContainsString('Decisions waiting to be sent: 2 ', $output);
        $this->assertSame(2, DecisionSender::unsentCount());
    }

    public function test_the_record_and_the_output_hold_no_personal_data(): void
    {
        $this->saved('accept');
        $this->finished();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->deleteAsAdmin($this->submission);
        $this->assertMatchesRegularExpression('/^\d{1,12} submission \d{1,10} \d{1,12} deleted$/', trim($this->record()));
        $this->assertSame(1, substr_count($this->record(), "\n"));

        $output = $this->restore($file);

        foreach (['Gwendolyn', 'Marsh-Quill', 'gwendolyn.secret', 'Zebrafish', $this->submission->reference, 'University', '(example)'] as $word) {
            $this->assertStringNotContainsString($word, $output);
            $this->assertStringNotContainsString($word, $this->record());
        }
        $this->assertDoesNotMatchRegularExpression('/submission '.$this->submission->id.'\b/', $output);
    }

    public function test_a_damaged_record_stops_the_restore_before_anything_changes(): void
    {
        $other = $this->another();
        $file = $this->backup();
        $other->forceFill(['title' => 'Changed after the backup (example)'])->save();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), "this is not a record\n");

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The list of withdrawn permissions is damaged. Nothing was changed.')
            ->assertFailed();

        $this->assertSame('Changed after the backup (example)', $other->fresh()->title);
        $this->assertCount(1, Storage::disk('backups')->files());
        $this->assertFalse(app()->isDownForMaintenance());
    }

    public function test_a_cut_off_last_line_is_skipped(): void
    {
        $one = $this->another();
        $two = $this->another('third.author@example.org');
        $file = $this->backup();
        $at = $this->backupTime($file)->addMinutes(2)->getTimestamp();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), $at.' submission '.$one->id.' '.$one->created_at->getTimestamp().' deleted'."\n".$at.' submission '.$two->id.' '.$two->created_at->getTimestamp().' del');

        $output = $this->restore($file);

        $this->assertFalse(Submission::query()->whereKey($one->id)->exists());
        $this->assertTrue(Submission::query()->whereKey($two->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 1.', $output);
    }

    public function test_an_old_backup_warns_about_the_record_of_deleted_submissions(): void
    {
        $file = $this->backup();
        $this->travel(46)->days();

        $buffer = new BufferedOutput;
        $this->assertSame(0, Artisan::call('ern:restore-backup', ['file' => $file], $buffer));

        $this->assertStringContainsString('The backup is older than the record of deleted submissions. Ask the admins which submissions they deleted on request, and delete them again.', $buffer->fetch());
    }

    public function test_a_recent_backup_does_not_warn_about_the_record(): void
    {
        $output = $this->restore($this->backup());

        $this->assertStringNotContainsString('older than the record of deleted submissions', $output);
    }

    public function test_the_fixed_submission_warning_is_printed(): void
    {
        $output = $this->restore($this->backup());

        $this->assertStringContainsString(self::FIXED_WARNING, $output);
    }

    public function test_the_daily_rule_of_r5_18_runs_after_the_re_delete(): void
    {
        // Both are due: the first by the record, the second by the keeping rule. The count printed is the record's alone.
        $byRecord = $this->another();
        $file = $this->backup();
        $this->writeLines([[$this->backupTime($file)->addMinutes(2)->getTimestamp(), $byRecord]]);
        $this->travelTo('2030-06-01 12:00:00');

        $output = $this->restore($file);

        $this->assertFalse(Submission::query()->whereKey($byRecord->id)->exists());
        $this->assertFalse(Submission::query()->whereKey($this->submission->id)->exists());
        $this->assertStringContainsString('Submissions deleted again: 1.', $output);
    }

    /** @return array<string, array{Role}> */
    public static function newlyWatchedRoles(): array
    {
        return ['reviewer' => [Role::Reviewer], 'conference team' => [Role::ConferenceTeam], 'database lead' => [Role::DatabaseLead], 'lecture team' => [Role::LectureTeam], 'editor' => [Role::Editor]];
    }

    #[DataProvider('newlyWatchedRoles')]
    public function test_a_role_that_differs_after_the_restore_is_listed_for_the_system_page(Role $role): void
    {
        $member = User::factory()->create(['first_name' => 'Greta', 'last_name' => 'Holm']);
        $file = $this->backup();
        $this->travel(5)->minutes();
        $member->giveRole($role);

        $output = $this->restore($file);

        $difference = RestoreRoleDifference::query()->sole();
        $this->assertSame($member->id, $difference->member_id);
        $this->assertSame($role->value, $difference->roles_before);
        $this->assertSame('', (string) $difference->roles_after);
        $this->assertStringContainsString('Members whose roles differ from before the restore: 1. Admins see them on the System page.', $output);
        $this->assertStringNotContainsString('Greta', $output);
    }

    public function test_a_counter_that_is_lower_after_the_restore_is_raised_to_the_old_value(): void
    {
        $this->conference->forceFill(['submissions_next_number' => 3])->save();
        $file = $this->backup();
        $this->conference->forceFill(['submissions_next_number' => 7])->save();

        $output = $this->restore($file);

        $this->assertSame(7, $this->conference->fresh()->submissions_next_number);
        $this->assertStringContainsString('Reference number counters kept from before the restore: 1.', $output);
    }

    public function test_a_counter_that_is_higher_in_the_backup_is_not_lowered(): void
    {
        $this->conference->forceFill(['submissions_next_number' => 9])->save();
        $file = $this->backup();
        $this->conference->forceFill(['submissions_next_number' => 5])->save();

        $output = $this->restore($file);

        $this->assertSame(9, $this->conference->fresh()->submissions_next_number);
        $this->assertStringContainsString('Reference number counters kept from before the restore: 0.', $output);
    }

    public function test_the_next_submission_after_a_restore_does_not_get_a_number_that_was_given(): void
    {
        $this->conference->forceFill(['submissions_next_number' => 4])->save();
        $file = $this->backup();
        $given = $this->conference->name.'-004';
        $late = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        SubmissionNumber::assign($late);
        $this->assertSame($given, $late->fresh()->reference);

        $this->restore($file);

        $next = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $this->assertSame('ERNC28-005', SubmissionNumber::assign($next));
    }

    public function test_a_conference_with_another_creation_time_is_left_alone(): void
    {
        $this->conference->forceFill(['submissions_next_number' => 2])->save();
        $file = $this->backup();
        // A database that started fresh reuses ids: the conference of that id is another one.
        $this->conference->forceFill(['submissions_next_number' => 8, 'created_at' => now()->subYear()])->save();

        $this->restore($file);

        $this->assertSame(2, $this->conference->fresh()->submissions_next_number);
    }

    public function test_a_conference_made_after_the_backup_is_untouched_by_the_counters(): void
    {
        $file = $this->backup();
        $after = Conference::factory()->upcoming()->create(['slug' => 'ernc30', 'name' => 'ERNC30', 'submissions_next_number' => 5]);

        $output = $this->restore($file);

        $this->assertFalse(Conference::query()->whereKey($after->id)->exists());
        $this->assertStringContainsString('Reference number counters kept from before the restore: 0.', $output);
    }

    public function test_counters_that_cannot_be_read_stop_the_restore_before_the_database_is_replaced(): void
    {
        $other = $this->another();
        $file = $this->backup();
        $other->forceFill(['title' => 'Changed after the backup (example)'])->save();
        $this->travel(1)->minutes();
        // The read of the conferences fails, as a broken table would.
        Conference::retrieved(fn () => throw new \RuntimeException('Secret path /var/www/x'));

        try {
            $this->artisan('ern:restore-backup', ['file' => $file])
                ->expectsOutputToContain('The reference number counters or the roles of the members could not be read.')
                ->expectsOutputToContain('The database was not changed. The safety copy db-')
                ->doesntExpectOutputToContain('Secret path')
                ->assertFailed();
        } finally {
            Conference::flushEventListeners();
        }

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame('Changed after the backup (example)', Submission::query()->whereKey($other->id)->value('title'));
        $this->assertCount(2, Storage::disk('backups')->files());
    }

    public function test_a_role_removed_after_the_backup_comes_back_and_is_listed(): void
    {
        $member = User::factory()->withRoles(Role::Reviewer, Role::ConferenceTeam)->create(['first_name' => 'Greta', 'last_name' => 'Holm']);
        $file = $this->backup();
        $this->travel(5)->minutes();
        DB::table('user_roles')->where('user_id', $member->id)->whereIn('role', ['reviewer', 'conference_team'])->delete();
        $this->assertFalse($member->fresh()->hasRole(Role::Reviewer));

        $output = $this->restore($file);

        $difference = RestoreRoleDifference::query()->sole();
        $this->assertSame($member->id, $difference->member_id);
        $this->assertSame('', (string) $difference->roles_before);
        $this->assertSame('conference_team,reviewer', $difference->roles_after);
        $this->assertTrue($member->fresh()->hasRole(Role::Reviewer));
        $this->assertStringContainsString('Members whose roles differ from before the restore: 1.', $output);
    }
}
