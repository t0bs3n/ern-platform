<?php

namespace Tests\Feature\Database;

use App\Database\ClassifierStatus;
use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-18: the "Article check" lines on the queue page. */
class ClassifierStatusAdminTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-key-not-real-7f3a';

    public function test_lead_and_admin_see_off_without_a_key(): void
    {
        config(['services.anthropic.key' => null]);
        foreach ([Role::DatabaseLead, Role::Admin] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin/database/queue')->assertOk()
                ->assertSee('Article check')
                ->assertSee('Article check: off (no key configured)')
                ->assertDontSee('Checks today')
                ->assertDontSee('Last problem');
        }
    }

    public function test_lead_sees_on_and_the_checks_today(): void
    {
        config(['services.anthropic.key' => self::KEY, 'services.anthropic.daily_limit' => 200]);
        ClassifierStatus::countCall();
        ClassifierStatus::countCall();

        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create())->get('/admin/database/queue')->assertOk()
            ->assertSee('Article check: on')
            ->assertSee('Checks today: 2 of 200')
            ->assertDontSee('Last problem')
            ->assertDontSee(self::KEY);
    }

    public function test_the_last_problem_is_shown_and_escaped(): void
    {
        config(['services.anthropic.key' => self::KEY]);
        ClassifierStatus::setError('<script>alert(1)</script>');

        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create())->get('/admin/database/queue')->assertOk()
            ->assertSee('Last problem: &lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_other_roles_are_refused_and_a_guest_is_sent_to_sign_in(): void
    {
        foreach ([[], [Role::Editor]] as $roles) {
            $user = $roles === [] ? User::factory()->create() : User::factory()->withRoles(...$roles)->create();
            $this->actingAs($user)->get('/admin/database/queue')->assertForbidden();
        }
        auth()->logout();
        $this->get('/admin/database/queue')->assertRedirect('/members/sign-in');
    }
}
