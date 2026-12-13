<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesProgram;
use Tests\TestCase;

/** R4-12: who may use the nine new address forms of the program editor (talks, items, publish, offline). */
class ConferenceProgramSlotAccessTest extends TestCase
{
    use MakesProgram;
    use RefreshDatabase;

    private Conference $conference;

    private Conference $other;

    private ConferenceSession $session;

    private ConferenceRoom $room;

    private ConferenceSlot $slot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27', 'timezone' => 'America/New_York']);
        $this->other = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'timezone' => 'America/New_York']);
        $this->session = $this->makeSession($this->conference);
        $this->room = $this->makeRoom($this->conference, 'Access Room');
        $this->slot = $this->makeSlot($this->session, $this->room, null, '2027-11-09 14:10:00', '2027-11-09 14:30:00', 'Access Item');
    }

    /** @return array<string, array{string, string, int}> method, address ({s} session, {t} slot), status for an allowed person */
    public static function addresses(): array
    {
        return [
            'talks page' => ['get', '/admin/conference/ernc27/program/sessions/{s}/talks', 200],
            'search' => ['get', '/admin/conference/ernc27/program/sessions/{s}/talks?q=abc', 200],
            'add a talk' => ['post', '/admin/conference/ernc27/program/sessions/{s}/talks', 302],
            'add an item' => ['post', '/admin/conference/ernc27/program/sessions/{s}/items', 302],
            'edit page' => ['get', '/admin/conference/ernc27/program/sessions/{s}/talks/{t}', 200],
            'save' => ['put', '/admin/conference/ernc27/program/sessions/{s}/talks/{t}', 302],
            'remove' => ['delete', '/admin/conference/ernc27/program/sessions/{s}/talks/{t}', 302],
            'publish' => ['post', '/admin/conference/ernc27/program/publish', 302],
            'offline' => ['post', '/admin/conference/ernc27/program/offline', 302],
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $slot = ConferenceSlot::query()->where('conference_session_id', $this->session->id)->first() ?? $this->makeSlot($this->session, $this->room, null, '2027-11-09 14:10:00', '2027-11-09 14:30:00', 'Access Item');
        $address = str_replace(['{s}', '{t}'], [(string) $this->session->id, (string) $slot->id], $address);
        $body = [];
        if (in_array($method, ['post', 'put'], true)) {
            // A fresh abstract each time, so that every allowed person can place one.
            $abstract = ConferenceAbstract::factory()->published()->create(['conference_id' => $this->conference->id]);
            $body = ['abstract_id' => $abstract->id, 'title' => 'Changed', 'room_id' => $this->room->id, 'starts' => '13:00', 'ends' => '13:30'];
        }
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([
            ConferenceSlot::orderBy('id')->get()->toArray(), ContentLog::count(),
            Conference::orderBy('id')->pluck('program_published_at')->all(),
        ]);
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
        $before = $this->snapshot();
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_conference_team_member_is_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->send(User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(), $method, $address)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_session_or_slot_of_another_conference_or_session_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $foreignSession = $this->makeSession($this->other);
        $foreignRoom = $this->makeRoom($this->other, 'Foreign Room');
        $foreignSlot = $this->makeSlot($foreignSession, $foreignRoom, null, '2027-11-09 14:10:00', '2027-11-09 14:30:00', 'Foreign');
        $sibling = $this->makeSession($this->conference, 'Sibling', '2027-11-09 20:00:00', '2027-11-09 21:00:00');
        $siblingSlot = $this->makeSlot($sibling, $this->room, null, '2027-11-09 20:10:00', '2027-11-09 20:30:00', 'Sibling item');
        $before = $this->snapshot();
        $base = '/admin/conference/ernc27/program/sessions';
        $body = ['title' => 'X', 'room_id' => $this->room->id, 'starts' => '14:00', 'ends' => '14:30'];

        // A session of another conference.
        $this->actingAs($team)->get("$base/{$foreignSession->id}/talks")->assertNotFound();
        $this->actingAs($team)->post("$base/{$foreignSession->id}/talks", $body)->assertNotFound();
        $this->actingAs($team)->post("$base/{$foreignSession->id}/items", $body)->assertNotFound();
        $this->actingAs($team)->get("$base/{$foreignSession->id}/talks/{$foreignSlot->id}")->assertNotFound();
        $this->actingAs($team)->put("$base/{$foreignSession->id}/talks/{$foreignSlot->id}", $body)->assertNotFound();
        $this->actingAs($team)->delete("$base/{$foreignSession->id}/talks/{$foreignSlot->id}")->assertNotFound();
        // A slot of another conference inside a session of this one, and a slot of a sibling session.
        foreach ([$foreignSlot, $siblingSlot] as $slot) {
            $this->actingAs($team)->get("$base/{$this->session->id}/talks/{$slot->id}")->assertNotFound();
            $this->actingAs($team)->put("$base/{$this->session->id}/talks/{$slot->id}", $body)->assertNotFound();
            $this->actingAs($team)->delete("$base/{$this->session->id}/talks/{$slot->id}")->assertNotFound();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_unknown_conference_or_a_non_numeric_id_answers_404(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $base = '/admin/conference/ernc27/program/sessions';
        $this->actingAs($team)->get('/admin/conference/nope/program/sessions/1/talks')->assertNotFound();
        $this->actingAs($team)->post('/admin/conference/nope/program/publish')->assertNotFound();
        $this->actingAs($team)->post('/admin/conference/nope/program/offline')->assertNotFound();
        $this->actingAs($team)->get("$base/abc/talks")->assertNotFound();
        $this->actingAs($team)->get("$base/999999/talks")->assertNotFound();
        $this->actingAs($team)->get("$base/{$this->session->id}/talks/abc")->assertNotFound();
        $this->actingAs($team)->get("$base/{$this->session->id}/talks/999999")->assertNotFound();
        $this->actingAs($team)->delete("$base/{$this->session->id}/talks/999999")->assertNotFound();
    }
}
