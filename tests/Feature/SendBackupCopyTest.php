<?php

namespace Tests\Feature;

use App\Backup\OffsiteStorage;
use App\Enums\Role;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\PendingCommand;
use Tests\Support\BackupCopyHelpers;
use Tests\TestCase;

/** R1-34: the weekly transfer of the encrypted copy. A fake WebDAV server, no network. */
class SendBackupCopyTest extends TestCase
{
    use BackupCopyHelpers;
    use RefreshDatabase;

    private const COPY = 'ern-backup-2026-12-09-030000.sealed';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        Sleep::fake();
        Exceptions::fake();
        $this->travelTo('2026-12-09 12:00:00');
        $this->useKeys();
        $this->useStorage();
    }

    private function send(): PendingCommand
    {
        return $this->artisan('ern:send-backup-copy');
    }

    private function value(string $key): ?string
    {
        return SystemValue::query()->find($key)?->value;
    }

    public function test_the_copy_is_put_into_the_configured_folder_with_basic_auth_and_its_exact_bytes(): void
    {
        $this->localCopy('2026-12-09-030000', 5000);
        $bytes = Storage::disk('backups')->get(self::COPY);

        $this->send()->assertSuccessful()->expectsOutputToContain('Sent '.self::COPY.' to the off-site storage.');

        $put = $this->davRequests('PUT');
        $this->assertCount(1, $put);
        $this->assertSame(self::DAV_URL.'/'.self::COPY, $put[0]->url());
        $this->assertSame($bytes, $put[0]->body());
        $this->assertSame('Basic '.base64_encode(self::DAV_USER.':'.self::DAV_PASSWORD), $put[0]->header('Authorization')[0]);
        $this->assertSame([$bytes], array_values($this->remote));
        // The local copy stays, and the success is recorded.
        Storage::disk('backups')->assertExists(self::COPY);
        $this->assertSame(self::COPY, $this->value(SystemValue::BACKUP_COPY_SENT_FILE));
        $this->assertSame('2026-12-09 12:00:00', SystemValue::time(SystemValue::BACKUP_COPY_SENT_AT)->utc()->format('Y-m-d H:i:s'));
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM));
    }

    public function test_it_is_scheduled_nightly_and_sends_once_a_week(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'ern:send-backup-copy'));
        $this->assertNotNull($event);
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);

        $this->localCopy('2026-12-09-030000');
        $this->send()->assertSuccessful();
        $this->assertCount(1, $this->davRequests('PUT'));

        // The next night: nothing.
        $this->travelTo('2026-12-10 03:30:00');
        $this->localCopy('2026-12-10-030000');
        $this->send()->assertSuccessful()->expectsOutputToContain('less than a week ago');
        $this->assertCount(1, $this->davRequests('PUT'));

        // Day 7 at 03:30 is 6 days 15 hours after the send: due.
        $this->travelTo('2026-12-16 03:30:00');
        $this->localCopy('2026-12-16-030000');
        $this->send()->assertSuccessful();
        $this->assertCount(2, $this->davRequests('PUT'));
    }

    public function test_it_waits_while_the_last_send_is_less_than_6_days_12_hours_old(): void
    {
        SystemValue::put(SystemValue::BACKUP_COPY_SENT_AT, now()->subDays(6)->subHours(12)->addSecond()->toIso8601String());
        $this->localCopy('2026-12-09-030000');
        $this->send()->assertSuccessful();
        $this->assertCount(0, $this->davRequests());

        $this->travel(2)->seconds();
        $this->send()->assertSuccessful();
        $this->assertCount(1, $this->davRequests('PUT'));
    }

    public function test_nothing_is_sent_when_the_storage_is_not_set_up(): void
    {
        config(['ern.backup_copy' => ['public_key' => '', 'dav_url' => '', 'dav_user' => '', 'dav_password' => '']]);
        SystemValue::put(SystemValue::BACKUP_COPY_SEND_PROBLEM, 'network');
        $this->localCopy('2026-12-09-030000');

        $this->send()->assertSuccessful()->expectsOutputToContain('The off-site storage is not set up. Nothing was sent.');

        $this->assertCount(0, $this->davRequests());
        // No problem on staging: an old one is cleared.
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM));
    }

    public function test_a_partly_filled_setting_is_reported(): void
    {
        foreach (['public_key', 'dav_url', 'dav_user', 'dav_password'] as $empty) {
            config(['ern.backup_copy.'.$empty => '']);
            $this->localCopy('2026-12-09-030000');

            $this->send()->assertFailed()->expectsOutputToContain('The off-site storage is only partly set up in .env.');

            $this->assertSame('not-set-up', $this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM), $empty);
            $this->assertCount(0, $this->davRequests());
            $this->useKeys();
            $this->useStorage();
        }
    }

    public function test_an_address_with_a_name_or_password_or_without_https_is_refused_without_a_request(): void
    {
        $this->localCopy('2026-12-09-030000');
        $bad = [
            'http://dav-sentinel.example.test/dav/ern',
            'https://someone:pw-sentinel@dav-sentinel.example.test/dav/ern',
            'https://someone@dav-sentinel.example.test/dav/ern',
            'https://dav-sentinel.example.test/dav/ern?token=pw-sentinel',
            'https://dav-sentinel.example.test/dav/ern#frag',
            'ftp://dav-sentinel.example.test/dav/ern',
            'dav-sentinel.example.test/dav/ern',
        ];
        foreach ($bad as $url) {
            config(['ern.backup_copy.dav_url' => $url]);

            $this->send()->assertFailed()->expectsOutputToContain('ERN_BACKUP_DAV_URL must be an https address without a name or password in it.')->doesntExpectOutputToContain('pw-sentinel');

            $this->assertSame('url', $this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM), $url);
        }
        $this->assertCount(0, $this->davRequests());
    }

    public function test_only_own_copies_older_than_30_days_are_deleted(): void
    {
        $this->localCopy('2026-12-09-030000');
        $this->remote = [
            'ern-backup-2026-10-01-030000.sealed' => 'old own copy',
            'ern-backup-2026-12-01-030000.sealed' => 'recent own copy',
            'ern-backup-2026-11-09-120000.sealed' => 'exactly 30 days old',
            'notes.txt' => 'not ours',
            'ern-backup-2026-09-01-030000.sealed.bak' => 'not our name',
            'ern-backup-2026-13-45-250000.sealed' => 'not a real date',
        ];
        $this->remoteExtra = [
            ['href' => '/dav/Koofr/ern-backups/ern-backup-2026-09-02-030000.sealed/', 'collection' => true, 'size' => null],
            ['href' => '/dav/Koofr/ern-backups/sub/ern-backup-2026-09-03-030000.sealed', 'collection' => false, 'size' => 5],
            ['href' => '/dav/Koofr/ern-backup-2026-09-04-030000.sealed', 'collection' => false, 'size' => 5],
            ['href' => '/dav/Koofr/ern-backups/%2e%2e/ern-backup-2026-09-05-030000.sealed', 'collection' => false, 'size' => 5],
            ['href' => '/dav/Koofr/ern-backups/%2e%2e', 'collection' => false, 'size' => 5],
            ['href' => '/dav/Koofr/ern-backups/%2Fern-backup-2026-09-06-030000.sealed', 'collection' => false, 'size' => 5],
            ['href' => 'https://other-host.example.test/dav/Koofr/ern-backups/ern-backup-2026-09-07-030000.sealed', 'collection' => false, 'size' => 5],
        ];

        $this->send()->assertSuccessful()->expectsOutputToContain('Deleted 2 old copy(ies)');

        // The listing says a host name only inside the href of the last extra entry. It has the right folder path, but we
        // build the address ourselves from the configured folder, so the other host is never called.
        $this->assertSame([
            '/dav/Koofr/ern-backups/ern-backup-2026-09-07-030000.sealed',
            '/dav/Koofr/ern-backups/ern-backup-2026-10-01-030000.sealed',
        ], collect($this->deleted)->sort()->values()->all());
        foreach ($this->davRequests() as $request) {
            $this->assertSame(self::DAV_HOST, parse_url($request->url(), PHP_URL_HOST));
        }
        $this->assertArrayHasKey('ern-backup-2026-12-01-030000.sealed', $this->remote);
        $this->assertArrayHasKey('ern-backup-2026-11-09-120000.sealed', $this->remote);
        $this->assertArrayHasKey('notes.txt', $this->remote);
        $this->assertArrayHasKey(self::COPY, $this->remote);
    }

    public function test_no_clean_up_when_the_new_copy_is_not_in_the_listing(): void
    {
        $this->localCopy('2026-12-09-030000');
        $this->remote = ['ern-backup-2026-10-01-030000.sealed' => 'old own copy'];
        $this->hideUploadFromListing = true;

        $this->send()->assertFailed()->expectsOutputToContain('The copy did not arrive complete.');

        $this->assertSame('incomplete', $this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM));
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SENT_AT));
        // Only the incomplete upload was deleted. The old copy stayed.
        $this->assertSame(['/dav/Koofr/ern-backups/'.self::COPY], $this->deleted);
        $this->assertArrayHasKey('ern-backup-2026-10-01-030000.sealed', $this->remote);
    }

    public function test_a_size_mismatch_fails_and_deletes_the_incomplete_upload(): void
    {
        $this->localCopy('2026-12-09-030000');
        $this->listedSizeDelta = -1;

        $this->send()->assertFailed()->expectsOutputToContain('The copy did not arrive complete.');

        $this->assertSame('incomplete', $this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM));
        $this->assertSame(['/dav/Koofr/ern-backups/'.self::COPY], $this->deleted);
        $this->assertArrayNotHasKey(self::COPY, $this->remote);
        Storage::disk('backups')->assertExists(self::COPY);
    }

    public function test_a_failed_upload_keeps_the_local_copy_and_shows_on_the_system_page(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $cases = [
            [401, 'The storage refused the sign-in. Check the user and the app password.'],
            [403, 'The storage refused the sign-in. Check the user and the app password.'],
            [404, 'The storage did not find the folder.'],
            [409, 'The storage did not find the folder.'],
            [507, 'The storage is full.'],
            ['connection', 'The storage could not be reached.'],
            [418, 'The storage answered with an error (code 418).'],
            [302, 'The storage answered with an error (code 302).'],
        ];
        foreach ($cases as [$answer, $sentence]) {
            $this->localCopy('2026-12-09-030000');
            // 5xx and connection errors are tried twice.
            $this->putAnswers = [$answer, $answer];

            $this->send()->assertFailed()->expectsOutputToContain($sentence);

            Storage::disk('backups')->assertExists(self::COPY);
            $this->assertNull($this->value(SystemValue::BACKUP_COPY_SENT_AT), (string) $answer);
            $this->actingAs($admin)->get('/admin/system')->assertOk()->assertSee($sentence);
        }
    }

    public function test_a_too_many_requests_answer_is_retried_once(): void
    {
        $this->localCopy('2026-12-09-030000');
        $this->putAnswers = [429, 201];

        $this->send()->assertSuccessful();

        $this->assertCount(2, $this->davRequests('PUT'));
        Sleep::assertSequence([Sleep::for(30)->seconds()]);
    }

    public function test_no_retry_when_the_first_attempt_used_so_much_time_that_the_run_could_not_end(): void
    {
        $name = $this->localCopy('2026-12-09-030000');
        // A copy of 100 MB (a sparse file): its upload may take 250 seconds.
        $path = Storage::disk('backups')->path($name);
        $handle = fopen($path, 'wb');
        ftruncate($handle, 100 * 1048576);
        fclose($handle);
        clearstatcache();
        $this->assertSame(250, OffsiteStorage::uploadSeconds($path));
        // The first attempt runs into its timeout after 300 seconds: 300 + 30 + 250 is more than 540.
        $this->onPut = fn () => $this->travel(300)->seconds();
        $this->putAnswers = ['connection', 201];

        $this->send()->assertFailed()->expectsOutputToContain('The storage could not be reached.');

        $this->assertCount(1, $this->davRequests('PUT'));
        Sleep::assertNeverSlept();
        $this->assertSame('network', $this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM));
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_SENT_AT));
        Storage::disk('backups')->assertExists($name);
    }

    public function test_the_upload_timeout_grows_with_the_size_and_is_capped(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'ern-size-');
        try {
            $this->assertSame(150, OffsiteStorage::uploadSeconds($file));
            $handle = fopen($file, 'wb');
            ftruncate($handle, 40 * 1048576 + 1);
            fclose($handle);
            clearstatcache();
            $this->assertSame(191, OffsiteStorage::uploadSeconds($file));
            $handle = fopen($file, 'wb');
            ftruncate($handle, 900 * 1048576);
            fclose($handle);
            clearstatcache();
            $this->assertSame(480, OffsiteStorage::uploadSeconds($file));
        } finally {
            @unlink($file);
        }
    }

    public function test_a_server_error_is_retried_once(): void
    {
        $this->localCopy('2026-12-09-030000');
        $this->putAnswers = [503, 201];

        $this->send()->assertSuccessful();

        $this->assertCount(2, $this->davRequests('PUT'));
        Sleep::assertSleptTimes(1);
        Sleep::assertSequence([Sleep::for(30)->seconds()]);

        // A client error is not retried.
        $this->remote = [];
        SystemValue::forget(SystemValue::BACKUP_COPY_SENT_AT);
        $this->putAnswers = [401, 201];
        $this->send()->assertFailed();
        $this->assertCount(3, $this->davRequests('PUT'));
    }

    public function test_a_redirect_is_not_followed(): void
    {
        $this->localCopy('2026-12-09-030000');
        // The fake never follows a redirect itself, so look at what the client is set to do.
        $storage = OffsiteStorage::from(self::DAV_URL, self::DAV_USER, self::DAV_PASSWORD);
        $client = (new \ReflectionMethod($storage, 'client'))->invoke($storage);
        $options = (new \ReflectionProperty($client, 'options'))->getValue($client);
        $this->assertFalse($options['allow_redirects']);
        $this->assertNotFalse($options['verify'] ?? true);

        $this->putAnswers = [302];

        $this->send()->assertFailed()->expectsOutputToContain('The storage answered with an error (code 302).');

        $this->assertCount(1, $this->davRequests());
    }

    public function test_a_failed_clean_up_keeps_the_send_successful_and_shows_on_the_system_page(): void
    {
        $this->localCopy('2026-12-09-030000');
        $this->remote = ['ern-backup-2026-10-01-030000.sealed' => 'old own copy'];
        $this->deleteStatus = 500;

        $this->send()->assertSuccessful()->expectsOutputToContain('could not be deleted this time');

        $this->assertNotNull(SystemValue::time(SystemValue::BACKUP_COPY_SENT_AT));
        $this->assertNotNull($this->value(SystemValue::BACKUP_COPY_CLEANUP_PROBLEM_AT));
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->get('/admin/system')->assertSee('Old copies at the off-site storage could not be deleted');

        // The next successful clean-up clears the line.
        $this->deleteStatus = null;
        SystemValue::put(SystemValue::BACKUP_COPY_SENT_AT, now()->subDays(8)->toIso8601String());
        $this->send()->assertSuccessful();
        $this->assertNull($this->value(SystemValue::BACKUP_COPY_CLEANUP_PROBLEM_AT));
        $this->assertArrayNotHasKey('ern-backup-2026-10-01-030000.sealed', $this->remote);
    }

    public function test_a_copy_older_than_two_days_is_not_sent(): void
    {
        $this->localCopy('2026-12-07-115959'); // 48 hours and 1 second before 12:00
        $this->send()->assertFailed()->expectsOutputToContain('There is no encrypted copy from the last two days.');
        $this->assertSame('no-copy', $this->value(SystemValue::BACKUP_COPY_SEND_PROBLEM));
        $this->assertCount(0, $this->davRequests());

        $this->localCopy('2026-12-07-120000'); // exactly 48 hours
        $this->send()->assertSuccessful();
        $this->assertCount(1, $this->davRequests('PUT'));
    }

    public function test_no_secret_or_address_appears_in_the_log_the_output_the_system_page_or_reported_exceptions(): void
    {
        $logged = [];
        Log::listen(function ($message) use (&$logged) {
            $logged[] = $message->message.' '.json_encode($message->context);
        });
        $secrets = ['dav-sentinel', 'sentinel-user', 'sentinel-app-password', '/dav/Koofr', 'ern-backups'];
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->localCopy('2026-12-09-030000');

        $outputs = [];
        foreach (['connection', 401, 404, 507, 500, 302] as $answer) {
            $this->putAnswers = [$answer, $answer];
            $this->remote = [];
            $code = Artisan::call('ern:send-backup-copy');
            $this->assertSame(1, $code);
            $outputs[] = Artisan::output();
            $outputs[] = $this->actingAs($admin)->get('/admin/system')->assertOk()->getContent();
        }
        // A failing listing and a failing clean-up too.
        $this->putAnswers = [];
        $this->propfindStatus = 500;
        Artisan::call('ern:send-backup-copy');
        $outputs[] = Artisan::output();
        $this->propfindStatus = 207;
        $this->remote = ['ern-backup-2026-10-01-030000.sealed' => 'x'];
        $this->deleteStatus = 500;
        Artisan::call('ern:send-backup-copy');
        $outputs[] = Artisan::output();
        $outputs[] = $this->actingAs($admin)->get('/admin/system')->assertOk()->getContent();

        $everything = implode("\n", [...$outputs, ...$logged, json_encode(SystemValue::all()->toArray())]);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $everything, $secret);
        }
        $this->assertNotEmpty($logged);
        Exceptions::assertNothingReported();
    }
}
