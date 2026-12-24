<?php

namespace Tests\Feature\Database;

use App\Database\ReviewList;
use App\Enums\Role;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-12: who may open the review list and decide. Each address is checked on its own. */
class ReviewAccessTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSED = [Role::Member, Role::Editor, Role::Reviewer, Role::LectureTeam, Role::ConferenceTeam, Role::FinalEditor];

    private Publication $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->work = Publication::factory()->literature()->unclear()->create(['title' => 'Access test work (example)']);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/database/review'],
            'decide' => ['post', '/admin/database/review/{id}'],
            'undo' => ['post', '/admin/database/review/{id}/undo'],
        ];
    }

    private function send(string $method, string $url, ?User $user = null): TestResponse
    {
        if ($user) {
            $this->actingAs($user);
        }

        return $this->{$method}(str_replace('{id}', (string) $this->work->id, $url), $method === 'post'
            ? ['decision' => 'out', 'seen' => ReviewList::stamp($this->work->fresh())] : []);
    }

    private function assertNothingChanged(): void
    {
        $this->assertSame([Publication::UNCLEAR, Publication::HIDDEN], [$this->work->fresh()->review, $this->work->fresh()->status]);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_the_database_lead_and_an_admin_are_allowed(): void
    {
        foreach ([Role::DatabaseLead, Role::Admin] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->travel(1)->minutes();
            $this->send('get', '/admin/database/review', $user)->assertOk()->assertSee('Access test work (example)');
            $this->send('post', '/admin/database/review/{id}', $user)->assertRedirect()->assertSessionHas('status', 'Does not belong. The work is hidden.');
            $this->send('post', '/admin/database/review/{id}/undo', $user)->assertRedirect()->assertSessionHas('status', 'Undone. The work is as it was before.');
        }
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $url): void
    {
        $this->send($method, $url)->assertRedirect(route('login'));
        $this->assertNothingChanged();
    }

    #[DataProvider('addresses')]
    public function test_the_other_roles_and_an_unapproved_lead_are_refused_with_403(string $method, string $url): void
    {
        foreach (self::REFUSED as $role) {
            $this->send($method, $url, User::factory()->withRoles($role)->create())->assertForbidden();
        }
        $this->send($method, $url, User::factory()->withRoles(Role::DatabaseLead)->create(['approved_at' => null]))->assertForbidden();
        $this->assertNothingChanged();
    }

    public function test_unknown_works_and_get_on_a_press_address(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
        $this->post('/admin/database/review/999999', ['decision' => 'out'])->assertNotFound();
        $this->post('/admin/database/review/999999/undo')->assertNotFound();
        $this->get('/admin/database/review/'.$this->work->id)->assertStatus(405);
        $this->get('/admin/database/review/'.$this->work->id.'/undo')->assertStatus(405);
        $this->assertNothingChanged();
    }

    public function test_posts_need_the_csrf_token(): void
    {
        // The test run switches the check off; switch it back on for these requests.
        $this->app->instance('env', 'staging');
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create());
        foreach (['', '/undo'] as $end) {
            $this->post('/admin/database/review/'.$this->work->id.$end, ['decision' => 'out', 'seen' => ReviewList::stamp($this->work)])->assertStatus(419);
        }
        $this->assertNothingChanged();
    }

    public function test_only_the_database_team_can_save_and_accept_in_the_editor(): void
    {
        $form = ['do' => 'belongs', 'seen_review' => ReviewList::stamp($this->work->fresh()), 'type' => 'article', 'title' => 'Changed', 'authors' => 'Example, A.',
            'year' => 2024, 'venue' => 'Invented Journal (example)', 'language' => 'en'];
        $url = '/admin/database/entries/'.$this->work->id;
        $this->put($url, $form)->assertRedirect(route('login'));
        foreach (self::REFUSED as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->put($url, $form)->assertForbidden();
        }
        $this->assertNothingChanged();
    }
}
