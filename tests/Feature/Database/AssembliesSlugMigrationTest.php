<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** R8-09: a member whose slug is `assemblies` gets the next free slug, because the address belongs to the assemblies now. */
class AssembliesSlugMigrationTest extends TestCase
{
    use DatabaseMigrations;

    /** Roll back the one migration (it undoes nothing), so a member can still be written with the old slug. */
    private function runIt(): void
    {
        Artisan::call('migrate', ['--force' => true]);
    }

    private function undo(): void
    {
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_25_100000_free_the_member_slug_assemblies.php', '--force' => true]);
    }

    public function test_a_member_slugged_assemblies_is_renamed_to_the_next_free_slug(): void
    {
        $this->undo();
        $member = User::factory()->create(['slug' => 'assemblies']);
        User::factory()->create(['slug' => 'assemblies-2']);

        $this->runIt();

        $this->assertSame('assemblies-3', $member->fresh()->slug);
        $this->assertSame('assemblies-2', User::where('slug', 'assemblies-2')->value('slug'));
    }

    public function test_the_renamed_member_page_and_the_directory_still_work(): void
    {
        $this->undo();
        $member = User::factory()->create(['slug' => 'assemblies', 'first_name' => 'Ada', 'last_name' => 'Example', 'listed_in_directory' => true]);
        $this->runIt();
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get('/members/assemblies-2')->assertOk()->assertSee('Ada');
        $this->actingAs($viewer)->get('/members/directory')->assertOk()->assertSee('assemblies-2', false);
        $this->actingAs($viewer)->get('/members/assemblies')->assertOk()->assertSee('General Assemblies');
        $this->assertSame('assemblies-2', $member->fresh()->slug);
    }

    public function test_assemblies_is_reserved_for_new_slugs(): void
    {
        $this->assertContains('assemblies', User::RESERVED_SLUGS);
        $this->assertMatchesRegularExpression('/\Aassemblies-[a-z0-9]{6}\z/', User::uniqueSlug('Assemblies', ''));
    }

    public function test_the_migration_changes_nothing_without_such_a_member(): void
    {
        $this->undo();
        $member = User::factory()->create(['slug' => 'ada-example']);

        $this->runIt();

        $this->assertSame('ada-example', $member->fresh()->slug);
    }
}
