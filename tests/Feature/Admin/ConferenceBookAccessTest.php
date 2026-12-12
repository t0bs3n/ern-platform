<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesBooks;
use Tests\TestCase;

/** R4-19: who may use the three addresses of the Book of Abstracts in the Conference tab. */
class ConferenceBookAccessTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
        $this->makeBook($this->conference);
    }

    protected function tearDown(): void
    {
        $this->deleteBookTemps();
        parent::tearDown();
    }

    /** @return array<string, array{string, string, int}> */
    public static function addresses(): array
    {
        return [
            'page' => ['get', '/admin/conference/ernc27/book', 200],
            'save' => ['post', '/admin/conference/ernc27/book', 302],
            'remove' => ['delete', '/admin/conference/ernc27/book', 302],
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $body = $method === 'post' ? ['pages' => 99] : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([Conference::orderBy('id')->get()->toArray(), ContentLog::count(), Storage::disk('local')->allFiles()]);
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
    public function test_an_unknown_conference_answers_404(string $method, string $address, int $status = 0): void
    {
        $this->send(User::factory()->withRoles(Role::ConferenceTeam)->create(), $method, str_replace('ernc27', 'ernc00', $address))->assertNotFound();
    }
}
