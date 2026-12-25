<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Http\Controllers\Admin\AssemblyInvitationController;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\User;
use App\Support\SeenStamp;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-07: access to every address of the Assembly tab. */
class AssemblyAccessTest extends TestCase
{
    use RefreshDatabase;

    private Assembly $draft;

    private Assembly $invited;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-09 12:00:00');
        $base = ['title' => 'Invented assembly', 'format' => 'in_person', 'starts_at' => '2027-03-12 17:00:00', 'timezone' => 'Europe/Berlin', 'place' => 'Invented hall', 'agenda' => "One\nTwo"];
        $this->draft = (new Assembly)->forceFill($base + ['status' => Assembly::DRAFT]);
        $this->draft->save();
        $this->invited = (new Assembly)->forceFill($base + ['status' => Assembly::INVITED]);
        $this->invited->save();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, int}> method, address ({d} draft, {i} invited), status of an admin */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/assembly', 200],
            'new' => ['get', '/admin/assembly/new', 200],
            'store' => ['post', '/admin/assembly', 302],
            'edit' => ['get', '/admin/assembly/{d}', 200],
            'update' => ['put', '/admin/assembly/{d}', 302],
            'delete' => ['delete', '/admin/assembly/{d}', 302],
            'cancel page' => ['get', '/admin/assembly/{i}/cancel', 200],
            'cancel' => ['post', '/admin/assembly/{i}/cancel', 302],
        ];
    }

    /** @return array<string, mixed> */
    private function body(string $method): array
    {
        return in_array($method, ['post', 'put'], true)
            ? ['title' => 'Changed', 'date' => '2027-04-12', 'time' => '18:00', 'timezone' => 'Europe/Berlin', 'format' => 'in_person', 'place' => 'A hall', 'agenda' => 'One']
            : [];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace(['{d}', '{i}'], [(string) $this->draft->id, (string) $this->invited->id], $address);
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $this->body($method));
    }

    private function snapshot(): string
    {
        return json_encode([Assembly::orderBy('id')->get()->toArray(), MemberAdminLog::count(), MemberMailing::count()]);
    }

    public function test_an_unknown_id_is_refused_like_a_known_one(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->get('/admin/assembly/999999')->assertForbidden();
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/assembly/999999')->assertNotFound();
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $address, int $status): void
    {
        $this->asUser(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_a_member_an_editor_a_lecture_team_member_a_database_lead_and_the_conference_team_are_refused_with_403(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_admin_is_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $response = $this->asUser(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, $address);
        $response->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_tab_shows_only_for_admins(): void
    {
        $tab = 'class="x-tab" href="'.url('/admin/assembly').'"';
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin')->assertSee($tab, false);
        foreach ([Role::Editor, Role::LectureTeam, Role::DatabaseLead, Role::ConferenceTeam] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin')->assertDontSee($tab, false);
        }
    }

    /** @return array<string, array{string, string, int}> R8-08: the invitation; method, address, status of an admin with a fresh password check */
    public static function inviteAddresses(): array
    {
        return [
            'invite page' => ['get', '/admin/assembly/{d}/invite', 200],
            'invite' => ['post', '/admin/assembly/{d}/invite', 302],
        ];
    }

    private function inviteAs(?User $user, string $method, string $address, bool $confirmed = true): TestResponse
    {
        config(['mail.default' => 'smtp', 'mail.from.address' => 'board@example.test']);
        $address = str_replace('{d}', (string) $this->draft->id, $address);
        $client = $confirmed ? $this->withSession(['auth.password_confirmed_at' => now()->unix()]) : $this;
        $client = $user ? $client->actingAs($user) : $client;

        return $client->{$method}($address, $method === 'get' ? [] : ['seen' => SeenStamp::of($this->draft->fresh(), AssemblyInvitationController::SENT_COLUMNS)]);
    }

    #[DataProvider('inviteAddresses')]
    public function test_an_admin_passes_the_invitation_addresses_with_a_fresh_password_check(string $method, string $address, int $status): void
    {
        $this->inviteAs(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('inviteAddresses')]
    public function test_an_admin_without_a_fresh_check_sees_the_password_page_first_and_nothing_is_created(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();

        $this->inviteAs(User::factory()->withRoles(Role::Admin)->create(), $method, $address, false)->assertRedirect('/members/confirm-password');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('inviteAddresses')]
    public function test_other_roles_get_403_without_a_password_page_and_nothing_is_created(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $user = User::factory()->withRoles(...$roles)->create();
            $this->inviteAs($user, $method, $address, false)->assertForbidden();
            $this->inviteAs($user, $method, $address, true)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('inviteAddresses')]
    public function test_a_guest_is_sent_to_sign_in_from_the_invitation_addresses(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->inviteAs(null, $method, $address, false)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('inviteAddresses')]
    public function test_an_unapproved_admin_is_refused_on_the_invitation_addresses(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $response = $this->inviteAs(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, $address);
        $response->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('inviteAddresses')]
    public function test_an_unknown_id_answers_404_on_the_invitation_addresses(string $method, string $address, int $status = 0): void
    {
        $this->inviteAs(User::factory()->withRoles(Role::Admin)->create(), $method, str_replace('{d}', '999999', $address).'', true)->assertNotFound();
    }

    /** @return array<string, array{string, string, int}> R8-10: start, end and attendance; method, address ({i} invited, {o} open, {r} a row of the open one), status of an admin */
    public static function attendanceAddresses(): array
    {
        return [
            'open' => ['post', '/admin/assembly/{i}/open', 302],
            'end' => ['post', '/admin/assembly/{o}/end', 302],
            'attendance page' => ['get', '/admin/assembly/{o}/attendance', 200],
            'attendance add' => ['post', '/admin/assembly/{o}/attendance', 302],
            'attendance remove' => ['post', '/admin/assembly/{o}/attendance/{r}/remove', 302],
        ];
    }

    private function attendanceAs(?User $user, string $method, string $address): TestResponse
    {
        $open = (new Assembly)->forceFill(['title' => 'Open one', 'format' => 'in_person', 'starts_at' => '2027-03-12 17:00:00', 'timezone' => 'Europe/Berlin', 'place' => 'Invented hall', 'agenda' => 'One', 'status' => Assembly::OPEN]);
        $open->save();
        $row = (new AssemblyAttendance)->forceFill(['assembly_id' => $open->id, 'user_id' => null, 'name' => 'Invented Person', 'checked_in_at' => now()]);
        $row->save();
        $address = str_replace(['{i}', '{o}', '{r}'], [(string) $this->invited->id, (string) $open->id, (string) $row->id], $address);
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $method === 'post' ? ['member' => (string) User::factory()->ordinary()->create()->id] : []);
    }

    #[DataProvider('attendanceAddresses')]
    public function test_an_admin_passes_the_attendance_addresses(string $method, string $address, int $status): void
    {
        $this->attendanceAs(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status);
    }

    #[DataProvider('attendanceAddresses')]
    public function test_a_guest_is_sent_to_sign_in_from_the_attendance_addresses(string $method, string $address, int $status = 0): void
    {
        $this->attendanceAs(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame(0, MemberAdminLog::whereIn('action', ['assembly_opened', 'assembly_ended', 'attendance_added', 'attendance_removed'])->count());
    }

    #[DataProvider('attendanceAddresses')]
    public function test_other_roles_are_refused_with_403_on_the_attendance_addresses_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $user = User::factory()->withRoles(...$roles)->create();
            $response = $this->attendanceAs($user, $method, $address);
            $response->assertForbidden();
        }
        $this->assertSame(0, AssemblyAttendance::query()->whereNotNull('left_at')->count());
        $this->assertSame(0, MemberAdminLog::whereIn('action', ['assembly_opened', 'assembly_ended', 'attendance_added', 'attendance_removed'])->count());
        $this->assertSame(0, Assembly::where('status', Assembly::ENDED)->count());
    }

    #[DataProvider('attendanceAddresses')]
    public function test_an_unapproved_admin_is_refused_on_the_attendance_addresses(string $method, string $address, int $status = 0): void
    {
        $response = $this->attendanceAs(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, $address);
        $response->assertForbidden();
        $this->assertSame(0, MemberAdminLog::whereIn('action', ['assembly_opened', 'assembly_ended', 'attendance_added', 'attendance_removed'])->count());
    }

    #[DataProvider('attendanceAddresses')]
    public function test_an_unknown_id_is_refused_on_the_attendance_addresses(string $method, string $address, int $status = 0): void
    {
        $address = preg_replace('/\{[ior]\}/', '999999', $address);
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->{$method}($address)->assertForbidden();
    }
}
