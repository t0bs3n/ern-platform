<?php

namespace Tests\Feature\Database;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-17: who may open and press in the queue. Five addresses, each checked on its own. */
class QueueAccessTest extends TestCase
{
    use RefreshDatabase;

    private PublicationCandidate $candidate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->candidate = PublicationCandidate::factory()->create(['title' => 'Access test article (example)']);
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'queue' => ['get', '/admin/database/queue'],
            'check' => ['get', '/admin/database/queue/{id}'],
            'publish' => ['post', '/admin/database/queue/{id}/publish'],
            'reject' => ['post', '/admin/database/queue/{id}/reject'],
            'undo' => ['post', '/admin/database/queue/{id}/undo'],
        ];
    }

    /** @return array<string, array{Role}> */
    public static function refusedRoles(): array
    {
        return [
            'member' => [Role::Member], 'editor' => [Role::Editor], 'reviewer' => [Role::Reviewer],
            'lecture team' => [Role::LectureTeam], 'conference team' => [Role::ConferenceTeam], 'final editor' => [Role::FinalEditor],
        ];
    }

    private function send(User $user, string $method, string $url): TestResponse
    {
        return $this->actingAs($user)->{$method}(str_replace('{id}', (string) $this->candidate->id, $url), $method === 'post' ? ['topic' => 'mental-health'] : []);
    }

    #[DataProvider('addresses')]
    public function test_database_lead_is_allowed(string $method, string $url): void
    {
        $this->assertAllowed($this->send(User::factory()->withRoles(Role::DatabaseLead)->create(), $method, $url), $url);
    }

    #[DataProvider('addresses')]
    public function test_admin_is_allowed(string $method, string $url): void
    {
        $this->assertAllowed($this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $url), $url);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $url): void
    {
        $this->{$method}(str_replace('{id}', (string) $this->candidate->id, $url), $method === 'post' ? ['topic' => 'mental-health'] : [])
            ->assertRedirect(route('login'));
        $this->assertNothingChanged();
    }

    #[DataProvider('addresses')]
    public function test_the_other_roles_are_refused_with_403(string $method, string $url): void
    {
        foreach (self::refusedRoles() as [$role]) {
            $this->send(User::factory()->withRoles($role)->create(), $method, $url)->assertForbidden();
        }
        $this->assertNothingChanged();
    }

    public function test_a_lead_who_is_not_approved_is_refused(): void
    {
        $user = User::factory()->withRoles(Role::DatabaseLead)->create(['approved_at' => null]);
        $this->send($user, 'get', '/admin/database/queue')->assertForbidden();
        $this->send($user, 'post', '/admin/database/queue/{id}/publish')->assertForbidden();
        $this->assertNothingChanged();
    }

    public function test_get_on_a_press_address_is_not_allowed(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        foreach (['publish', 'reject', 'undo'] as $action) {
            $this->actingAs($lead)->get('/admin/database/queue/'.$this->candidate->id.'/'.$action)->assertStatus(405);
        }
        $this->assertNothingChanged();
    }

    /** A GET opens the page; a POST goes back to the queue and does what its name says. */
    private function assertAllowed(TestResponse $response, string $url): void
    {
        if (str_ends_with($url, '/publish') || str_ends_with($url, '/reject') || str_ends_with($url, '/undo')) {
            $response->assertRedirect('/admin/database/queue');
            $fresh = $this->candidate->fresh();
            if (str_ends_with($url, '/publish')) {
                $this->assertSame(PublicationCandidate::PUBLISHED, $fresh->status);
                $this->assertSame(1, Publication::count());
                $response->assertSessionHas('status', 'Published in the database.');
            } elseif (str_ends_with($url, '/reject')) {
                $this->assertSame(PublicationCandidate::REJECTED, $fresh->status);
                $this->assertSame(0, Publication::count());
            } else {
                $this->assertSame(PublicationCandidate::NEW, $fresh->status);
                $response->assertSessionHas('status', 'Nothing changed: this article waits for a check.');
            }

            return;
        }
        $response->assertOk();
    }

    private function assertNothingChanged(): void
    {
        $this->assertSame(PublicationCandidate::NEW, $this->candidate->fresh()->status);
        $this->assertSame(0, Publication::count());
        $this->assertDatabaseCount('database_log', 0);
    }
}
