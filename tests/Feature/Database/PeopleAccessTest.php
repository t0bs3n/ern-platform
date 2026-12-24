<?php

namespace Tests\Feature\Database;

use App\Atlas\Objection;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-13: who may open the people of the Database tab. Each address is checked on its own. */
class PeopleAccessTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = [Role::Member, Role::Editor, Role::Reviewer, Role::LectureTeam, Role::ConferenceTeam, Role::FinalEditor];

    private Researcher $person;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->person = Researcher::factory()->withWorks(4)->create(['name' => 'Alex Accessperson', 'family_name' => 'Accessperson']);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'list' => ['get', ''], 'person' => ['get', '/{id}'], 'confirmation' => ['get', '/{id}/objection'], 'take out' => ['post', '/{id}/objection'],
            'show' => ['post', '/{id}/show'], 'separate' => ['post', '/{id}/separate'], 'delete page' => ['get', '/{id}/delete'], 'delete' => ['delete', '/{id}'],
        ];
    }

    private function send(string $method, string $path, ?User $user = null): TestResponse
    {
        if ($user) {
            $this->actingAs($user);
        }
        $url = '/admin/database/people'.str_replace('{id}', (string) $this->person->id, $path);

        return $method === 'get' ? $this->get($url) : $this->{$method}($url, ['seen' => PeopleDesk::stamp($this->person->fresh())]);
    }

    private function assertNothingChanged(): void
    {
        $this->assertSame(Researcher::SHOWN, $this->person->fresh()?->state);
        $this->assertSame(4, $this->person->publications()->count());
        $this->assertDatabaseCount('database_log', 0);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $path): void
    {
        $this->send($method, $path)->assertRedirect(route('login'));
        $this->assertNothingChanged();
    }

    #[DataProvider('addresses')]
    public function test_every_other_role_and_an_unapproved_lead_are_refused(string $method, string $path): void
    {
        foreach (self::REFUSED as $role) {
            $this->send($method, $path, User::factory()->withRoles($role)->create())->assertForbidden();
        }
        $this->send($method, $path, User::factory()->withRoles(Role::DatabaseLead)->create(['approved_at' => null]))->assertForbidden();
        $this->assertNothingChanged();
    }

    public function test_the_database_lead_and_an_admin_open_the_pages(): void
    {
        foreach ([Role::DatabaseLead, Role::Admin] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->send('get', '?list=all', $user)->assertOk()->assertSee('Alex Accessperson');
            $this->send('get', '/{id}', $user)->assertOk()->assertSee('Alex Accessperson');
            $this->send('get', '/{id}/objection', $user)->assertOk()->assertSee('Take out for good');
        }
        $this->get('/admin/database/people/999999')->assertNotFound();
        $this->assertNothingChanged();
    }

    public function test_the_lead_cannot_delete_a_row_and_never_sees_the_password_page(): void
    {
        Objection::store($this->person);
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->send('get', '/{id}', $lead)->assertOk()->assertDontSee('Delete this row');
        $this->send('get', '/{id}/delete', $lead)->assertForbidden();
        $this->send('delete', '/{id}', $lead)->assertForbidden();
        $this->assertNotNull($this->person->fresh());
    }

    public function test_an_admin_deletes_only_after_the_password(): void
    {
        Objection::store($this->person);
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->send('get', '/{id}', $admin)->assertOk()->assertSee('Delete this row');
        $this->send('get', '/{id}/delete', $admin)->assertRedirect(route('password.confirm'));
        $this->send('delete', '/{id}', $admin)->assertRedirect(route('password.confirm'));
        $this->assertNotNull($this->person->fresh());

        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->send('get', '/{id}/delete', $admin)->assertOk()->assertSee('This row is the only thing that keeps them out.')->assertSee('If an older backup is put back, the row comes back too, still taken out');
        $this->delete('/admin/database/people/'.$this->person->id)->assertRedirect('/admin/database/people/'.$this->person->id)->assertSessionHas('status', PeopleDesk::OLD_PAGE);
        $this->assertNotNull($this->person->fresh());
        $this->send('delete', '/{id}', $admin)->assertRedirect(route('admin.database.people'))->assertSessionHas('status', 'The row is deleted.');
        $this->assertNull($this->person->fresh());
        $this->assertDatabaseHas('database_log', ['action' => 'person_deleted', 'actor_id' => $admin->id, 'detail' => 'person '.$this->person->id]);
    }

    public function test_the_row_of_somebody_who_did_not_object_cannot_be_deleted(): void
    {
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->send('get', '/{id}/delete', $admin)->assertNotFound();
        $this->send('delete', '/{id}', $admin)->assertNotFound();
        $this->assertNothingChanged();
    }
}
