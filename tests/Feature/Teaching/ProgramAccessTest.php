<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-21: access to the date, to "Publish the program" and to the preview. */
class ProgramAccessTest extends TestCase
{
    use MakesProgram;
    use RefreshDatabase;

    private LectureSeries $series;

    private LectureProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->series = $this->seriesWithLectures(2031, 3);
        $this->proposal = $this->scheduled($this->series, 1, ['email' => 'speaker@example.test']);
        $this->scheduled($this->series, 2);
    }

    /** @return array<string, array{string, string, int}> */
    public static function addresses(): array
    {
        return [
            'save the date' => ['put', '/admin/teaching/proposals/{p}/date', 302],
            'publish the program' => ['post', '/admin/teaching/program/series/{s}/publish-program', 302],
            'preview the public list' => ['get', '/admin/teaching/program?year=2031&preview=1', 200],
        ];
    }

    /** @return array<string, mixed> */
    private function body(string $address): array
    {
        if (str_contains($address, '/date')) {
            return ['lecture_id' => (string) $this->lectureOf($this->series, 3)->id, 'at_lecture' => (string) $this->lectureOf($this->series, 1)->id, 'at_step' => '3', 'at_outcome' => ''];
        }
        if (str_contains($address, 'publish-program')) {
            return ['plan' => $this->fingerprint($this->series)];
        }

        return [];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $body = $this->body($address);
        $address = str_replace(['{p}', '{s}'], [(string) $this->proposal->id, (string) $this->series->id], $address);
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $method === 'get' ? [] : $body);
    }

    private function snapshot(): string
    {
        return json_encode([SeriesLecture::orderBy('id')->get()->toArray(), LectureProposal::orderBy('id')->get()->toArray(), TeachingLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();

        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();

        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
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
            $this->actingAs($user)->put('/admin/teaching/proposals/'.$id.'/date', ['lecture_id' => ''])->assertNotFound();
            $this->actingAs($user)->post('/admin/teaching/program/series/'.$id.'/publish-program', ['plan' => str_repeat('a', 64)])->assertNotFound();
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_get_on_the_two_actions_is_not_allowed(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->actingAs($user)->get('/admin/teaching/proposals/'.$this->proposal->id.'/date')->assertStatus(405);
        $this->actingAs($user)->get('/admin/teaching/program/series/'.$this->series->id.'/publish-program')->assertStatus(405);
    }
}
