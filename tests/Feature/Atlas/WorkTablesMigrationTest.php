<?php

namespace Tests\Feature\Atlas;

use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * R9-03: the tables of the atlas, up and down on filled tables. DatabaseMigrations and not RefreshDatabase: inside a
 * transaction SQLite cannot switch foreign keys off while it rebuilds a table, and would delete the rows that hang on it.
 */
class WorkTablesMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const FILES = [
        // Built on the columns of these files (R9-12), so it goes first.
        '2027_02_08_100000_add_review_before_to_publications',
        '2027_02_05_140000_add_suggested_topics_to_publication_candidates', '2027_02_05_130000_create_work_links_table',
        '2027_02_05_120000_create_work_tables', '2027_02_05_110000_add_atlas_columns_to_conference_abstracts',
        '2027_02_05_100000_add_atlas_columns_to_publications',
    ];

    private function down(): void
    {
        foreach (self::FILES as $file) {
            Artisan::call('migrate:rollback', ['--path' => 'database/migrations/'.$file.'.php', '--force' => true]);
        }
        $this->assertFalse(Schema::hasColumn('publications', 'review'));
        $this->assertFalse(Schema::hasTable('work_topics'));
    }

    private function up(): void
    {
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasColumn('publications', 'review'));
    }

    public function test_down_and_up_on_filled_tables_lose_no_entry_saved_row_or_merge_and_existing_entries_become_reviewed(): void
    {
        $member = User::factory()->create();
        $kept = Publication::factory()->open()->create();
        $merged = Publication::factory()->create();
        $merged->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $kept->id, 'reviewed_by' => $member->id])->save();
        DB::table('publications')->update(['updated_at' => '2026-01-02 03:04:05']);
        DB::table('saved_publications')->insert(['user_id' => $member->id, 'publication_id' => $kept->id, 'created_at' => now()]);

        $this->down();
        $this->up();

        $this->assertSame(2, DB::table('publications')->count());
        $this->assertSame(1, DB::table('saved_publications')->count());
        $this->assertSame($kept->id, (int) DB::table('publications')->where('id', $merged->id)->value('merged_into_id'));
        foreach (DB::table('publications')->get() as $row) {
            $this->assertSame('reviewed', $row->review);
            $this->assertNull($row->reviewed_at);
            $this->assertNull($row->reviewed_by);
            $this->assertStringStartsWith('2026-01-02 03:04:05', $row->updated_at);
        }
    }

    public function test_a_row_without_a_word_is_open(): void
    {
        $row = (array) DB::table('publications')->find(Publication::factory()->create()->id);
        unset($row['id'], $row['review']);
        $row['slug'] = 'another-2020';
        $row['doi'] = null;
        $id = DB::table('publications')->insertGetId($row);

        $this->assertSame('open', DB::table('publications')->where('id', $id)->value('review'));
        $this->assertSame('open', (new Publication)->review);
    }

    public function test_the_tables_have_the_columns_and_keys_of_the_data_model(): void
    {
        $this->assertSame(['work_type', 'work_id', 'topic'], Schema::getColumnListing('work_topics'));
        $this->assertSame(['work_type', 'work_id', 'theme'], Schema::getColumnListing('work_themes'));
        $this->assertSame(['work_type', 'work_id', 'country'], Schema::getColumnListing('work_countries'));
        $this->assertSame(['from_id', 'to_id', 'kind'], Schema::getColumnListing('work_links'));
        $this->assertTrue(Schema::hasColumn('publication_candidates', 'suggested_topics'));

        $indexes = fn (string $table) => array_map(fn (array $index) => implode(',', $index['columns']), Schema::getIndexes($table));
        $primary = fn (string $table) => collect(Schema::getIndexes($table))->firstWhere('primary', true)['columns'];
        $this->assertSame(['work_type', 'work_id', 'topic'], $primary('work_topics'));
        $this->assertContains('topic,work_type,work_id', $indexes('work_topics'));
        $this->assertSame(['work_type', 'work_id', 'theme'], $primary('work_themes'));
        $this->assertSame(['work_type', 'work_id', 'country'], $primary('work_countries'));
        $this->assertSame(['from_id', 'to_id', 'kind'], $primary('work_links'));
        $this->assertContains('status,review', $indexes('publications'));
        $this->assertContains('review,id', $indexes('publications'));
        foreach (['publications', 'conference_abstracts'] as $table) {
            $this->assertTrue(collect(Schema::getIndexes($table))->contains(fn (array $index) => $index['unique'] && $index['columns'] === ['literature_id']), $table);
        }
    }
}
