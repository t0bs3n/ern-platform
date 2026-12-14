<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R5-09 (decided by Tobi, 13 December 2026): the link "My reviews" on the Conference tab for everyone who holds the role Reviewer. */
class ConferenceTabReviewsLinkTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{list<Role>}> */
    public static function withReviewer(): array
    {
        return [
            'reviewer only' => [[Role::Reviewer]],
            'conference team' => [[Role::ConferenceTeam, Role::Reviewer]],
            'final editor' => [[Role::FinalEditor, Role::Reviewer]],
            'admin' => [[Role::Admin, Role::Reviewer]],
        ];
    }

    /** @param  list<Role>  $roles */
    #[DataProvider('withReviewer')]
    public function test_everyone_with_the_reviewer_role_sees_the_link(array $roles): void
    {
        $user = User::factory()->withRoles(...$roles)->create();

        $this->actingAs($user)->get('/admin/conference')->assertOk()
            ->assertSee('href="'.route('admin.conference.reviews.index').'"', false)->assertDontSee('The submissions for review will appear here.');
    }

    public function test_people_without_the_reviewer_role_do_not_see_the_link(): void
    {
        foreach ([Role::ConferenceTeam, Role::FinalEditor, Role::Admin] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin/conference')->assertOk()
                ->assertDontSee(route('admin.conference.reviews.index'), false);
        }
    }
}
