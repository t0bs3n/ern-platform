<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\User;
use App\Support\DatabaseClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-60: the line "Database clock" on the System page. */
class SystemDatabaseClockTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'The database clock is not set to UTC, so times can be stored wrongly.';

    public function test_an_admin_sees_that_the_clock_is_right(): void
    {
        // The real connection, on every database the tests run on.
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')->assertOk()
            ->assertSeeInOrder(['Database clock', 'UTC. This is right.'])->assertDontSee(self::WARNING);
    }

    /** @return array<string, array{string, string}> */
    public static function wrongClocks(): array
    {
        return [
            'winter' => ['2026-12-21 21:29:24', 'Not UTC: 1 hour ahead. This is wrong.'],
            'summer' => ['2026-12-21 22:29:24', 'Not UTC: 2 hours ahead. This is wrong.'],
            'behind, half an hour' => ['2026-12-21 16:59:24', 'Not UTC: 3.5 hours behind. This is wrong.'],
        ];
    }

    #[DataProvider('wrongClocks')]
    public function test_an_admin_sees_a_wrong_clock(string $here, string $text): void
    {
        $this->app->instance(DatabaseClock::class, new DatabaseClock([$here, '2026-12-21 20:29:24']));

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')->assertOk()->assertSee($text)->assertSee(self::WARNING);
    }

    public function test_a_member_and_another_role_are_refused_and_a_guest_goes_to_sign_in(): void
    {
        $this->get('/admin/system')->assertRedirect('/members/sign-in');
        $this->actingAs(User::factory()->create())->get('/admin/system')->assertForbidden();
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->get('/admin/system')->assertForbidden();
    }
}
