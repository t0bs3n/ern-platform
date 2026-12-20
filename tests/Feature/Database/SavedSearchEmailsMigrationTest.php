<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R6-06: the migration of the e-mail frequency runs both ways, and older searches stay silent. */
class SavedSearchEmailsMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const PATH = 'database/migrations/2027_01_23_100000_add_email_frequency_to_saved_searches.php';

    public function test_existing_rows_become_no_email_after_the_migration(): void
    {
        $user = User::factory()->create();
        // By path, so a later migration does not change what this test rolls back.
        Artisan::call('migrate:rollback', ['--path' => self::PATH, '--force' => true]);
        $this->assertFalse(Schema::hasColumn('saved_searches', 'email_frequency'));
        DB::table('saved_searches')->insert(['user_id' => $user->id, 'params' => '{"q":"old"}', 'params_hash' => str_repeat('a', 64), 'created_at' => now(), 'updated_at' => now()]);

        Artisan::call('migrate', ['--force' => true]);

        $row = DB::table('saved_searches')->first();
        $this->assertSame('none', $row->email_frequency);
        $this->assertNull($row->digest_checked_at);
    }

    public function test_it_rolls_back_and_migrates_again(): void
    {
        $this->assertTrue(Schema::hasColumns('saved_searches', ['email_frequency', 'digest_checked_at']));
        $this->assertContains('saved_searches_digest_due_index', array_column(Schema::getIndexes('saved_searches'), 'name'));

        Artisan::call('migrate:rollback', ['--path' => self::PATH, '--force' => true]);

        $this->assertFalse(Schema::hasColumn('saved_searches', 'email_frequency'));
        $this->assertFalse(Schema::hasColumn('saved_searches', 'digest_checked_at'));
        $this->assertNotContains('saved_searches_digest_due_index', array_column(Schema::getIndexes('saved_searches'), 'name'));
        $this->assertTrue(Schema::hasColumn('saved_searches', 'params_hash'), 'only this migration went');

        Artisan::call('migrate', ['--force' => true]);

        $this->assertTrue(Schema::hasColumns('saved_searches', ['email_frequency', 'digest_checked_at']));
    }
}
