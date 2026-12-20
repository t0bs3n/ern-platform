<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\PressSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesPressSources;
use Tests\TestCase;

/** R6-02: who may use the nine press source addresses of the Content tab. */
class PressSourceAccessTest extends TestCase
{
    use MakesPressSources;
    use RefreshDatabase;

    /** @return array<string, array{string, string, int}> method, address ({id} the source), status for an editor and an admin */
    public static function addresses(): array
    {
        return [
            'content tab' => ['get', '/admin/content', 200],
            'list' => ['get', '/admin/content/press/sources', 200],
            'new' => ['get', '/admin/content/press/sources/new', 200],
            'add' => ['post', '/admin/content/press/sources', 302],
            'edit' => ['get', '/admin/content/press/sources/{id}', 200],
            'save' => ['put', '/admin/content/press/sources/{id}', 302],
            'pause' => ['post', '/admin/content/press/sources/{id}/pause', 302],
            'resume' => ['post', '/admin/content/press/sources/{id}/resume', 302],
            'confirm' => ['get', '/admin/content/press/sources/{id}/delete', 200],
            'remove' => ['delete', '/admin/content/press/sources/{id}', 302],
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $source = PressSource::query()->first() ?? $this->makeSource(['name' => 'Access Source (example)']);
        $address = str_replace('{id}', (string) $source->id, $address);
        $slug = strtolower(Str::random(8));
        $body = in_array($method, ['post', 'put'], true)
            ? ['name' => 'Changed (example)', 'feed_url' => 'https://changed-'.$slug.'.example.org/feed', 'site_url' => 'https://changed-'.$slug.'.example.org'] : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([PressSource::orderBy('id')->get()->toArray(), ContentLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_an_editor_and_an_admin_pass(string $method, string $address, int $status): void
    {
        $this->send(User::factory()->withRoles(Role::Editor)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $this->makeSource();
        $before = $this->snapshot();

        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $this->makeSource();
        $before = $this->snapshot();

        foreach ([[], [Role::DatabaseLead], [Role::LectureTeam], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_editor_is_refused(string $method, string $address, int $status = 0): void
    {
        $this->makeSource();
        $before = $this->snapshot();

        $this->send(User::factory()->unapproved()->withRoles(Role::Editor)->create(), $method, $address)->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_unknown_source_answers_404(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        foreach ([['get', ''], ['put', ''], ['post', '/pause'], ['post', '/resume'], ['get', '/delete'], ['delete', '']] as [$method, $tail]) {
            $this->actingAs($editor)->{$method}('/admin/content/press/sources/999999'.$tail)->assertNotFound();
        }
        $this->actingAs($editor)->get('/admin/content/press/sources/abc')->assertNotFound();
        // A number too long for an integer column: 404 as well (R6-04 check).
        foreach ([['get', ''], ['put', ''], ['post', '/pause'], ['post', '/resume'], ['get', '/delete'], ['delete', ''], ['post', '/fetch']] as [$method, $tail]) {
            $this->actingAs($editor)->{$method}('/admin/content/press/sources/99999999999999999999'.$tail)->assertNotFound();
        }
    }
}
