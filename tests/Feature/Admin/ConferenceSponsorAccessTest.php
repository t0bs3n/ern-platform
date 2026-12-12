<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceSponsor;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesSponsors;
use Tests\TestCase;

/** R4-18: who may use the eight sponsor addresses of the Conference tab. */
class ConferenceSponsorAccessTest extends TestCase
{
    use MakesSponsors;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
        $this->makeSponsor($this->conference, ['name' => 'Access Sponsor (example)'], withFile: true);
    }

    /** @return array<string, array{string, string, int}> method, address ({id} the sponsor), status for the team and an admin */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/conference/ernc27/sponsors', 200],
            'new' => ['get', '/admin/conference/ernc27/sponsors/new', 200],
            'add' => ['post', '/admin/conference/ernc27/sponsors', 302],
            'edit' => ['get', '/admin/conference/ernc27/sponsors/{id}', 200],
            'save' => ['put', '/admin/conference/ernc27/sponsors/{id}', 302],
            'remove the logo' => ['delete', '/admin/conference/ernc27/sponsors/{id}/logo', 302],
            'confirm' => ['get', '/admin/conference/ernc27/sponsors/{id}/delete', 200],
            'remove' => ['delete', '/admin/conference/ernc27/sponsors/{id}', 302],
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $sponsor = ConferenceSponsor::query()->first() ?? $this->makeSponsor($this->conference, ['name' => 'Access Sponsor (example)'], withFile: true);
        $address = str_replace('{id}', (string) $sponsor->id, $address);
        $body = in_array($method, ['post', 'put'], true) ? ['name' => 'Changed (example)', 'level' => 'main'] : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([ConferenceSponsor::orderBy('id')->get()->toArray(), ContentLog::count(), Storage::disk('local')->allFiles()]);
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
}
