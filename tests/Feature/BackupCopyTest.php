<?php

namespace Tests\Feature;

use App\Backup\NewestBackup;
use App\Backup\SealedCopy;
use App\Backup\SealedCopyException;
use App\Backup\SqlDumper;
use App\Backup\UnfinishedRestore;
use App\Enums\Role;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BackupCopyHelpers;
use Tests\TestCase;

/** R1-34: the nightly backup also writes an encrypted copy, sealed to the public key. */
class BackupCopyTest extends TestCase
{
    use BackupCopyHelpers;
    use DatabaseMigrations;

    private const STAMP = '2027-02-03-013000';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->travelTo('2027-02-03 01:30:00');
    }

    /** @return list<string> */
    private function files(): array
    {
        return collect(Storage::disk('backups')->files())->sort()->values()->all();
    }

    private function sealedPath(): string
    {
        return Storage::disk('backups')->path('ern-backup-'.self::STAMP.'.sealed');
    }

    /** Opens the sealed copy with the invented private key and returns the zip's path. */
    private function open(): string
    {
        $zip = Storage::disk('backups')->path('opened-'.bin2hex(random_bytes(4)).'.zip');
        SealedCopy::open($this->sealedPath(), $zip, SealedCopy::keyPair($this->privateLine));

        return $zip;
    }

    private function value(string $key): ?string
    {
        return SystemValue::query()->find($key)?->value;
    }

    public function test_the_nightly_copy_opens_to_a_dump_that_sqldumper_verify_accepts(): void
    {
        $this->useKeys();
        User::factory()->create(['first_name' => 'Ada']);

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-'.self::STAMP.'.sql.gz', 'ern-backup-'.self::STAMP.'.sealed'], $this->files());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($this->open(), \ZipArchive::CHECKCONS));
        $dump = $zip->getFromName('db-'.self::STAMP.'.sql.gz');
        $this->assertNotFalse($dump);
        $this->assertSame(Storage::disk('backups')->get('db-'.self::STAMP.'.sql.gz'), $dump);
        $this->assertSame(0, $zip->statName('db-'.self::STAMP.'.sql.gz')['comp_method'], 'The dump is stored, not compressed again.');
        $zip->close();

        // Read it as the restore would.
        file_put_contents(Storage::disk('backups')->path('check.sql.gz'), $dump);
        $in = gzopen(Storage::disk('backups')->path('check.sql.gz'), 'rb');
        (new SqlDumper)->verify($in);
        gzclose($in);
        $this->assertStringContainsString('INSERT INTO', (string) gzdecode($dump));
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SEAL_PROBLEM));
    }

    public function test_a_backup_while_a_restore_has_not_finished_is_unsure_and_gets_no_copy(): void
    {
        $this->useKeys();
        app(UnfinishedRestore::class)->begin(null);

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['unsure-'.self::STAMP.'.sql.gz'], $this->files());
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SEAL_PROBLEM));
    }

    public function test_the_copy_holds_the_list_of_ended_memberships_and_the_withdrawal_record(): void
    {
        $this->useKeys();
        $folder = config('ern.withdrawal_folder');
        mkdir($folder, 0700, true);
        $lists = [
            'ended-memberships.txt' => 'ern-ended-memberships v1 '.str_repeat('a', 64)."\n".str_repeat('b', 64)." 2027-01-05\n",
            'withdrawals-2027-01.txt' => "1767225600 unit 4 1767000000 rec speaker\n",
            'withdrawals-2027-02.txt' => "1770000000 proposal 9 1767000000 share team\n1770000100 unit 4 1767000000 adapt speaker\n",
        ];
        foreach ($lists as $name => $content) {
            file_put_contents($folder.'/'.$name, $content);
        }
        file_put_contents($folder.'/other-file.txt', 'not a list');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        foreach ($lists as $name => $content) {
            $this->assertSame($content, $zip->getFromName('erasures/'.$name), $name);
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        sort($names);
        $this->assertSame(['db-'.self::STAMP.'.sql.gz', 'erasures/ended-memberships.txt', 'erasures/withdrawals-2027-01.txt', 'erasures/withdrawals-2027-02.txt'], $names);
    }

    public function test_the_copy_carries_the_abstract_files(): void
    {
        $this->useKeys();
        $folder = config('ern.withdrawal_folder');
        mkdir($folder, 0700, true);
        $content = "1770000000 abstract 31 1767000000 hidden\n1770000100 abstract 31 1767000000 withdrawn\n";
        file_put_contents($folder.'/abstracts-2027-02.txt', $content);
        file_put_contents($folder.'/abstracts-2027-02.txt.bak', 'not a list');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        $this->assertSame($content, $zip->getFromName('erasures/abstracts-2027-02.txt'));
        $this->assertFalse($zip->getFromName('erasures/abstracts-2027-02.txt.bak'));
    }

    public function test_the_copy_carries_the_submission_files(): void
    {
        $this->useKeys();
        $folder = config('ern.withdrawal_folder');
        mkdir($folder, 0700, true);
        $content = "1770000000 submission 41 1767000000 deleted\n";
        file_put_contents($folder.'/submissions-2027-02.txt', $content);
        file_put_contents($folder.'/submissions-2027-02.txt.bak', 'not a list');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        $this->assertSame($content, $zip->getFromName('erasures/submissions-2027-02.txt'));
        $this->assertFalse($zip->getFromName('erasures/submissions-2027-02.txt.bak'));
    }

    public function test_the_copy_carries_the_searches_file(): void
    {
        $this->useKeys();
        $folder = config('ern.withdrawal_folder');
        mkdir($folder, 0700, true);
        $content = "1770000000 search 41 1767000000 emails-off\n";
        file_put_contents($folder.'/searches-2027-02.txt', $content);
        file_put_contents($folder.'/searches-2027-02.txt.bak', 'not a list');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        $this->assertSame($content, $zip->getFromName('erasures/searches-2027-02.txt'));
        $this->assertFalse($zip->getFromName('erasures/searches-2027-02.txt.bak'));
    }

    public function test_the_copy_carries_press_files(): void
    {
        $this->useKeys();
        $folder = config('ern.withdrawal_folder');
        mkdir($folder, 0700, true);
        $content = "1770000000 press 41 1767000000 hidden\n";
        file_put_contents($folder.'/press-2027-02.txt', $content);
        file_put_contents($folder.'/press-2027-02.txt.bak', 'not a list');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        $this->assertSame($content, $zip->getFromName('erasures/press-2027-02.txt'));
        $this->assertFalse($zip->getFromName('erasures/press-2027-02.txt.bak'));
    }

    public function test_the_copy_carries_the_researcher_files(): void
    {
        $this->useKeys();
        $folder = config('ern.withdrawal_folder');
        mkdir($folder, 0700, true);
        $content = "1770000000 researcher 41 1767000000 objected\n";
        file_put_contents($folder.'/researchers-2027-02.txt', $content);

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        $this->assertSame($content, $zip->getFromName('erasures/researchers-2027-02.txt'));
    }

    public function test_a_missing_list_is_simply_left_out(): void
    {
        $this->useKeys();

        $this->artisan('ern:backup-database')->assertSuccessful();

        $zip = new \ZipArchive;
        $zip->open($this->open());
        $this->assertSame(1, $zip->numFiles);
    }

    public function test_without_a_public_key_no_copy_is_written_and_the_plain_backup_works(): void
    {
        $this->assertSame('', config('ern.backup_copy.public_key'));
        SystemValue::put(SystemValue::BACKUP_COPY_SEAL_PROBLEM, 'key');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-'.self::STAMP.'.sql.gz'], $this->files());
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SEAL_PROBLEM));
    }

    public function test_without_sodium_no_copy_is_written_and_the_plain_backup_works(): void
    {
        $this->useKeys();
        SealedCopy::pretendAvailable(false);
        try {
            $this->artisan('ern:backup-database')->assertSuccessful();
        } finally {
            SealedCopy::pretendAvailable(null);
        }

        $this->assertSame(['db-'.self::STAMP.'.sql.gz'], $this->files());
        $this->assertSame('no-sodium', $this->value(SystemValue::BACKUP_COPY_SEAL_PROBLEM));
    }

    public function test_a_malformed_key_writes_no_copy_keeps_the_plain_backup_and_sends_no_failure_mail(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create();
        config(['ern.backup_copy.public_key' => 'ern-backup-public-v1:not-a-key']);

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-'.self::STAMP.'.sql.gz'], $this->files());
        $this->assertSame('key', $this->value(SystemValue::BACKUP_COPY_SEAL_PROBLEM));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_private_key_on_the_server_is_refused_and_shown_on_the_system_page(): void
    {
        $this->useKeys();
        config(['ern.backup_copy.public_key' => $this->privateLine]);
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-'.self::STAMP.'.sql.gz'], $this->files());
        $page = $this->actingAs($admin)->get('/admin/system')->assertOk()
            ->assertSee('ERN_BACKUP_PUBLIC_KEY holds a private key. Remove it from the server now and make a new key pair.');
        // The page never shows the key.
        $this->assertStringNotContainsString(substr($this->privateLine, 30, 30), $page->getContent());
    }

    public function test_the_safety_copy_of_a_restore_makes_no_encrypted_copy(): void
    {
        $this->useKeys();

        $this->artisan('ern:backup-database --no-prune')->assertSuccessful();

        $this->assertSame(['db-'.self::STAMP.'.sql.gz'], $this->files());
    }

    public function test_old_local_copies_are_deleted_and_the_newest_is_kept(): void
    {
        $this->useKeys();
        $disk = Storage::disk('backups');
        $disk->put('ern-backup-2027-01-20-030000.sealed', 'old');
        $disk->put('ern-backup-2027-02-01-013000.sealed', 'exactly two days old');
        $disk->put('ern-backup-2027-02-01-013001.sealed', 'one second younger');
        $disk->put('ern-backup-2027-01-20-030000.zip', 'a plain zip left by a killed run');
        $disk->put('ern-backup-2027-01-20-030000.sealed.part', 'a half-written copy');
        $disk->put('ern-backup-2027-02-03-000000.zip', 'a plain zip that is older than an hour');
        $disk->put('ern-backup-2027-01-20-030000.zip.aB3dE9', 'the zip extension\'s temporary file of a killed run');
        $disk->put('ern-backup-2027-02-03-000000.zip.aB3dE9', 'its temporary file, older than an hour');
        $disk->put('notes.txt', 'not ours');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame([
            'db-'.self::STAMP.'.sql.gz',
            'ern-backup-2027-02-01-013000.sealed',
            'ern-backup-2027-02-01-013001.sealed',
            'ern-backup-'.self::STAMP.'.sealed',
            'notes.txt',
        ], $this->files());
    }

    /** R1-86: anybody with the file could read it, so it goes also when no copy is made. One that a run is making now stays. */
    public function test_a_plain_zip_of_a_killed_run_goes_also_without_a_key(): void
    {
        $disk = Storage::disk('backups');
        $disk->put('ern-backup-2027-02-02-030000.zip', 'left by a killed run');
        $disk->put('ern-backup-2027-02-02-030000.zip.aB3dE9', 'left by a killed run');
        $disk->put('ern-backup-2027-02-03-011500.zip', 'being made right now');

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(['db-'.self::STAMP.'.sql.gz', 'ern-backup-2027-02-03-011500.zip'], $this->files());
    }

    public function test_no_unencrypted_zip_is_left_after_success_or_failure(): void
    {
        $this->useKeys();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $this->assertSame([], array_values(array_filter($this->files(), fn ($f) => str_ends_with($f, '.zip'))));

        // Make the sealing fail: a folder sits where the half-written file would go.
        Storage::disk('backups')->delete('ern-backup-'.self::STAMP.'.sealed');
        $this->travelTo('2027-02-04 01:30:00');
        mkdir(Storage::disk('backups')->path('ern-backup-2027-02-04-013000.sealed.part'));
        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame([], array_values(array_filter($this->files(), fn ($f) => str_ends_with($f, '.zip'))));
        $this->assertSame('write', $this->value(SystemValue::BACKUP_COPY_SEAL_PROBLEM));
        $this->assertContains('db-2027-02-04-013000.sql.gz', $this->files());
    }

    public function test_the_encrypted_copy_is_readable_by_the_owner_only(): void
    {
        $this->useKeys();

        $this->artisan('ern:backup-database')->assertSuccessful();

        $this->assertSame(0600, fileperms($this->sealedPath()) & 0777);
    }

    public function test_the_server_cannot_open_its_own_copy(): void
    {
        $this->useKeys();
        $this->artisan('ern:backup-database')->assertSuccessful();

        // Only the public key is on the server: another pair cannot open it, and the file holds no plain dump bytes.
        $this->expectException(SealedCopyException::class);
        [, $other] = SealedCopy::makeKeyPair();
        SealedCopy::open($this->sealedPath(), Storage::disk('backups')->path('x.zip'), SealedCopy::keyPair($other));
    }

    public function test_restore_and_newest_backup_ignore_sealed_files(): void
    {
        Storage::disk('backups')->put('ern-backup-2027-02-03-010000.sealed', 'x');

        $this->assertNull(app(NewestBackup::class)->at());
        $this->artisan('ern:restore-backup latest')->assertFailed()->expectsOutputToContain('There is no such backup. Nothing was changed.');
        $this->artisan('ern:restore-backup ern-backup-2027-02-03-010000.sealed')->assertFailed()->expectsOutputToContain('There is no such backup.');
        // The 30-day clean-up of the plain backups does not touch them either.
        $this->travelTo('2027-06-01 00:00:00');
        $this->artisan('ern:backup-database')->assertSuccessful();
        Storage::disk('backups')->assertExists('ern-backup-2027-02-03-010000.sealed');
    }

    public function test_the_staging_template_has_the_four_settings_empty_and_the_tests_ignore_a_developers_env(): void
    {
        $template = (string) file_get_contents(base_path('.env.staging.example'));
        foreach (['ERN_BACKUP_PUBLIC_KEY', 'ERN_BACKUP_DAV_URL', 'ERN_BACKUP_DAV_USER', 'ERN_BACKUP_DAV_PASSWORD'] as $name) {
            $this->assertMatchesRegularExpression('/^'.$name.'=$/m', $template);
            $this->assertMatchesRegularExpression('/<env name="'.$name.'" value="" force="true"\/>/', (string) file_get_contents(base_path('phpunit.xml')));
        }
        $this->assertSame(['public_key' => '', 'dav_url' => '', 'dav_user' => '', 'dav_password' => ''], config('ern.backup_copy'));
    }
}
