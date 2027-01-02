<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Publication;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** What the dress rehearsal of all check sheets found (R1-97), where no other test file is the better place. */
class DressRehearsalTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_message_after_an_action_can_follow_the_jump_to_a_section(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->withSession(['status' => 'The permissions are saved.'])->get('/admin')->assertOk()
            ->assertSee('<div class="x-card x-noprint" role="status" data-follow-jump><p class="x-small" style="margin:0">The permissions are saved.</p>', false);
        $this->assertStringContainsString("document.querySelector('[data-follow-jump]')", (string) file_get_contents(public_path('js/ern.js')));
    }

    public function test_the_admin_area_names_the_teams_too(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();

        $this->actingAs($team)->get('/admin')->assertOk()->assertSee('For the board and the teams')->assertDontSee('Board and admins only');
    }

    public function test_a_past_conference_without_a_summary_says_so(): void
    {
        $conference = Conference::factory()->create(['slug' => 'exbare', 'name' => 'EXBARE', 'status' => Conference::PAST, 'summary' => null, 'start_date' => '2026-03-01', 'end_date' => '2026-03-02']);

        $this->get('/conferences/exbare')->assertOk()->assertSee('No summary has been published yet.')->assertDontSee('Abstracts and recordings');

        $conference->forceFill(['summary' => 'The conference took place.'])->save();
        $this->get('/conferences/exbare')->assertOk()->assertSee('The conference took place.')->assertDontSee('No summary has been published yet.');
    }

    public function test_one_member_is_not_counted_as_members(): void
    {
        $this->seed(ContentSeeder::class);
        $admin = User::factory()->withRoles(Role::Admin, Role::Member)->create(['listed_in_directory' => true]);

        $this->actingAs($admin)->get('/admin/members')->assertOk()->assertSee('1 member')->assertDontSee('1 members');
        $this->actingAs($admin)->get('/members/directory')->assertOk()->assertSee('1 member')->assertDontSee('1 members');
    }

    public function test_the_database_page_writes_large_numbers_with_a_comma(): void
    {
        $first = Publication::factory()->create()->getRawOriginal();
        Publication::factory()->open()->create();
        unset($first['id']);
        foreach (array_chunk(range(1, 1199), 50) as $numbers) {
            DB::table('publications')->insert(array_map(fn (int $n) => array_merge($first, ['slug' => 'row-'.$n, 'doi' => null]), $numbers));
        }
        $this->get('/database')->assertOk()->assertSee('All 1,201 entries')->assertSee('1,200 of them reviewed');
    }

    public function test_the_database_page_writes_the_years_like_the_atlas(): void
    {
        $this->get('/database')->assertOk()->assertSee('Since 2024')->assertDontSee('2024 to 2026')
            ->assertDontSee('Esports research in English from 2006 on');
    }
}
