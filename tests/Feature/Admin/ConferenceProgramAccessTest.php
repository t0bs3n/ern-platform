<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesProgram;
use Tests\TestCase;

/** R4-11: who may use the ten program addresses of the Conference tab. */
class ConferenceProgramAccessTest extends TestCase
{
    use MakesProgram;
    use RefreshDatabase;

    private Conference $conference;

    private Conference $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27', 'timezone' => 'America/New_York']);
        $this->other = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);
    }

    /** @return array<string, array{string, string, int}> method, address ({r} a room, {s} a session), status for an allowed person */
    public static function addresses(): array
    {
        return [
            'program' => ['get', '/admin/conference/ernc27/program', 200],
            'add a room' => ['post', '/admin/conference/ernc27/program/rooms', 302],
            'rename a room' => ['put', '/admin/conference/ernc27/program/rooms/{r}', 302],
            'remove a room' => ['delete', '/admin/conference/ernc27/program/rooms/{r}', 302],
            'new session' => ['get', '/admin/conference/ernc27/program/sessions/new', 200],
            'add a session' => ['post', '/admin/conference/ernc27/program/sessions', 302],
            'edit a session' => ['get', '/admin/conference/ernc27/program/sessions/{s}', 200],
            'save a session' => ['put', '/admin/conference/ernc27/program/sessions/{s}', 302],
            'confirm' => ['get', '/admin/conference/ernc27/program/sessions/{s}/delete', 200],
            'remove a session' => ['delete', '/admin/conference/ernc27/program/sessions/{s}', 302],
        ];
    }

    private function fixtures(): array
    {
        $room = ConferenceRoom::query()->where('conference_id', $this->conference->id)->first()
            ?? $this->makeRoom($this->conference, 'Access Room');
        $session = ConferenceSession::query()->where('conference_id', $this->conference->id)->first()
            ?? $this->makeSession($this->conference);

        return [$room, $session];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        [$room, $session] = $this->fixtures();
        $address = str_replace(['{r}', '{s}'], [(string) $room->id, (string) $session->id], $address);
        $body = in_array($method, ['post', 'put'], true)
            ? ['name' => 'Room '.uniqid(), 'title' => 'Changed Session', 'kind' => 'plenary', 'day' => '2027-11-09', 'starts' => '09:00', 'ends' => '10:00']
            : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([ConferenceRoom::orderBy('id')->get()->toArray(), ConferenceSession::orderBy('id')->get()->toArray(), ContentLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_the_conference_team_and_an_admin_pass(string $method, string $address, int $status): void
    {
        $this->send(User::factory()->withRoles(Role::ConferenceTeam)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $this->fixtures();
        $before = $this->snapshot();
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $this->fixtures();
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_conference_team_member_is_refused(string $method, string $address, int $status = 0): void
    {
        $this->fixtures();
        $before = $this->snapshot();
        $this->send(User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(), $method, $address)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_room_or_session_of_another_conference_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $room = $this->makeRoom($this->other, 'Other Room');
        $session = $this->makeSession($this->other);
        $before = $this->snapshot();
        $base = '/admin/conference/ernc27/program';

        $this->actingAs($team)->put("$base/rooms/{$room->id}", ['name' => 'X'])->assertNotFound();
        $this->actingAs($team)->delete("$base/rooms/{$room->id}")->assertNotFound();
        $this->actingAs($team)->get("$base/sessions/{$session->id}")->assertNotFound();
        $this->actingAs($team)->put("$base/sessions/{$session->id}", ['title' => 'X'])->assertNotFound();
        $this->actingAs($team)->get("$base/sessions/{$session->id}/delete")->assertNotFound();
        $this->actingAs($team)->delete("$base/sessions/{$session->id}")->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_unknown_conference_or_a_non_numeric_id_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($team)->get('/admin/conference/nope/program')->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/ernc27/program/sessions/abc')->assertNotFound();
        $this->actingAs($team)->get('/admin/conference/ernc27/program/sessions/999999')->assertNotFound();
    }
}
