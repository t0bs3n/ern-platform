<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\PermissionTexts;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitPermissions;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithdrawalRecordException;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Feature\Teaching\MakesMyLectures;
use Tests\Feature\Teaching\MakesPackageUnits;
use Tests\Support\UnreadableFolderStream;
use Tests\TestCase;

/**
 * R3-32: a restore applies permissions that were withdrawn after the backup again. All people and titles are invented.
 * The restore runs the real commands against the test database.
 */
class RestoreWithdrawalsTest extends TestCase
{
    use DatabaseMigrations;
    use MakesMyLectures;
    use MakesPackageUnits {
        MakesPackageUnits::unit as makeUnit;
    }

    private const NAME = 'Zora Invented';

    private const TITLE = 'An invented lecture on tidy things';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        UnreadableFolderStream::unregister();
        parent::tearDown();
    }

    /** A record whose reading and clean-up are replaced, for the failures that a real folder cannot show here. */
    private function fakeRecord(?Closure $entries = null, ?Closure $prune = null): WithdrawalRecord
    {
        return new class($entries, $prune) extends WithdrawalRecord
        {
            public function __construct(private ?Closure $onEntries, private ?Closure $onPrune) {}

            public function entries(): array
            {
                return $this->onEntries === null ? parent::entries() : ($this->onEntries)();
            }

            public function prune(): int
            {
                return $this->onPrune === null ? parent::prune() : ($this->onPrune)();
            }
        };
    }

    private function backupTime(string $file): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('Y-m-d-His', substr($file, 3, 17), 'UTC');
    }

    /**
     * A scheduled proposal with a linked, public unit. All three permissions are given. Both have a slides file.
     *
     * @return array{proposal: LectureProposal, token: string, unit: TeachingUnit, unitFile: string, proposalFile: string}
     */
    private function world(array $proposal = [], array $unit = []): array
    {
        [$p, $token] = $this->proposalWithToken($proposal + [
            'step' => 3, 'name' => self::NAME, 'title' => self::TITLE, 'email' => 'zora.invented@uni-example.test',
            'perm_recording' => true, 'perm_slides_share' => true, 'perm_slides_adapt' => true,
            'permissions_at' => '2026-12-01 09:00:00', 'permissions_text_version' => PermissionTexts::VERSION,
        ]);
        $proposalFile = 'teaching/proposals/'.$p->id.'/slides-'.Str::random(40).'.pdf';
        Storage::disk('local')->put($proposalFile, "%PDF-1.4\ninvented\n");
        $p->forceFill(['slides_path' => $proposalFile, 'slides_ext' => 'pdf', 'slides_uploaded_at' => '2026-12-02 09:00:00'])->save();

        $u = $this->makeUnit($unit + [
            'permission_recording' => true, 'permission_slides_adapt' => true, 'permissions_source' => 'online',
            'permissions_at' => '2026-12-01 09:00:00', 'permissions_text_version' => PermissionTexts::VERSION,
        ]);
        $u->forceFill(['lecture_proposal_id' => $p->id])->save();
        $unitFile = $this->withSlides($u->fresh());

        return ['proposal' => $p->fresh(), 'token' => $token, 'unit' => $u->fresh(), 'unitFile' => $unitFile, 'proposalFile' => $proposalFile];
    }

    private function backup(): string
    {
        $this->artisan('ern:backup-database')->assertSuccessful();

        return collect(Storage::disk('backups')->files())->sort()->last();
    }

    /** The speaker saves a new set of boxes through the private link. @param list<string> $ticked */
    private function speakerSaves(LectureProposal $proposal, string $token, array $ticked): void
    {
        $body = ['do' => 'permissions', 'perm_stamp' => SpeakerPermissions::fingerprint($proposal->fresh())];
        foreach ($ticked as $field) {
            $body[$field] = '1';
        }
        $this->post('/teaching/my-lectures/'.$token, $body)->assertSessionHasNoErrors();
    }

    /** The lecture team saves a new set of boxes in the editor. @param list<string> $ticked */
    private function teamSaves(TeachingUnit $unit, array $ticked): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        $body = ['permissions_stamp' => UnitPermissions::fingerprint($unit->fresh())];
        foreach ($ticked as $column) {
            $body[$column] = '1';
        }
        $this->actingAs($team)->put('/admin/teaching/units/'.$unit->id.'/permissions', $body)->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();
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
        return config('ern.withdrawal_folder').'/withdrawals-'.now()->utc()->format('Y-m').'.txt';
    }

    private function record(): string
    {
        return is_file($this->recordFile()) ? (string) file_get_contents($this->recordFile()) : '';
    }

    private function isPublic(TeachingUnit $unit): bool
    {
        return TeachingUnit::query()->public()->whereKey($unit->id)->exists();
    }

    public function test_a_recording_withdrawal_after_the_backup_takes_the_unit_offline_again(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $this->assertTrue($this->isPublic($w['unit']));

        $this->speakerSaves($w['proposal'], $w['token'], ['perm_slides_share', 'perm_slides_adapt']);
        $this->assertFalse($this->isPublic($w['unit']));
        $withdrawnAt = $w['unit']->fresh()->permission_withdrawn_at;
        $output = $this->restore($file);

        // The backup had the permission. The record puts the withdrawal back.
        $unit = $w['unit']->fresh();
        $this->assertFalse($this->isPublic($unit));
        $this->assertFalse($unit->permission_recording);
        $this->assertTrue($unit->permission_slides_share);
        $this->assertFalse($w['proposal']->fresh()->perm_recording);
        $this->assertNotNull($unit->permission_withdrawn_at);
        // The record line is written just after the save, so its time can be one second later.
        $this->assertEqualsWithDelta($withdrawnAt->getTimestamp(), $unit->permission_withdrawn_at->getTimestamp(), 1);
        $this->assertNotNull($w['proposal']->fresh()->permission_withdrawn_at);
        $this->assertStringContainsString('Permissions withdrawn again: 1 units, 1 proposals.', $output);
        $line = TeachingLog::query()->where('action', TeachingLog::PERMISSIONS_AGAIN)->get();
        $this->assertCount(1, $line);
        $this->assertNull($line[0]->actor_id);
        $this->assertSame($unit->id, $line[0]->teaching_unit_id);
        $this->assertSame($w['proposal']->id, $line[0]->lecture_proposal_id);
        $this->assertMatchesRegularExpression('/^rec=0 share=1 adapt=1/', $line[0]->detail);
    }

    public function test_a_sharing_withdrawal_after_the_backup_clears_the_slides_and_deletes_the_files(): void
    {
        $w = $this->world();
        // A second, draft-only slides file of the unit.
        $draftFile = 'teaching/units/'.$w['unit']->id.'/slides-'.Str::random(40).'.pdf';
        Storage::disk('local')->put($draftFile, "%PDF-1.4\ndraft\n");
        $w['unit']->forceFill(['draft' => ['slides_path' => $draftFile, 'slides_ext' => 'pdf']])->save();
        $file = $this->backup();

        $this->speakerSaves($w['proposal'], $w['token'], ['perm_recording']);
        // The live save already deleted the files. They are put back, as a restore does not bring files back but a test can check the second delete.
        Storage::disk('local')->put($w['unitFile'], 'x');
        Storage::disk('local')->put($draftFile, 'x');
        Storage::disk('local')->put($w['proposalFile'], 'x');
        $this->restore($file);

        $unit = $w['unit']->fresh();
        $this->assertFalse($unit->permission_slides_share);
        $this->assertFalse($unit->permission_slides_adapt);
        $this->assertTrue($unit->permission_recording);
        $this->assertNull($unit->slides_path);
        $this->assertArrayNotHasKey('slides_path', $unit->draft);
        $proposal = $w['proposal']->fresh();
        $this->assertFalse($proposal->perm_slides_share);
        $this->assertFalse($proposal->perm_slides_adapt);
        $this->assertNull($proposal->slides_path);
        $this->assertNull($proposal->slides_ext);
        $this->assertNull($proposal->slides_uploaded_at);
        Storage::disk('local')->assertMissing($w['unitFile']);
        Storage::disk('local')->assertMissing($draftFile);
        Storage::disk('local')->assertMissing($w['proposalFile']);
        $this->assertTrue($this->isPublic($unit));
    }

    public function test_a_withdrawal_by_the_lecture_team_after_the_backup_is_applied_again_without_a_withdrawal_time(): void
    {
        $w = $this->world();
        $file = $this->backup();

        $this->teamSaves($w['unit'], ['permission_slides_share', 'permission_slides_adapt']);
        $this->assertFalse($this->isPublic($w['unit']));
        $this->assertStringContainsString(' unit '.$w['unit']->id.' ', $this->record());
        $this->assertStringContainsString(' proposal '.$w['proposal']->id.' ', $this->record());
        $this->assertStringContainsString(' rec team', $this->record());
        $this->assertStringNotContainsString('speaker', $this->record());
        $this->restore($file);

        $unit = $w['unit']->fresh();
        $this->assertFalse($this->isPublic($unit));
        $this->assertFalse($unit->permission_recording);
        $this->assertNull($unit->permission_withdrawn_at);
        $this->assertFalse($w['proposal']->fresh()->perm_recording);
        $this->assertNull($w['proposal']->fresh()->permission_withdrawn_at);
    }

    public function test_a_speaker_withdrawal_through_the_private_link_is_recorded_and_applied_again(): void
    {
        $w = $this->world();
        $file = $this->backup();

        $this->speakerSaves($w['proposal'], $w['token'], []);

        // One line per row and per permission: rec, share and adapt on the proposal and on the unit.
        $lines = array_filter(explode("\n", $this->record()));
        $this->assertCount(6, $lines);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^\d+ (unit|proposal) \d+ \d+ (rec|share|adapt) speaker$/', $line);
        }
        $this->restore($file);

        $unit = $w['unit']->fresh();
        $this->assertFalse($this->isPublic($unit));
        $this->assertFalse($unit->permission_slides_share);
        $this->assertNull($unit->slides_path);
        $this->assertNull($w['proposal']->fresh()->slides_path);
    }

    public function test_a_withdrawal_before_the_backup_changes_nothing(): void
    {
        $w = $this->world();
        $this->speakerSaves($w['proposal'], $w['token'], []);
        $this->travel(10)->minutes();
        // The speaker gives the permissions back: this is what the backup holds.
        $this->speakerSaves($w['proposal'], $w['token'], ['perm_recording', 'perm_slides_share', 'perm_slides_adapt']);
        $this->assertTrue($this->isPublic($w['unit']));
        // The backup is made 10 minutes later: the withdrawal lies more than 5 minutes before it and is not applied.
        $this->travel(10)->minutes();
        $file = $this->backup();

        $output = $this->restore($file);

        $this->assertTrue($this->isPublic($w['unit']->fresh()));
        $this->assertTrue($w['proposal']->fresh()->perm_slides_adapt);
        $this->assertStringContainsString('Permissions withdrawn again: 0 units, 0 proposals.', $output);
        $this->assertSame(0, TeachingLog::query()->where('action', TeachingLog::PERMISSIONS_AGAIN)->count());
    }

    public function test_a_permission_given_back_after_the_backup_ends_up_withdrawn_again(): void
    {
        // Decided: a withdrawal after the backup always wins, even when the speaker gave the permission back later.
        $w = $this->world();
        $file = $this->backup();
        $this->speakerSaves($w['proposal'], $w['token'], ['perm_slides_share', 'perm_slides_adapt']);
        $this->speakerSaves($w['proposal'], $w['token'], ['perm_recording', 'perm_slides_share', 'perm_slides_adapt']);
        $this->assertTrue($this->isPublic($w['unit']));

        $this->restore($file);

        $this->assertFalse($this->isPublic($w['unit']->fresh()));
    }

    public function test_a_unit_whose_proposal_is_deleted_by_rule_stays_offline(): void
    {
        $w = $this->world(['outcome' => 'declined', 'outcome_at' => now()->subDays(91), 'step_changed_at' => now()->subDays(91)]);
        $file = $this->backup();
        $this->speakerSaves($w['proposal'], $w['token'], ['perm_slides_share', 'perm_slides_adapt']);

        $this->restore($file);

        $this->assertNull(LectureProposal::find($w['proposal']->id));
        $unit = TeachingUnit::find($w['unit']->id);
        $this->assertNotNull($unit);
        $this->assertFalse($this->isPublic($unit));
        $this->assertFalse($unit->permission_recording);
    }

    public function test_a_row_with_another_creation_time_is_left_alone(): void
    {
        $w = $this->world();
        $file = $this->backup();
        // A line of an older database whose ids were used again: the creation time differs.
        File::ensureDirectoryExists(dirname($this->recordFile()));
        $wrong = $w['unit']->created_at->getTimestamp() - 86400;
        $wrongProposal = $w['proposal']->created_at->getTimestamp() - 86400;
        File::put($this->recordFile(), now()->getTimestamp().' unit '.$w['unit']->id.' '.$wrong.' rec team'."\n"
            .now()->getTimestamp().' proposal '.$w['proposal']->id.' '.$wrongProposal.' share speaker'."\n");

        $output = $this->restore($file);

        $this->assertTrue($this->isPublic($w['unit']->fresh()));
        $this->assertTrue($w['proposal']->fresh()->perm_slides_share);
        Storage::disk('local')->assertExists($w['unitFile']);
        $this->assertStringContainsString('Permissions withdrawn again: 0 units, 0 proposals.', $output);
    }

    public function test_a_line_for_a_row_that_does_not_exist_is_left_alone(): void
    {
        $w = $this->world();
        $file = $this->backup();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), now()->getTimestamp().' unit 99999 '.now()->getTimestamp().' rec team'."\n"
            .now()->getTimestamp().' proposal 99999 '.now()->getTimestamp().' rec speaker'."\n");

        $this->restore($file);

        $this->assertTrue($this->isPublic($w['unit']->fresh()));
    }

    public function test_a_withheld_unit_is_left_alone(): void
    {
        $w = $this->world();
        // The model refuses to save such a unit, so the title is put in directly, as an old row could hold it.
        DB::table('teaching_units')->where('id', $w['unit']->id)->update(['title' => 'Equality Work in Esports']);
        $file = $this->backup();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        $now = now()->getTimestamp();
        File::put($this->recordFile(), $now.' unit '.$w['unit']->id.' '.$w['unit']->created_at->getTimestamp().' rec team'."\n"
            .$now.' proposal '.$w['proposal']->id.' '.$w['proposal']->created_at->getTimestamp().' share speaker'."\n");

        $this->restore($file);

        $unit = TeachingUnit::find($w['unit']->id);
        $this->assertTrue($unit->permission_recording);
        $this->assertTrue($unit->permission_slides_share);
        $this->assertSame($w['unitFile'], $unit->slides_path);
        Storage::disk('local')->assertExists($w['unitFile']);
        // The proposal is written.
        $this->assertFalse($w['proposal']->fresh()->perm_slides_share);
    }

    public function test_other_files_and_rows_are_not_deleted(): void
    {
        $w = $this->world();
        $other = $this->world(['email' => 'other.invented@uni-example.test']);
        $stray = 'teaching/units/'.$w['unit']->id.'/slides-'.Str::random(40).'.pptx';
        Storage::disk('local')->put($stray, 'kept');
        $file = $this->backup();
        $this->speakerSaves($w['proposal'], $w['token'], []);
        Storage::disk('local')->put($w['unitFile'], 'x');

        $this->restore($file);

        // The other speaker, the other unit and its files, and a file the rows do not name, are untouched.
        $this->assertTrue($this->isPublic($other['unit']->fresh()));
        $this->assertTrue($other['proposal']->fresh()->perm_slides_adapt);
        Storage::disk('local')->assertExists($other['unitFile']);
        Storage::disk('local')->assertExists($other['proposalFile']);
        Storage::disk('local')->assertExists($stray);
        $this->assertNotNull(TeachingUnit::find($w['unit']->id));
        $this->assertNotNull(LectureProposal::find($w['proposal']->id));
    }

    public function test_a_missing_or_empty_record_works(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $this->assertSame('', $this->record());

        $this->assertStringContainsString('Permissions withdrawn again: 0 units, 0 proposals.', $this->restore($file));

        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), '');
        $this->assertStringContainsString('Permissions withdrawn again: 0 units, 0 proposals.', $this->restore($file));
        $this->assertTrue($this->isPublic($w['unit']->fresh()));
    }

    public function test_a_damaged_record_stops_the_restore_before_anything_changes(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $w['unit']->forceFill(['title' => 'Changed after the backup'])->save();
        File::ensureDirectoryExists(dirname($this->recordFile()));
        File::put($this->recordFile(), "this is not a record\n");

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The list of withdrawn permissions is damaged. Nothing was changed.')
            ->assertFailed();

        $this->assertSame('Changed after the backup', $w['unit']->fresh()->title);
        $this->assertCount(1, Storage::disk('backups')->files());
    }

    public function test_a_cut_off_last_line_is_skipped(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $this->teamSaves($w['unit'], ['permission_recording', 'permission_slides_share']);
        File::append($this->recordFile(), now()->getTimestamp().' unit '.$w['unit']->id.' 17');

        $this->restore($file);

        $this->assertTrue($this->isPublic($w['unit']->fresh()));
        $this->assertFalse($w['unit']->fresh()->permission_slides_adapt);
    }

    public function test_the_restore_output_holds_no_personal_data_and_no_ids(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $this->speakerSaves($w['proposal'], $w['token'], []);

        $output = $this->restore($file);

        foreach ([self::NAME, self::TITLE, 'zora.invented', $w['token'], $w['unitFile'], $w['proposalFile'], 'slides-'] as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
        $this->assertStringContainsString('Permissions withdrawn again: 1 units, 1 proposals.', $output);
        $this->assertStringNotContainsString('Permissions that speakers withdrew', $output);
        // Teaching warning stays, without the claim that withdrawn permissions are back.
        $this->assertStringContainsString('Teaching: changes made after the backup date are lost.', $output);
    }

    public function test_the_record_holds_no_personal_data(): void
    {
        $w = $this->world();
        $this->speakerSaves($w['proposal'], $w['token'], []);
        $other = $this->world(['email' => 'other.invented@uni-example.test']);
        $this->teamSaves($other['unit'], []);

        $record = $this->record();
        $this->assertNotSame('', $record);
        foreach ([self::NAME, self::TITLE, 'zora', '@', $w['token'], 'teaching/', 'slides'] as $secret) {
            $this->assertStringNotContainsString($secret, $record);
        }
        foreach (array_filter(explode("\n", $record)) as $line) {
            $this->assertMatchesRegularExpression('/^\d+ (unit|proposal) \d+ \d+ (rec|share|adapt) (speaker|team)$/', $line);
        }
    }

    public function test_a_give_writes_no_line(): void
    {
        [$p, $token] = $this->proposalWithToken(['step' => 3, 'perm_recording' => false, 'perm_slides_share' => false, 'perm_slides_adapt' => false]);

        $this->speakerSaves($p, $token, ['perm_recording', 'perm_slides_share']);

        $this->assertTrue($p->fresh()->perm_recording);
        $this->assertSame('', $this->record());
    }

    public function test_a_stale_or_refused_save_writes_no_line(): void
    {
        $w = $this->world();

        // A stale form.
        $this->post('/teaching/my-lectures/'.$w['token'], ['do' => 'permissions', 'perm_stamp' => str_repeat('a', 64)]);
        // Adapt without share.
        $this->post('/teaching/my-lectures/'.$w['token'], ['do' => 'permissions', 'perm_stamp' => SpeakerPermissions::fingerprint($w['proposal']->fresh()), 'perm_slides_adapt' => '1']);
        // Nothing changed.
        $this->post('/teaching/my-lectures/'.$w['token'], ['do' => 'permissions', 'perm_stamp' => SpeakerPermissions::fingerprint($w['proposal']->fresh()), 'perm_recording' => '1', 'perm_slides_share' => '1', 'perm_slides_adapt' => '1']);

        $this->assertSame('', $this->record());
        $this->assertTrue($w['proposal']->fresh()->perm_recording);
    }

    public function test_a_member_who_does_not_own_the_proposal_is_refused_and_no_line_is_written(): void
    {
        $w = $this->world();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post('/teaching/my-lectures/proposals/'.$w['proposal']->id.'/permissions', ['perm_stamp' => SpeakerPermissions::fingerprint($w['proposal'])])->assertNotFound();

        $this->assertSame('', $this->record());
        $this->assertTrue($w['proposal']->fresh()->perm_recording);
    }

    public function test_a_member_and_an_editor_are_refused_on_the_unit_permissions_and_no_line_is_written(): void
    {
        $w = $this->world();
        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create()] as $user) {
            $this->actingAs($user)->put('/admin/teaching/units/'.$w['unit']->id.'/permissions', ['permissions_stamp' => UnitPermissions::fingerprint($w['unit'])])->assertForbidden();
        }

        $this->assertSame('', $this->record());
        $this->assertTrue($w['unit']->fresh()->permission_recording);
    }

    public function test_a_failed_append_still_saves_the_withdrawal_and_reports_the_class_only(): void
    {
        $w = $this->world();
        $blocker = sys_get_temp_dir().'/ern-blocker-'.bin2hex(random_bytes(4));
        File::put($blocker, 'x');
        config(['ern.withdrawal_folder' => $blocker]);
        Log::spy();

        $this->post('/teaching/my-lectures/'.$w['token'], ['do' => 'permissions', 'perm_stamp' => SpeakerPermissions::fingerprint($w['proposal'])])
            ->assertSessionHas('status', SpeakerPermissions::SAVED);

        $this->assertFalse($w['proposal']->fresh()->perm_recording);
        $this->assertFalse($w['unit']->fresh()->permission_recording);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => array_keys($context) === ['error'] && is_string($context['error']) && ! str_contains($message, self::NAME));
        File::delete($blocker);
    }

    public function test_a_backup_older_than_45_days_prints_the_warning(): void
    {
        $this->world();
        $file = $this->backup();
        $old = 'db-2026-09-01-000000.sql.gz';
        Storage::disk('backups')->copy($file, $old);

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $old])
            ->expectsOutputToContain('The backup is older than the record of withdrawn permissions. Ask the lecture team which speakers withdrew a permission and check those units.')
            ->assertSuccessful();
    }

    public function test_a_recent_backup_prints_no_such_warning(): void
    {
        $this->world();
        $file = $this->backup();

        $this->assertStringNotContainsString('older than the record', $this->restore($file));
    }

    public function test_the_nightly_backup_prunes_old_month_files_and_a_failure_does_not_fail_the_backup(): void
    {
        $folder = config('ern.withdrawal_folder');
        File::ensureDirectoryExists($folder);
        File::put($folder.'/withdrawals-2026-01.txt', "1 unit 1 1 rec team\n");
        File::put($folder.'/ended-memberships.txt', 'keep');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertFileDoesNotExist($folder.'/withdrawals-2026-01.txt');
        $this->assertFileExists($folder.'/ended-memberships.txt');

        // The safety copy of a restore does not prune.
        File::put($folder.'/withdrawals-2026-02.txt', "1 unit 1 1 rec team\n");
        $this->travel(1)->minutes();
        $this->artisan('ern:backup-database', ['--no-prune' => true])->assertSuccessful();
        $this->assertFileExists($folder.'/withdrawals-2026-02.txt');

        // A clean-up that throws never fails the backup, and only the class is logged (never the message, which can hold a path).
        $this->app->instance(WithdrawalRecord::class, $this->fakeRecord(null, fn () => throw new \RuntimeException('/secret/server/path/erasures could not be cleaned')));
        Log::spy();
        $this->travel(1)->minutes();
        $this->artisan('ern:backup-database')->assertSuccessful();

        Log::shouldHaveReceived('warning')->once();
        Log::shouldHaveReceived('warning')->with('The record of withdrawn permissions could not be cleaned up.', ['error' => \RuntimeException::class])->once();
    }

    public function test_the_log_line_permissions_again_holds_flags_only(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $this->speakerSaves($w['proposal'], $w['token'], []);
        $this->restore($file);

        $line = TeachingLog::query()->where('action', TeachingLog::PERMISSIONS_AGAIN)->firstOrFail();
        $this->assertSame('permissions_again', $line->action);
        $this->assertMatchesRegularExpression('/^rec=[01] share=[01] adapt=[01]( online)?( \d{4}-\d{2}-\d{2})?( [\w.\-]+)?$/', $line->detail);
        $this->assertStringNotContainsString(self::NAME, $line->detail);
        $this->assertSame(1, DB::table('teaching_log')->where('action', 'permissions_again')->count());
    }

    public function test_a_team_withdrawal_on_a_unit_without_a_proposal_is_applied_again(): void
    {
        $unit = $this->makeUnit(['permission_recording' => true, 'permission_slides_adapt' => false, 'permissions_source' => 'online', 'permissions_at' => '2026-12-01 09:00:00', 'permissions_text_version' => PermissionTexts::VERSION]);
        $this->assertNull($unit->lecture_proposal_id);
        $file = $this->backup();
        $this->assertTrue($this->isPublic($unit));

        $this->teamSaves($unit, []);
        $this->assertFalse($this->isPublic($unit));
        $this->assertStringContainsString(' unit '.$unit->id.' ', $this->record());
        $this->assertStringNotContainsString(' proposal ', $this->record());

        $output = $this->restore($file);

        $this->assertFalse($this->isPublic($unit->fresh()));
        $this->assertFalse($unit->fresh()->permission_recording);
        $this->assertStringContainsString('Permissions withdrawn again: 1 units, 0 proposals.', $output);
    }

    public function test_the_owner_withdrawing_through_the_member_route_writes_a_line_and_is_applied_again(): void
    {
        $owner = User::factory()->create();
        $w = $this->world(['user_id' => $owner->id]);
        $file = $this->backup();

        $this->actingAs($owner)->post('/teaching/my-lectures/proposals/'.$w['proposal']->id.'/permissions', ['perm_stamp' => SpeakerPermissions::fingerprint($w['proposal'])])
            ->assertSessionHasNoErrors();
        $this->app['auth']->forgetGuards();

        $lines = array_filter(explode("\n", $this->record()));
        $this->assertCount(6, $lines);
        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^\d+ (unit|proposal) \d+ \d+ (rec|share|adapt) speaker$/', $line);
        }
        $this->assertFalse($this->isPublic($w['unit']));

        $this->restore($file);

        $this->assertFalse($this->isPublic($w['unit']->fresh()));
        $this->assertFalse($w['proposal']->fresh()->perm_recording);
        $this->assertNull($w['unit']->fresh()->slides_path);
    }

    public function test_a_line_three_minutes_before_the_backup_time_is_applied_and_one_six_minutes_before_is_not(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $time = $this->backupTime($file);
        $created = $w['unit']->created_at->getTimestamp();
        File::ensureDirectoryExists(dirname($this->recordFile()));

        File::put($this->recordFile(), ($time->getTimestamp() - 360).' unit '.$w['unit']->id.' '.$created.' rec team'."\n");
        $this->assertStringContainsString('Permissions withdrawn again: 0 units, 0 proposals.', $this->restore($file));
        $this->assertTrue($this->isPublic($w['unit']->fresh()));

        File::put($this->recordFile(), ($time->getTimestamp() - 180).' unit '.$w['unit']->id.' '.$created.' rec team'."\n");
        $this->assertStringContainsString('Permissions withdrawn again: 1 units, 0 proposals.', $this->restore($file));
        $this->assertFalse($this->isPublic($w['unit']->fresh()));
        $this->assertFalse($w['unit']->fresh()->permission_recording);
    }

    public function test_the_withdrawal_time_is_the_later_of_the_stored_time_and_the_line_time(): void
    {
        $later = now()->addDays(10)->startOfSecond();
        $w = $this->world(['permission_withdrawn_at' => $later], ['permission_withdrawn_at' => $later]);
        $file = $this->backup();
        $this->speakerSaves($w['proposal'], $w['token'], ['perm_slides_share', 'perm_slides_adapt']);

        $this->restore($file);

        // The restored rows hold a time later than the line: it stays.
        $this->assertSame($later->getTimestamp(), $w['unit']->fresh()->permission_withdrawn_at->getTimestamp());
        $this->assertSame($later->getTimestamp(), $w['proposal']->fresh()->permission_withdrawn_at->getTimestamp());
        $this->assertFalse($w['unit']->fresh()->permission_recording);
    }

    public function test_an_unreadable_record_stops_the_restore_before_anything_changes_with_the_fixed_text(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $w['unit']->forceFill(['title' => 'Changed after the backup'])->save();
        UnreadableFolderStream::register('file');
        config(['ern.withdrawal_folder' => 'unreadable://secret-server-path/erasures']);

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The list of withdrawn permissions could not be read. Nothing was changed. Tell the person who maintains the platform.')
            ->doesntExpectOutputToContain('secret-server-path')
            ->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame('Changed after the backup', $w['unit']->fresh()->title);
        $this->assertCount(1, Storage::disk('backups')->files());
    }

    public function test_a_record_damaged_only_at_the_second_read_stops_the_restore_and_brings_the_site_back_up(): void
    {
        $w = $this->world();
        User::factory()->create();
        $file = $this->backup();
        $w['unit']->forceFill(['title' => 'Changed after the backup'])->save();
        $reads = 0;
        $this->app->instance(WithdrawalRecord::class, $this->fakeRecord(function () use (&$reads) {
            if (++$reads === 2) {
                throw new WithdrawalRecordException('The list of withdrawn permissions is damaged. Nothing was changed. Tell the person who maintains the platform.');
            }

            return [];
        }));

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The list of withdrawn permissions is damaged. Nothing was changed.')
            ->expectsOutputToContain('The database was not changed. The safety copy ')
            ->assertFailed();

        $this->assertSame(2, $reads);
        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertSame('Changed after the backup', $w['unit']->fresh()->title);
        // The original backup and the safety copy that was saved before the second read.
        $this->assertCount(2, Storage::disk('backups')->files());
    }

    public function test_an_unknown_error_at_the_second_read_shows_the_fixed_text_for_this_record_and_never_the_message(): void
    {
        $w = $this->world();
        $file = $this->backup();
        $reads = 0;
        $this->app->instance(WithdrawalRecord::class, $this->fakeRecord(function () use (&$reads) {
            if (++$reads === 2) {
                throw new \ErrorException('file_get_contents(/secret/server/path/withdrawals-2026-12.txt): Failed to open stream');
            }

            return [];
        }));

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('The list of withdrawn permissions could not be read. Nothing was changed. Tell the person who maintains the platform.')
            ->doesntExpectOutputToContain('/secret/server/path')
            ->doesntExpectOutputToContain('ended memberships')
            ->assertFailed();

        $this->assertFalse(app()->isDownForMaintenance());
        $this->assertTrue($this->isPublic($w['unit']->fresh()));
    }
}
