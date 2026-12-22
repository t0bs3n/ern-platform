<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use App\Teaching\UnitPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-05: access to the six new addresses (permissions, slides, deleting a unit), for every role. */
class TeachingSpeakerAccessTest extends TestCase
{
    use MakesSlideFiles;
    use RefreshDatabase;

    private TeachingUnit $unit;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->unit = TeachingUnit::factory()->recordingOnly()->create(['permission_slides_share' => true]);
        $this->file = 'teaching/units/'.$this->unit->id.'/slides-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($this->file, '%PDF-1.4 invented');
        $this->unit->forceFill(['slides_path' => $this->file, 'slides_ext' => 'pdf'])->save();
    }

    protected function tearDown(): void
    {
        $this->tearDownSlideFiles();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, int, bool}> method, address with {u}, the status of an allowed role, whether only admins pass */
    public static function addresses(): array
    {
        return [
            'save the permissions' => ['put', '/admin/teaching/units/{u}/permissions', 302, false],
            'download the slides' => ['get', '/admin/teaching/units/{u}/slides', 200, false],
            'add the slides' => ['post', '/admin/teaching/units/{u}/slides', 302, false],
            'remove the slides' => ['delete', '/admin/teaching/units/{u}/slides', 302, false],
            'the delete page' => ['get', '/admin/teaching/units/{u}/delete', 200, true],
            'delete the unit' => ['delete', '/admin/teaching/units/{u}', 302, true],
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace('{u}', (string) $this->unit->id, $address);
        $body = match (true) {
            $method === 'put' => ['permission_recording' => '1', 'permission_slides_share' => '1', 'permission_slides_adapt' => '1', 'permissions_paper_date' => '2026-11-02',
                'permissions_stamp' => UnitPermissions::fingerprint($this->unit->fresh())],
            $method === 'post' => ['slides' => $this->pdfFile(), 'draft_saved_at' => (string) UnitDraft::stamp($this->unit->fresh())],
            $method === 'delete' && str_ends_with($address, '/slides') => ['draft_saved_at' => (string) UnitDraft::stamp($this->unit->fresh())],
            default => [],
        };
        // The fresh password check is not what this test is about: every signed-in user has it, so the roles are what decides.
        $client = $user ? $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'rows' => DB::table('teaching_units')->get()->map(fn ($r) => (array) $r)->all(),
            'files' => Storage::disk('local')->allFiles(),
            'logs' => TeachingLog::count(),
        ];
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0, bool $adminOnly = false): void
    {
        $before = $this->snapshot();

        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_members_editors_database_leads_reviewers_and_the_conference_roles_are_refused(string $method, string $address, int $status = 0, bool $adminOnly = false): void
    {
        $before = $this->snapshot();

        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_the_lecture_team_passes_except_on_the_two_admin_addresses(string $method, string $address, int $status = 0, bool $adminOnly = false): void
    {
        $before = $this->snapshot();
        $response = $this->send(User::factory()->withRoles(Role::LectureTeam)->create(), $method, $address);

        if ($adminOnly) {
            $response->assertForbidden();
            $this->assertSame($before, $this->snapshot());

            return;
        }
        $response->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $address, int $status = 0, bool $adminOnly = false): void
    {
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    public function test_the_delete_addresses_check_the_gate_before_the_password(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        // No fresh password check at all: still 403, not a redirect to the password page.
        $this->actingAs($team)->get('/admin/teaching/units/'.$this->unit->id.'/delete')->assertForbidden();
        $this->actingAs($team)->delete('/admin/teaching/units/'.$this->unit->id)->assertForbidden();
    }

    public function test_a_non_numeric_or_unknown_unit_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        foreach (['abc', '999999'] as $u) {
            $this->actingAs($team)->put('/admin/teaching/units/'.$u.'/permissions', [])->assertNotFound();
            $this->actingAs($team)->get('/admin/teaching/units/'.$u.'/slides')->assertNotFound();
            $this->actingAs($team)->post('/admin/teaching/units/'.$u.'/slides', [])->assertNotFound();
            $this->actingAs($team)->delete('/admin/teaching/units/'.$u.'/slides', [])->assertNotFound();
        }
    }

    public function test_the_pages_and_the_download_are_not_stored(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->assertStringContainsString('no-store', (string) $this->actingAs($team)->get('/admin/teaching/units/'.$this->unit->id.'/slides')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->actingAs($team)->get('/admin/teaching/units/'.$this->unit->id)->headers->get('Cache-Control'));
    }

    public function test_the_new_views_never_print_unescaped(): void
    {
        foreach (['_permissions', '_slides', 'delete'] as $name) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/admin/teaching/'.$name.'.blade.php')), $name);
        }
    }
}
