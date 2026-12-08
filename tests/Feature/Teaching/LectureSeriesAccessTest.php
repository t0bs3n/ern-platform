<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-11: access to every address of the autumn program in the Teaching tab. */
class LectureSeriesAccessTest extends TestCase
{
    use RefreshDatabase;

    private LectureSeries $draft;

    private LectureSeries $published;

    private SeriesLecture $lecture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->draft = LectureSeries::factory()->create(['year' => 2030]);
        $this->published = LectureSeries::factory()->published()->create(['year' => 2031]);
        $this->lecture = SeriesLecture::factory()->create(['lecture_series_id' => $this->draft->id, 'number' => 1]);
        SeriesLecture::factory()->create(['lecture_series_id' => $this->published->id, 'number' => 1, 'starts_at' => '2031-09-10 14:00:00']);
    }

    /** @return array<string, array{string, string, int}> method, address ({s} draft series, {p} published series, {l} lecture), status of an allowed role */
    public static function addresses(): array
    {
        return [
            'program' => ['get', '/admin/teaching/program', 200],
            'program of a year' => ['get', '/admin/teaching/program?year=2030', 200],
            'new series' => ['post', '/admin/teaching/program', 302],
            'save the series' => ['put', '/admin/teaching/program/series/{s}', 302],
            'publish the series' => ['post', '/admin/teaching/program/series/{s}/publish', 302],
            'back to draft' => ['post', '/admin/teaching/program/series/{p}/draft', 302],
            'add a lecture' => ['post', '/admin/teaching/program/series/{s}/lectures', 302],
            'edit a lecture' => ['get', '/admin/teaching/program/lectures/{l}', 200],
            'save a lecture' => ['put', '/admin/teaching/program/lectures/{l}', 302],
            'remove a lecture' => ['delete', '/admin/teaching/program/lectures/{l}', 302],
        ];
    }

    /** @return array<string, mixed> */
    private function body(string $method, string $address): array
    {
        if (str_ends_with($address, '/lectures')) {
            return ['number' => '2', 'date' => '2030-09-25', 'time' => '16:00', 'minutes' => '45', 'topic' => 'An invented topic'];
        }
        if (str_contains($address, '/lectures/') && $method === 'put') {
            return ['number' => '1', 'date' => '2030-09-11', 'time' => '16:00', 'minutes' => '45', 'topic' => 'A changed invented topic'];
        }
        if ($address === '/admin/teaching/program' && $method === 'post') {
            return ['year' => '2040', 'schedule_note' => 'Invented note', 'timezone' => 'Europe/Oslo'];
        }
        if ($method === 'put') {
            return ['schedule_note' => 'A changed invented note'];
        }

        return [];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace(['{s}', '{p}', '{l}'], [(string) $this->draft->id, (string) $this->published->id, (string) $this->lecture->id], $address);
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $this->body($method, $address));
    }

    private function snapshot(): string
    {
        return json_encode([LectureSeries::orderBy('id')->get()->toArray(), SeriesLecture::orderBy('id')->get()->toArray(), TeachingLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_members_editors_database_leads_and_reviewers_are_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_conference_team_and_final_editor_are_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([Role::ConferenceTeam, Role::FinalEditor] as $role) {
            $this->asUser(User::factory()->withRoles($role)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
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

    public function test_a_non_numeric_or_unknown_id_answers_404(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();
        $before = $this->snapshot();

        foreach (['abc', '999999'] as $id) {
            $this->actingAs($user)->put('/admin/teaching/program/series/'.$id, ['schedule_note' => 'x'])->assertNotFound();
            $this->actingAs($user)->post('/admin/teaching/program/series/'.$id.'/publish')->assertNotFound();
            $this->actingAs($user)->post('/admin/teaching/program/series/'.$id.'/draft')->assertNotFound();
            $this->actingAs($user)->post('/admin/teaching/program/series/'.$id.'/lectures', [])->assertNotFound();
            $this->actingAs($user)->get('/admin/teaching/program/lectures/'.$id)->assertNotFound();
            $this->actingAs($user)->put('/admin/teaching/program/lectures/'.$id, [])->assertNotFound();
            $this->actingAs($user)->delete('/admin/teaching/program/lectures/'.$id)->assertNotFound();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_the_pages_are_not_stored(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        foreach (['/admin/teaching/program', '/admin/teaching/program/lectures/'.$this->lecture->id] as $address) {
            $this->assertStringContainsString('no-store', (string) $this->actingAs($user)->get($address)->headers->get('Cache-Control'), $address);
        }
    }

    public function test_the_nav_shows_autumn_program_before_the_library(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::LectureTeam)->create())->get('/admin/teaching/library')
            ->assertSeeInOrder(['Autumn program', 'Teaching library'])
            ->assertSee('href="'.url('/admin/teaching/program').'"', false);
    }
}
