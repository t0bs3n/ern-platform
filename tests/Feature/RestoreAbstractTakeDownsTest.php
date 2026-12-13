<?php

namespace Tests\Feature;

use App\Admin\LogLines;
use App\Conference\AbstractRecording;
use App\Conference\AbstractTakeDown;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractAgreement;
use App\Models\ContentLog;
use App\Models\User;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithdrawalRecordException;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * R4-37: a restore applies the take-downs on abstracts again (agreement withdrawn, abstract hidden or deleted after the
 * backup). Invented abstracts only. Every test pins the date. The restore runs the real commands on the test database.
 */
class RestoreAbstractTakeDownsTest extends TestCase
{
    use DatabaseMigrations;

    private const BASE = '/admin/conference/ernc26/abstracts';

    private const WITHHELD = 'Equality Work in Esports';

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->travelTo('2027-02-10 10:00:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc26', 'name' => 'ERNC26']);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** A public abstract with a recording and the presenters' agreement. @param array<string, mixed> $attributes */
    private function talk(array $attributes = []): ConferenceAbstract
    {
        return ConferenceAbstract::factory()->for($this->conference)->published()->withRecording()->agreed()->create($attributes);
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
        return config('ern.withdrawal_folder').'/abstracts-'.now()->utc()->format('Y-m').'.txt';
    }

    private function record(): string
    {
        return is_file($this->recordFile()) ? (string) file_get_contents($this->recordFile()) : '';
    }

    /** Writes lines by hand, to place them at an exact time. @param list<array{0: int, 1: ConferenceAbstract, 2: string}> $lines time, abstract, word */
    private function writeLines(array $lines): void
    {
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), collect($lines)->map(fn (array $l) => $l[0].' abstract '.$l[1]->id.' '.$l[1]->created_at->getTimestamp().' '.$l[2])->implode("\n")."\n");
    }

    private function hide(ConferenceAbstract $a, ?User $by = null): void
    {
        $this->actingAs($by ?? $this->team)->post(self::BASE.'/'.$a->id.'/hide')->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    private function publish(ConferenceAbstract $a): void
    {
        $this->actingAs($this->team)->post(self::BASE.'/'.$a->id.'/publish')->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    /** Saves the recording form with the link kept. @param array<string, mixed> $more */
    private function saveRecording(ConferenceAbstract $a, bool $agreed, array $more = []): void
    {
        $body = ['recording_form' => '1', 'recording_stamp' => AbstractRecording::fingerprint($a->fresh()), 'recording_url' => 'https://www.youtube.com/watch?v=abcdefghijk', 'recording_minutes' => '20'];
        if ($agreed) {
            $body += ['recording_agreed' => '1', 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2027-02-09'];
        }
        $this->actingAs($this->team)->put(self::BASE.'/'.$a->id.'/recording', $more + $body)->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
    }

    private function deleteAsAdmin(ConferenceAbstract $a): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)->delete(self::BASE.'/'.$a->id)->assertRedirect();
        $this->app['auth']->forgetGuards();
    }

    private function isPublic(ConferenceAbstract $a): bool
    {
        return ConferenceAbstract::query()->whereKey($a->id)->where('status', ConferenceAbstract::PUBLISHED)->exists();
    }

    public function test_an_agreement_withdrawn_after_the_backup_is_withdrawn_again(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->saveRecording($a, false);
        $this->assertFalse($a->fresh()->recording_agreed);

        $output = $this->restore($file);

        $row = $a->fresh();
        $this->assertFalse($row->recording_agreed);
        $this->assertFalse($row->showsRecording());
        // The link, source and date stay, as on the live site.
        $this->assertSame('abcdefghijk', $row->recording_id);
        $this->assertNotNull($row->recording_agreed_source);
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 1. Abstracts hidden again: 0. Abstracts deleted again: 0.", $output);
        $this->assertStringContainsString(' abstract '.$a->id.' '.$a->created_at->getTimestamp().' withdrawn', $this->record());
    }

    public function test_an_abstract_hidden_after_the_backup_is_hidden_again(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->hide($a);
        $this->assertFalse($this->isPublic($a));

        $output = $this->restore($file);

        $this->assertSame(ConferenceAbstract::HIDDEN, $a->fresh()->status);
        $this->assertStringContainsString('Abstracts hidden again: 1.', $output);
    }

    public function test_hiding_a_withheld_abstract_again_empties_its_recording_fields(): void
    {
        // A bad row in the backup: a withheld title with a recording, written past the model as an import could.
        $a = $this->talk(['title' => 'An invented ordinary title']);
        DB::table('conference_abstracts')->where('id', $a->id)->update(['title' => self::WITHHELD]);
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->hide($a);
        $this->assertNull($a->fresh()->recording_id);

        $output = $this->restore($file);

        $row = $a->fresh();
        $this->assertSame(ConferenceAbstract::HIDDEN, $row->status);
        $this->assertFalse($row->recording_agreed);
        $this->assertNull($row->recording_id);
        $this->assertNull($row->recording_agreed_on);
        $this->assertStringContainsString('Abstracts hidden again: 1.', $output);
    }

    public function test_a_withheld_row_with_recording_fields_and_both_lines_ends_hidden_without_an_agreement_row(): void
    {
        $a = $this->talk();
        DB::table('conference_abstracts')->where('id', $a->id)->update(['title' => self::WITHHELD]);
        $file = $this->backup();
        $backupTime = CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
        $at = $backupTime->addMinutes(2)->getTimestamp();
        $this->writeLines([[$at, $a->fresh(), 'withdrawn'], [$at, $a->fresh(), 'hidden']]);

        $output = $this->restore($file);

        $row = $a->fresh();
        $this->assertSame(ConferenceAbstract::HIDDEN, $row->status);
        $this->assertFalse($row->recording_agreed);
        $this->assertNull($row->recording_id);
        $this->assertSame(0, ConferenceAbstractAgreement::query()->where('conference_abstract_id', $a->id)->count());
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 0. Abstracts hidden again: 1.", $output);
    }

    public function test_a_deleted_line_six_minutes_before_the_backup_is_ignored(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $backupTime = CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
        $this->writeLines([[$backupTime->subMinutes(6)->getTimestamp(), $a, 'deleted']]);

        $output = $this->restore($file);

        $this->assertNotNull(ConferenceAbstract::find($a->id));
        $this->assertStringContainsString('Abstracts deleted again: 0.', $output);
    }

    public function test_the_two_new_log_words_read_plainly(): void
    {
        $again = (new ContentLog)->forceFill(['kind' => 'abstract', 'action' => ContentLog::AGREEMENT_AGAIN, 'item_id' => 7]);
        $hid = (new ContentLog)->forceFill(['kind' => 'abstract', 'action' => ContentLog::HIDDEN_AGAIN, 'item_id' => 8]);

        $this->assertSame("Withdrew the presenters' agreement for abstract 7 again after a restore", LogLines::describe('content', $again));
        $this->assertSame('Hid abstract 8 again after a restore', LogLines::describe('content', $hid));
    }

    public function test_the_hide_of_a_withheld_title_clears_the_recording_fields_through_the_shared_class(): void
    {
        $a = $this->talk();
        DB::table('conference_abstracts')->where('id', $a->id)->update(['title' => self::WITHHELD]);
        $row = $a->fresh();
        $this->assertTrue($row->isWithheld());

        AbstractTakeDown::hide($row);
        $row->save();

        $row = $a->fresh();
        $this->assertSame(ConferenceAbstract::HIDDEN, $row->status);
        $this->assertFalse($row->recording_agreed);
        $this->assertNull($row->recording_id);
        $this->assertNull($row->recording_agreed_on);
    }

    public function test_an_abstract_deleted_after_the_backup_is_deleted_again(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->deleteAsAdmin($a);
        $this->assertNull(ConferenceAbstract::find($a->id));

        $output = $this->restore($file);

        $this->assertNull(ConferenceAbstract::find($a->id));
        $this->assertStringContainsString('Abstracts deleted again: 1.', $output);
        $line = ContentLog::query()->where('action', ContentLog::DELETED)->where('actor_id', null)->where('item_id', $a->id)->get();
        $this->assertCount(1, $line);
    }

    public function test_a_withdrawal_or_hide_before_the_backup_changes_nothing(): void
    {
        $a = $this->talk();
        $b = $this->talk();
        $this->saveRecording($a, false);
        $this->hide($b);
        $this->travel(10)->minutes();
        // The team gives both back: this is what the backup holds.
        $this->saveRecording($a, true);
        $this->publish($b);
        $this->travel(10)->minutes();
        $file = $this->backup();

        $output = $this->restore($file);

        $this->assertTrue($a->fresh()->recording_agreed);
        $this->assertTrue($this->isPublic($b));
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 0. Abstracts hidden again: 0. Abstracts deleted again: 0.", $output);
    }

    public function test_a_line_three_minutes_before_the_backup_is_applied_and_six_minutes_before_is_not(): void
    {
        $near = $this->talk();
        $far = $this->talk();
        $file = $this->backup();
        $backupTime = CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
        $this->writeLines([
            [$backupTime->subMinutes(3)->getTimestamp(), $near, 'hidden'],
            [$backupTime->subMinutes(6)->getTimestamp(), $far, 'hidden'],
        ]);

        $this->restore($file);

        $this->assertSame(ConferenceAbstract::HIDDEN, $near->fresh()->status);
        $this->assertSame(ConferenceAbstract::PUBLISHED, $far->fresh()->status);
    }

    public function test_an_agreement_ticked_again_after_the_withdrawal_is_not_undone(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->saveRecording($a, false);
        $this->travel(1)->minutes();
        $this->saveRecording($a, true);
        $this->assertStringEndsWith(' agreed', trim($this->record()));

        $output = $this->restore($file);

        // The backup had the agreement and the last word is "agreed": nothing is applied.
        $this->assertTrue($a->fresh()->recording_agreed);
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 0.", $output);
    }

    public function test_an_abstract_published_again_after_the_hide_is_not_hidden_again(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->hide($a);
        $this->travel(1)->minutes();
        $this->publish($a);
        $this->assertStringEndsWith(' shown', trim($this->record()));

        $output = $this->restore($file);

        $this->assertTrue($this->isPublic($a));
        $this->assertStringContainsString('Abstracts hidden again: 0.', $output);
    }

    public function test_withdraw_tick_withdraw_ends_withdrawn(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->saveRecording($a, false);
        $this->saveRecording($a, true);
        $this->saveRecording($a, false);
        $this->assertSame(['withdrawn', 'agreed', 'withdrawn'], array_map(fn (string $l) => substr($l, strrpos($l, ' ') + 1), array_filter(explode("\n", $this->record()))));

        $output = $this->restore($file);

        $this->assertFalse($a->fresh()->recording_agreed);
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 1.", $output);
    }

    public function test_the_restore_never_ticks_or_publishes(): void
    {
        // Not agreed and hidden in the backup. Given after the backup: the restore does not repeat it.
        $a = $this->talk();
        $a->forceFill(['recording_agreed' => false, 'status' => ConferenceAbstract::HIDDEN])->save();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->saveRecording($a, true);
        $this->publish($a);
        $this->assertTrue($a->fresh()->recording_agreed);
        $this->assertTrue($this->isPublic($a));

        $this->restore($file);

        $row = $a->fresh();
        $this->assertFalse($row->recording_agreed);
        $this->assertSame(ConferenceAbstract::HIDDEN, $row->status);
    }

    public function test_a_row_with_another_creation_time_or_a_missing_row_is_left_alone(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $t = now()->getTimestamp();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), $t.' abstract '.$a->id.' '.($a->created_at->getTimestamp() - 86400).' hidden'."\n"
            .$t.' abstract '.$a->id.' '.($a->created_at->getTimestamp() - 86400).' deleted'."\n"
            .$t.' abstract 99999 '.$a->created_at->getTimestamp()." withdrawn\n");

        $output = $this->restore($file);

        $this->assertTrue($this->isPublic($a));
        $this->assertTrue($a->fresh()->recording_agreed);
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 0. Abstracts hidden again: 0. Abstracts deleted again: 0.", $output);
    }

    public function test_the_restore_adds_an_agreement_history_row_and_content_log_lines_without_actor(): void
    {
        $a = $this->talk();
        $b = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->saveRecording($a, false);
        $this->hide($b);
        $withdrawnAt = now()->getTimestamp();

        $this->restore($file);

        $history = ConferenceAbstractAgreement::query()->where('conference_abstract_id', $a->id)->get();
        $this->assertCount(1, $history);
        $this->assertFalse($history[0]->agreed);
        $this->assertNull($history[0]->source);
        $this->assertNull($history[0]->agreed_on);
        $this->assertNull($history[0]->changed_by);
        $this->assertSame($withdrawnAt, $history[0]->created_at->getTimestamp());
        $this->assertStringStartsWith('Withdrawn, recorded ', $history[0]->line('UTC'));
        $this->assertSame(1, ContentLog::query()->where(['kind' => 'abstract', 'action' => ContentLog::AGREEMENT_AGAIN, 'item_id' => $a->id])->whereNull('actor_id')->count());
        $this->assertSame(1, ContentLog::query()->where(['kind' => 'abstract', 'action' => ContentLog::HIDDEN_AGAIN, 'item_id' => $b->id])->whereNull('actor_id')->count());
    }

    public function test_the_record_holds_no_personal_data(): void
    {
        $a = $this->talk();
        $b = $this->talk();
        $this->saveRecording($a, false);
        $this->hide($b);
        $this->deleteAsAdmin($this->talk());

        $lines = array_filter(explode("\n", $this->record()));
        $this->assertCount(3, $lines);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^\d{10} abstract \d+ \d{10} (withdrawn|agreed|hidden|shown|deleted)$/', $line);
        }
        $text = $this->record();
        $this->assertStringNotContainsString($a->title, $text);
        $this->assertStringNotContainsString('(example)', $text);
        foreach ($a->authors as $author) {
            $this->assertStringNotContainsString($author, $text);
        }
        $this->assertStringNotContainsString((string) $this->team->email, $text);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->recordFile())), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname($this->recordFile()))), -4));
    }

    public function test_the_restore_output_holds_no_personal_data_and_no_ids(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $this->travel(10)->minutes();
        $this->saveRecording($a, false);
        $this->hide($a);

        $output = $this->restore($file);

        $this->assertStringNotContainsString($a->title, $output);
        foreach ($a->authors as $author) {
            $this->assertStringNotContainsString($author, $output);
        }
        $this->assertStringNotContainsString((string) $a->created_at->getTimestamp(), $output);
        $this->assertDoesNotMatchRegularExpression('/\babstract '.$a->id.'\b/', $output);
        $this->assertStringContainsString("Presenters' agreements withdrawn again: 1. Abstracts hidden again: 1. Abstracts deleted again: 0.", $output);
    }

    public function test_a_damaged_abstract_file_stops_the_restore_before_anything_changes(): void
    {
        $a = $this->talk();
        $file = $this->backup();
        $a->forceFill(['byline' => 'Changed after the backup (example)'])->save();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), "this is not a record\n");

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The list of withdrawn permissions is damaged. Nothing was changed.')
            ->assertFailed();

        $this->assertSame('Changed after the backup (example)', $a->fresh()->byline);
        $this->assertCount(1, Storage::disk('backups')->files());
    }

    public function test_a_cut_off_last_abstract_line_is_skipped(): void
    {
        $a = $this->talk();
        $b = $this->talk();
        $file = $this->backup();
        $t = now()->getTimestamp();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        // The second line was cut off by a failed write: it never said all it meant to say.
        File::put($this->recordFile(), $t.' abstract '.$a->id.' '.$a->created_at->getTimestamp()." hidden\n".$t.' abstract '.$b->id.' '.$b->created_at->getTimestamp().' hid');

        $output = $this->restore($file);

        $this->assertSame(ConferenceAbstract::HIDDEN, $a->fresh()->status);
        $this->assertTrue($this->isPublic($b));
        $this->assertStringContainsString('Abstracts hidden again: 1.', $output);
    }

    public function test_a_source_or_date_change_publish_all_drafts_or_a_stale_save_writes_no_line(): void
    {
        $a = $this->talk();
        // Only the source and the date change: the box stays ticked.
        $this->saveRecording($a, true, ['recording_agreed_source' => 'registration', 'recording_agreed_on' => '2027-02-08']);
        $this->assertSame('', $this->record());

        // A draft published through "Publish all drafts" was never hidden.
        ConferenceAbstract::factory()->for($this->conference)->create();
        $this->actingAs($this->team)->post(self::BASE.'/publish-drafts', ['count' => 1])->assertRedirect();
        $this->assertSame('', $this->record());

        // Hide and publish on an abstract that is in that state already change nothing.
        $this->publish($a);
        $this->assertSame('', $this->record());

        // A stale save is refused and writes nothing.
        $this->actingAs($this->team)->put(self::BASE.'/'.$a->id.'/recording', ['recording_form' => '1', 'recording_stamp' => 'stale', 'recording_minutes' => '20'])
            ->assertSessionHasErrors('recording_stamp');
        $this->assertSame('', $this->record());
    }

    public function test_a_failed_append_still_hides_unticks_and_deletes_and_reports_the_class_only(): void
    {
        $a = $this->talk();
        $b = $this->talk();
        $c = $this->talk();
        // A file where the folder should be: the record cannot be written.
        $blocker = config('ern.withdrawal_folder');
        File::deleteDirectory($blocker);
        File::put($blocker, 'not a folder');
        Log::spy();

        try {
            $this->hide($a);
            $this->saveRecording($b, false);
            $this->deleteAsAdmin($c);
        } finally {
            File::delete($blocker);
        }

        $this->assertSame(ConferenceAbstract::HIDDEN, $a->fresh()->status);
        $this->assertFalse($b->fresh()->recording_agreed);
        $this->assertNull(ConferenceAbstract::find($c->id));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'A withdrawn permission could not be recorded.' && $context === ['error' => WithdrawalRecordException::class])->times(3);
    }

    public function test_the_nightly_backup_prunes_old_abstract_month_files(): void
    {
        $folder = config('ern.withdrawal_folder');
        File::ensureDirectoryExists($folder);
        File::put($folder.'/abstracts-2026-01.txt', "1 abstract 1 1 hidden\n");
        File::put($folder.'/abstracts-2027-02.txt', "1 abstract 1 1 hidden\n");
        File::put($folder.'/abstracts-2027-02.txt.bak', 'keep');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertFileDoesNotExist($folder.'/abstracts-2026-01.txt');
        $this->assertFileExists($folder.'/abstracts-2027-02.txt');
        $this->assertFileExists($folder.'/abstracts-2027-02.txt.bak');
    }

    public function test_a_backup_older_than_45_days_prints_the_conference_warning(): void
    {
        $this->talk();
        $file = $this->backup();
        $old = 'db-2026-12-01-000000.sql.gz';
        Storage::disk('backups')->copy($file, $old);

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $old])
            ->expectsOutputToContain('The backup is older than the record of withdrawn agreements and hidden abstracts. Ask the conference team which presenters withdrew their agreement and which abstracts were hidden or deleted, and check those abstracts.')
            ->assertSuccessful();
    }

    public function test_a_recent_backup_prints_no_such_warning(): void
    {
        $this->talk();
        $file = $this->backup();

        $this->assertStringNotContainsString('older than the record of withdrawn agreements', $this->restore($file));
    }

    public function test_a_member_and_an_editor_are_refused_on_hide_publish_and_recording_and_no_line_is_written(): void
    {
        $a = $this->talk();
        foreach ([Role::Editor, null] as $role) {
            $user = $role === null ? User::factory()->create() : User::factory()->withRoles($role)->create();
            $stamp = AbstractRecording::fingerprint($a->fresh());
            $this->actingAs($user)->post(self::BASE.'/'.$a->id.'/hide')->assertForbidden();
            $this->actingAs($user)->post(self::BASE.'/'.$a->id.'/publish')->assertForbidden();
            $this->actingAs($user)->put(self::BASE.'/'.$a->id.'/recording', ['recording_form' => '1', 'recording_stamp' => $stamp])->assertForbidden();
            $this->app['auth']->forgetGuards();
        }

        $this->assertSame('', $this->record());
        $this->assertTrue($this->isPublic($a));
        $this->assertTrue($a->fresh()->recording_agreed);
    }

    public function test_a_guest_is_sent_to_sign_in_and_no_line_is_written(): void
    {
        $a = $this->talk();

        $this->post(self::BASE.'/'.$a->id.'/hide')->assertRedirect('/members/sign-in');
        $this->post(self::BASE.'/'.$a->id.'/publish')->assertRedirect('/members/sign-in');
        $this->put(self::BASE.'/'.$a->id.'/recording', ['recording_form' => '1'])->assertRedirect('/members/sign-in');
        $this->delete(self::BASE.'/'.$a->id)->assertRedirect('/members/sign-in');

        $this->assertSame('', $this->record());
        $this->assertTrue($this->isPublic($a));
    }

    public function test_the_conference_team_is_refused_on_delete_and_no_line_is_written(): void
    {
        $a = $this->talk();

        $this->actingAs($this->team)->withSession(['auth.password_confirmed_at' => now()->unix()])->delete(self::BASE.'/'.$a->id)->assertForbidden();

        $this->assertSame('', $this->record());
        $this->assertNotNull(ConferenceAbstract::find($a->id));
    }

    public function test_the_teaching_reader_ignores_the_abstract_files(): void
    {
        $a = $this->talk();
        $this->hide($a);
        $this->assertFileExists($this->recordFile());

        $this->assertSame([], (new WithdrawalRecord)->entries());
        $this->assertCount(1, (new WithdrawalRecord)->abstractEntries());
    }
}
