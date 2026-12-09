<?php

namespace Tests\Feature\Admin;

use App\Backup\SealedCopy;
use App\Enums\Role;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BackupCopyHelpers;
use Tests\TestCase;

/** R1-34: the System page and the attention line for the encrypted backup copy. */
class SystemBackupCopyTest extends TestCase
{
    use BackupCopyHelpers;
    use RefreshDatabase;

    private const OVERDUE = 'No encrypted backup copy has reached the off-site storage for more than 8 days';

    private const NEVER = 'No encrypted backup copy has reached the off-site storage yet';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->travelTo('2026-12-09 12:00:00');
    }

    private function admin(): User
    {
        return User::factory()->withRoles(Role::Admin)->create();
    }

    public function test_the_system_page_shows_the_times_of_the_last_copy_and_the_last_transfer(): void
    {
        $this->useKeys();
        $this->localCopy('2026-12-08-030000');
        $this->localCopy('2026-12-09-030000');
        SystemValue::put(SystemValue::BACKUP_COPY_SENT_AT, '2026-12-05T04:15:00+00:00');

        $this->actingAs($this->admin())->get('/admin/system')->assertOk()
            ->assertSee('Encrypted copy')
            ->assertSee('9 December 2026, 03:00 UTC')
            ->assertSee('Sent off-site')
            ->assertSee('5 December 2026, 04:15 UTC')
            ->assertDontSee(self::OVERDUE);
    }

    public function test_the_system_page_says_not_set_up_without_a_key(): void
    {
        $this->actingAs($this->admin())->get('/admin/system')->assertOk()
            ->assertSee('Not set up: no backup public key.')
            ->assertSee('Not set up.')
            ->assertDontSee('Backup public key')
            ->assertDontSee(self::NEVER);
    }

    public function test_the_system_page_shows_the_key_fingerprint(): void
    {
        $this->useKeys();
        $expected = SealedCopy::fingerprint(SealedCopy::publicKey($this->publicLine));

        $this->actingAs($this->admin())->get('/admin/system')->assertOk()
            ->assertSee('Backup public key')
            ->assertSee($expected)
            ->assertSee('None yet.')
            ->assertSee('Not yet.');
    }

    public function test_the_system_page_never_shows_the_address_the_user_or_the_password(): void
    {
        $this->useKeys();
        $this->useStorage();
        SystemValue::put(SystemValue::BACKUP_COPY_SEND_PROBLEM, 'network');

        $page = $this->actingAs($this->admin())->get('/admin/system')->assertOk()->assertSee('The storage could not be reached.');

        foreach (['dav-sentinel', 'sentinel-user', 'sentinel-app-password', '/dav/Koofr'] as $secret) {
            $this->assertStringNotContainsString($secret, $page->getContent());
        }
    }

    public function test_attention_after_more_than_8_days_and_not_at_exactly_8(): void
    {
        $this->useKeys();
        $admin = $this->admin();

        // Exactly 8 days: fine.
        SystemValue::put(SystemValue::BACKUP_COPY_SENT_AT, now()->subDays(8)->toIso8601String());
        $this->actingAs($admin)->get('/admin')->assertOk()->assertDontSee(self::OVERDUE);
        $this->get('/admin/system')->assertDontSee(self::OVERDUE);

        // One second more.
        SystemValue::put(SystemValue::BACKUP_COPY_SENT_AT, now()->subDays(8)->subSecond()->toIso8601String());
        $this->get('/admin')->assertOk()->assertSee(self::OVERDUE)->assertSee('Open System')->assertSee('Owner: Admin');
        $this->get('/admin/system')->assertSee(self::OVERDUE);
    }

    public function test_attention_when_nothing_was_sent_yet_on_live(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->actingAs($this->admin())->get('/admin')->assertOk()->assertSee(self::NEVER);
    }

    public function test_attention_when_nothing_was_sent_yet_and_a_setting_is_filled(): void
    {
        $this->useKeys();

        $this->actingAs($this->admin())->get('/admin')->assertOk()->assertSee(self::NEVER);
    }

    public function test_no_attention_on_staging_without_settings(): void
    {
        $this->assertSame('', config('ern.backup_copy.public_key'));

        $this->actingAs($this->admin())->get('/admin')->assertOk()->assertDontSee(self::NEVER)->assertDontSee(self::OVERDUE);
    }

    public function test_the_attention_line_is_not_shown_to_anyone_without_the_admin_role(): void
    {
        $this->app->detectEnvironment(fn () => 'production');
        foreach ([Role::Reviewer, Role::FinalEditor, Role::ConferenceTeam, Role::DatabaseLead, Role::LectureTeam, Role::Editor] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin')->assertOk()
                ->assertDontSee(self::NEVER)->assertDontSee('No encrypted backup copy');
        }
    }

    public function test_the_system_page_refuses_everyone_without_the_admin_role_with_403_and_sends_a_guest_to_sign_in(): void
    {
        $this->get('/admin/system')->assertRedirect('/members/sign-in');

        $this->actingAs(User::factory()->create())->get('/admin/system')->assertForbidden();
        foreach ([Role::Reviewer, Role::FinalEditor, Role::ConferenceTeam, Role::DatabaseLead, Role::LectureTeam, Role::Editor] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin/system')->assertForbidden();
        }
    }
}
