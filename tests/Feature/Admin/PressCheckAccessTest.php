<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/** R6-04: who may use the five addresses of the editor's check of press headlines. */
class PressCheckAccessTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    /** @return array<string, array{string, string}> method, address ({id} the headline) */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/content/press'],
            'show' => ['post', '/admin/content/press/{id}/show'],
            'leave out' => ['post', '/admin/content/press/{id}/leave-out'],
            'take down' => ['post', '/admin/content/press/{id}/take-down'],
            'show all' => ['post', '/admin/content/press/show-page'],
        ];
    }

    private PressSource $source;

    private PressItem $waiting;

    private PressItem $shown;

    protected function setUp(): void
    {
        parent::setUp();
        $this->source = $this->makeSource();
        $this->waiting = $this->makeItem($this->source);
        $this->shown = $this->makeItem($this->source, ['status' => PressItem::SHOWN]);
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        // The headline fits the button: "take down" needs a shown one, the others a waiting one.
        $item = str_contains($address, 'take-down') ? $this->shown : $this->waiting;
        $address = str_replace('{id}', (string) $item->id, $address);
        $body = str_contains($address, 'show-page') ? ['items' => [$this->waiting->id]] : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        $folder = (string) config('ern.withdrawal_folder');

        return json_encode([PressItem::orderBy('id')->get()->toArray(), ContentLog::count(), is_dir($folder) ? scandir($folder) : null]);
    }

    #[DataProvider('addresses')]
    public function test_an_editor_and_an_admin_pass(string $method, string $address): void
    {
        $expected = $method === 'get' ? 200 : 302;

        $this->send(User::factory()->withRoles(Role::Editor)->create(), $method, $address)->assertStatus($expected)->assertSessionHasNoErrors();
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($expected)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in_and_nothing_changes(string $method, string $address): void
    {
        $before = $this->snapshot();

        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address): void
    {
        $before = $this->snapshot();

        foreach ([[], [Role::DatabaseLead], [Role::LectureTeam], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_editor_is_refused(string $method, string $address): void
    {
        $before = $this->snapshot();

        $this->send(User::factory()->unapproved()->withRoles(Role::Editor)->create(), $method, $address)->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_get_on_an_action_answers_405_and_post_on_the_list_answers_405(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        foreach (['/show', '/leave-out', '/take-down'] as $tail) {
            $this->actingAs($editor)->get('/admin/content/press/'.$this->waiting->id.$tail)->assertStatus(405);
        }
        $this->actingAs($editor)->get('/admin/content/press/show-page')->assertStatus(405);
        $this->actingAs($editor)->post('/admin/content/press')->assertStatus(405);
        $this->assertSame(PressItem::WAITING, $this->waiting->fresh()->status);
    }

    public function test_a_non_numeric_id_answers_404(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        foreach (['show', 'leave-out', 'take-down'] as $tail) {
            $this->actingAs($editor)->post('/admin/content/press/abc/'.$tail)->assertNotFound();
        }
        // Too long for a number the code takes: 404, never a server error.
        foreach (['show', 'leave-out', 'take-down'] as $tail) {
            $this->actingAs($editor)->post('/admin/content/press/99999999999999999999/'.$tail)->assertNotFound();
            $this->actingAs($editor)->get('/admin/content/press/99999999999999999999/'.$tail)->assertNotFound();
        }
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_csrf_check_stays_on(): void
    {
        // The framework skips the CSRF check while tests run, unless the environment is not "testing".
        $this->app->instance('env', 'staging');
        $editor = User::factory()->withRoles(Role::Editor)->create();

        foreach (['/'.$this->waiting->id.'/show', '/'.$this->waiting->id.'/leave-out', '/'.$this->shown->id.'/take-down', '/show-page'] as $tail) {
            $this->actingAs($editor)->post('/admin/content/press'.$tail, ['items' => [$this->waiting->id]])->assertStatus(419);
        }
        $this->assertSame(PressItem::WAITING, $this->waiting->fresh()->status);
        $this->assertSame(PressItem::SHOWN, $this->shown->fresh()->status);
        $this->assertSame(0, ContentLog::count());

        $this->actingAs($editor)->withSession(['_token' => 'token'])->post('/admin/content/press/'.$this->waiting->id.'/show', ['_token' => 'token'])
            ->assertRedirect(route('admin.content.press.index'));
        $this->assertSame(PressItem::SHOWN, $this->waiting->fresh()->status);
    }
}
