<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R6-07: the table of the stop links runs both ways, with the named indexes. */
class DigestStopLinksMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const PATH = 'database/migrations/2027_01_25_100000_create_digest_stop_links_table.php';

    public function test_the_table_columns_and_index_names(): void
    {
        $this->assertTrue(Schema::hasTable('digest_stop_links'));
        $this->assertSame(['created_at', 'id', 'token_hash', 'user_id'], collect(Schema::getColumnListing('digest_stop_links'))->sort()->values()->all());
        $names = array_column(Schema::getIndexes('digest_stop_links'), 'name');
        $this->assertContains('digest_stop_links_token_hash_unique', $names);
        $this->assertContains('digest_stop_links_created_at_index', $names);
        foreach ($names as $name) {
            $this->assertLessThan(64, strlen($name));
        }

        // The hash is unique, and the row has a creation time by default.
        $user = User::factory()->create();
        DB::table('digest_stop_links')->insert(['user_id' => $user->id, 'token_hash' => str_repeat('a', 64)]);
        $this->assertNotNull(DB::table('digest_stop_links')->value('created_at'));
        $this->expectException(QueryException::class);
        DB::table('digest_stop_links')->insert(['user_id' => $user->id, 'token_hash' => str_repeat('a', 64)]);
    }

    public function test_it_rolls_back_and_migrates_again(): void
    {
        Artisan::call('migrate:rollback', ['--path' => self::PATH, '--force' => true]);
        $this->assertFalse(Schema::hasTable('digest_stop_links'));

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('digest_stop_links'));
        $this->assertContains('digest_stop_links_created_at_index', array_column(Schema::getIndexes('digest_stop_links'), 'name'));
    }
}
