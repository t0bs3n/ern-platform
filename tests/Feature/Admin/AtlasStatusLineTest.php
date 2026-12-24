<?php

namespace Tests\Feature\Admin;

use App\Atlas\BuildStatus;
use App\Enums\Role;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-15: where the platform says how old the files of the atlas are, and that nobody can fetch them. */
class AtlasStatusLineTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    private const WARNING = 'The files of the atlas could not be made since';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 04:30:00');
    }

    public function test_an_admin_sees_the_line_on_system_and_nobody_else_opens_the_page(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->get('/admin/system')->assertOk()->assertSeeInOrder(['Atlas', 'Not made yet']);
        $this->publication();
        $this->built();
        $this->get('/admin/system')->assertOk()->assertSeeInOrder(['Atlas', 'Made on 24 December 2026, 04:30 UTC, 1 work'], false)->assertDontSee('1 works');

        foreach (Role::cases() as $role) {
            if ($role !== Role::Admin) {
                $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin/system')->assertForbidden();
            }
        }
        $this->actingAs(User::factory()->create())->get('/admin/system')->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->get('/admin/system')->assertRedirect(route('login'));
    }

    public function test_only_admins_see_the_warning_after_a_day_or_after_an_hour_without_files(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->built();
        SystemValue::put(BuildStatus::FAILING_SINCE, now()->toIso8601String());
        $this->travel(23)->hours();
        $this->actingAs($admin)->get('/admin')->assertOk()->assertDontSee(self::WARNING);
        BuildStatus::close();
        $this->get('/admin')->assertSee(self::WARNING.' 24 December 2026, 04:30 UTC');
        $this->built();
        SystemValue::put(BuildStatus::FAILING_SINCE, now()->subDay()->toIso8601String());
        $this->get('/admin')->assertSee(self::WARNING);

        foreach (array_filter(Role::cases(), fn (Role $role) => $role !== Role::Admin) as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin')->assertDontSee(self::WARNING);
        }
    }

    public function test_the_check_before_the_launch_names_the_atlas_and_survives_a_missing_table(): void
    {
        Artisan::call('ern:check-launch');
        $this->assertStringContainsString("Atlas: not made yet.\n", Artisan::output());
        $this->assertStringNotContainsString('atlas', implode("\n", array_filter(explode("\n", Artisan::output()), fn ($line) => str_starts_with($line, '- '))));
    }

    public function test_no_address_leads_to_the_files(): void
    {
        $build = $this->built();
        foreach (['/storage/atlas/', '/storage/private/atlas/', '/storage/app/private/atlas/', '/atlas/'] as $folder) {
            $this->get($folder.$build.'/meta.json')->assertNotFound();
        }
    }
}
