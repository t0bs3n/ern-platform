<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\UnitDraft;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-02: access to every address of the teaching library in the Teaching tab. */
class TeachingAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private TeachingUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unit = TeachingUnit::factory()->create();
    }

    /** @return array<string, array{string, string, int}> method, address with {u} for the unit id, status of an allowed role */
    public static function addresses(): array
    {
        return [
            'redirect' => ['get', '/admin/teaching', 302],
            'library' => ['get', '/admin/teaching/library', 200],
            'create' => ['post', '/admin/teaching/library', 302],
            'editor' => ['get', '/admin/teaching/units/{u}', 200],
            'save' => ['put', '/admin/teaching/units/{u}', 302],
            'preview' => ['get', '/admin/teaching/units/{u}/preview', 200],
        ];
    }

    /** @return array<string, mixed> */
    private function body(string $method, string $address): array
    {
        if ($method === 'post') {
            return ['title' => 'A new invented lecture'];
        }
        if ($method === 'put') {
            return [
                'title' => 'A renamed invented lecture', 'draft_saved_at' => '',
                'recording_url' => 'https://youtu.be/AbC_dEf-123', 'recording_minutes' => '45', 'recorded_on' => '2026-11-05', 'recorded_where' => 'at ERNC26',
                'chapters' => '0:00 Introduction', 'transcript' => '0:12 Welcome', 'transcript_checked' => '1',
            ];
        }

        return [];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace('{u}', (string) $this->unit->id, $address);
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $this->body($method, $address));
    }

    private function assertNothingWritten(): void
    {
        $this->assertSame(1, TeachingUnit::count());
        $this->assertNull($this->unit->fresh()->draft);
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertNothingWritten();
    }

    #[DataProvider('addresses')]
    public function test_members_editors_database_leads_and_reviewers_are_refused(string $method, string $address, int $status = 0): void
    {
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertNothingWritten();
    }

    #[DataProvider('addresses')]
    public function test_conference_team_and_final_editor_are_refused(string $method, string $address, int $status = 0): void
    {
        foreach ([Role::ConferenceTeam, Role::FinalEditor] as $role) {
            $this->asUser(User::factory()->withRoles($role)->create(), $method, $address)->assertForbidden();
        }
        $this->assertNothingWritten();
    }

    #[DataProvider('addresses')]
    public function test_the_lecture_team_passes(string $method, string $address, int $status): void
    {
        $this->asUser(User::factory()->withRoles(Role::LectureTeam)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $address, int $status): void
    {
        $this->asUser(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    public function test_a_non_numeric_or_unknown_unit_answers_404(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        foreach (['/admin/teaching/units/abc', '/admin/teaching/units/999999', '/admin/teaching/units/abc/preview', '/admin/teaching/units/999999/preview'] as $address) {
            $this->actingAs($user)->get($address)->assertNotFound();
        }
        $this->actingAs($user)->put('/admin/teaching/units/999999', ['title' => 'X', 'draft_saved_at' => ''])->assertNotFound();
        $this->actingAs($user)->put('/admin/teaching/units/abc', ['title' => 'X', 'draft_saved_at' => ''])->assertNotFound();
    }

    public function test_the_tab_link_points_to_the_proposals(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::LectureTeam)->create())->get('/admin')
            ->assertSee('class="x-tab" href="'.url('/admin/teaching/proposals').'"', false);
    }

    public function test_the_old_tab_address_forwards_to_the_proposals(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::LectureTeam)->create())->get('/admin/teaching')
            ->assertRedirect('/admin/teaching/proposals');
    }

    public function test_the_new_addresses_are_not_stored(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        foreach (['/admin/teaching/library', '/admin/teaching/units/'.$this->unit->id, '/admin/teaching/units/'.$this->unit->id.'/preview'] as $address) {
            $this->assertStringContainsString('no-store', (string) $this->actingAs($user)->get($address)->headers->get('Cache-Control'), $address);
        }
    }

    /** @return array<string, array{string, string, string}> method, address with {u} and {p}, the body: a field list for the request */
    public static function readingAndPublishAddresses(): array
    {
        return [
            'editor with a search' => ['get', '/admin/teaching/units/{u}?q=invented', 'none'],
            'add a reading' => ['post', '/admin/teaching/units/{u}/readings', 'add'],
            'move a reading' => ['post', '/admin/teaching/units/{u}/readings/move', 'move'],
            'remove a reading' => ['delete', '/admin/teaching/units/{u}/readings/{p}', 'stamp'],
            'publish' => ['post', '/admin/teaching/units/{u}/publish', 'publish'],
            'take offline' => ['post', '/admin/teaching/units/{u}/offline', 'none'],
        ];
    }

    /** A published unit with a saved draft and two readings in it, a third publication to add. @return array{TeachingUnit, list<Publication>} */
    private function drafted(): array
    {
        [$a, $b, $c] = Publication::factory()->count(3)->create()->all();
        $unit = TeachingUnit::factory()->recordingOnly()->create();
        $unit->forceFill([
            'draft' => array_replace(UnitDraft::merge($unit, []), ['publication_ids' => [$a->id, $b->id]]),
            'draft_saved_at' => Carbon::createFromTimestamp(1_700_000_000), 'draft_saved_by' => null,
        ])->save();

        return [$unit, [$a, $b, $c]];
    }

    /** @return array<string, mixed> */
    private function snapshot(TeachingUnit $unit): array
    {
        return [
            'row' => (array) DB::table('teaching_units')->where('id', $unit->id)->first(),
            'readings' => DB::table('teaching_unit_publication')->orderBy('position')->get()->map(fn ($r) => (array) $r)->all(),
            'logs' => TeachingLog::count(),
        ];
    }

    private function asUserOnNew(?User $user, string $method, string $address, string $body, TeachingUnit $unit, array $pubs): TestResponse
    {
        $address = str_replace(['{u}', '{p}'], [(string) $unit->id, (string) $pubs[1]->id], $address);
        $data = match ($body) {
            'add' => ['publication_id' => $pubs[2]->id, 'draft_saved_at' => '1700000000'],
            'move' => ['publication_id' => $pubs[1]->id, 'direction' => 'up', 'draft_saved_at' => '1700000000'],
            'stamp' => ['draft_saved_at' => '1700000000'],
            'publish' => ['status' => 'draft', 'draft_saved_at' => '1700000000'],
            default => [],
        };
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $data);
    }

    #[DataProvider('readingAndPublishAddresses')]
    public function test_a_guest_is_sent_to_sign_in_on_the_reading_and_publish_addresses(string $method, string $address, string $body): void
    {
        [$unit, $pubs] = $this->drafted();
        $before = $this->snapshot($unit);

        $this->asUserOnNew(null, $method, $address, $body, $unit, $pubs)->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshot($unit));
    }

    #[DataProvider('readingAndPublishAddresses')]
    public function test_every_other_role_is_refused_on_the_reading_and_publish_addresses(string $method, string $address, string $body): void
    {
        [$unit, $pubs] = $this->drafted();
        $before = $this->snapshot($unit);

        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $this->asUserOnNew(User::factory()->withRoles(...$roles)->create(), $method, $address, $body, $unit, $pubs)->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot($unit));
    }

    #[DataProvider('readingAndPublishAddresses')]
    public function test_the_lecture_team_and_admins_pass_on_the_reading_and_publish_addresses(string $method, string $address, string $body): void
    {
        foreach ([Role::LectureTeam, Role::Admin] as $role) {
            [$unit, $pubs] = $this->drafted();
            $response = $this->asUserOnNew(User::factory()->withRoles($role)->create(), $method, $address, $body, $unit, $pubs);

            $this->assertContains($response->getStatusCode(), [200, 302], $address);
            $response->assertSessionHasNoErrors();
        }
    }

    public function test_a_non_numeric_or_unknown_unit_or_publication_answers_404(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();
        [$unit, $pubs] = $this->drafted();
        $body = ['publication_id' => $pubs[0]->id, 'direction' => 'up', 'draft_saved_at' => '1700000000', 'status' => 'draft'];

        foreach (['abc', '999999'] as $u) {
            foreach (['readings', 'readings/move', 'publish', 'offline'] as $tail) {
                $this->actingAs($user)->post('/admin/teaching/units/'.$u.'/'.$tail, $body)->assertNotFound();
            }
            $this->actingAs($user)->delete('/admin/teaching/units/'.$u.'/readings/'.$pubs[0]->id, $body)->assertNotFound();
        }
        $this->actingAs($user)->delete('/admin/teaching/units/'.$unit->id.'/readings/abc', $body)->assertNotFound();
        // An id with no publication is not a 404: a reading whose row is gone must still be removable. It just changes nothing.
        $this->actingAs($user)->delete('/admin/teaching/units/'.$unit->id.'/readings/999999', $body)
            ->assertSessionHasErrors(['readings' => 'Nothing changed: it was not in the readings.']);
    }

    public function test_the_editor_with_a_search_is_not_stored(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->assertStringContainsString('no-store', (string) $this->actingAs($user)->get('/admin/teaching/units/'.$this->unit->id.'?q=abc')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->actingAs($user)->post('/admin/teaching/units/'.$this->unit->id.'/offline')->headers->get('Cache-Control'));
    }

    public function test_the_teaching_views_never_print_unescaped(): void
    {
        $files = glob(resource_path('views/admin/teaching/*.blade.php'));
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($file), basename($file));
        }
    }
}
