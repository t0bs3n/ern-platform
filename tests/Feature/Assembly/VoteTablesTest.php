<?php

namespace Tests\Feature\Assembly;

use App\Models\AssemblyBallot;
use App\Models\AssemblyVoter;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R8-11: the five tables have exactly the columns of docs/DATA_MODEL.md and nothing that could link a ballot to a person. */
class VoteTablesTest extends TestCase
{
    use DatabaseMigrations;

    /** @return list<string> */
    private function columns(string $table): array
    {
        $names = Schema::getColumnListing($table);
        sort($names);

        return $names;
    }

    public function test_assembly_votes_has_exactly_the_columns_of_the_data_model(): void
    {
        $expected = ['id', 'assembly_id', 'position', 'kind', 'topic', 'title', 'places', 'board_part', 'majority', 'subject_user_id', 'status', 'opened_at', 'closed_at',
            'confirmed_at', 'opened_by', 'closed_by', 'confirmed_by', 'present_count', 'present_all_count', 'present_ordinary_count', 'members_count', 'ordinary_members_count', 'ballots_count', 'yes_count', 'no_count', 'abstain_count',
            'empty_count', 'passed', 'applied_at', 'applied_by', 'created_at', 'updated_at'];
        sort($expected);
        $this->assertSame($expected, $this->columns('assembly_votes'));
    }

    public function test_assembly_candidates_and_exclusions_have_exactly_their_columns(): void
    {
        $candidates = ['id', 'vote_id', 'user_id', 'name', 'position', 'votes', 'rank', 'outcome', 'accepted_at'];
        sort($candidates);
        $this->assertSame($candidates, $this->columns('assembly_candidates'));
        $this->assertSame(['board', 'user_id', 'vote_id'], $this->columns('assembly_vote_exclusions'));
    }

    public function test_the_board_column_defaults_to_false_and_its_migration_rolls_back(): void
    {
        $vote = DB::table('assembly_votes')->insertGetId(['assembly_id' => DB::table('assemblies')->insertGetId(['title' => 'Invented', 'format' => 'in_person', 'timezone' => 'Europe/Berlin', 'starts_at' => now(), 'place' => 'x', 'agenda' => 'x', 'status' => 'open']), 'position' => 1, 'kind' => 'question', 'topic' => 'general', 'title' => 'x', 'majority' => 'simple', 'status' => 'draft']);
        $user = User::factory()->create();
        DB::table('assembly_vote_exclusions')->insert(['vote_id' => $vote, 'user_id' => $user->id]);
        $this->assertSame(0, (int) DB::table('assembly_vote_exclusions')->value('board'));

        $migration = require base_path('database/migrations/2027_01_27_110000_add_board_to_assembly_vote_exclusions.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('assembly_vote_exclusions', 'board'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('assembly_vote_exclusions', 'board'));
    }

    public function test_the_member_count_columns_roll_back_and_come_again(): void
    {
        $columns = ['present_all_count', 'present_ordinary_count', 'members_count', 'ordinary_members_count'];
        $migration = require base_path('database/migrations/2027_01_29_100000_add_member_counts_to_assembly_votes.php');
        $migration->down();
        foreach ($columns as $column) {
            $this->assertFalse(Schema::hasColumn('assembly_votes', $column));
        }
        $migration->up();
        foreach ($columns as $column) {
            $this->assertTrue(Schema::hasColumn('assembly_votes', $column));
        }
    }

    public function test_assembly_ballots_has_only_id_vote_id_answer_and_choices(): void
    {
        $this->assertSame(['answer', 'choices', 'id', 'vote_id'], $this->columns('assembly_ballots'));
        foreach ($this->columns('assembly_ballots') as $column) {
            $this->assertDoesNotMatchRegularExpression('/user|member|session|ip|network|time|_at|created|updated|count|order|position/i', $column);
        }
    }

    public function test_assembly_ballots_primary_key_is_the_id_alone(): void
    {
        $key = collect(Schema::getIndexes('assembly_ballots'))->firstWhere('primary', true);
        $this->assertSame(['id'], $key['columns']);
        $id = collect(Schema::getColumns('assembly_ballots'))->firstWhere('name', 'id');
        $this->assertFalse($id['auto_increment']);
        $this->assertStringContainsString('char', strtolower($id['type']));
    }

    public function test_assembly_voters_has_no_id_and_no_time_and_its_key_is_vote_and_member(): void
    {
        $this->assertSame(['user_id', 'vote_id'], $this->columns('assembly_voters'));
        $key = collect(Schema::getIndexes('assembly_voters'))->firstWhere('primary', true);
        $this->assertSame(['vote_id', 'user_id'], $key['columns']);
    }

    public function test_the_ballot_model_has_no_timestamps_no_increment_a_string_key_and_no_has_uuids(): void
    {
        $ballot = new AssemblyBallot;
        $this->assertFalse($ballot->timestamps);
        $this->assertFalse($ballot->getIncrementing());
        $this->assertSame('string', $ballot->getKeyType());
        $this->assertNotContains(HasUuids::class, class_uses_recursive(AssemblyBallot::class));
        $this->assertFalse((new AssemblyVoter)->timestamps);
        foreach ([AssemblyBallot::class, AssemblyVoter::class] as $class) {
            $source = (string) file_get_contents((new \ReflectionClass($class))->getFileName());
            $this->assertStringNotContainsString('$touches', $source);
            $this->assertStringNotContainsString('dispatchesEvents', $source);
            $this->assertStringNotContainsString('function booted', $source);
            $this->assertStringNotContainsString('Observer', $source);
        }
    }

    public function test_nothing_on_the_ballot_and_voter_models_is_fillable(): void
    {
        foreach ([new AssemblyBallot, new AssemblyVoter] as $model) {
            $this->assertSame([], $model->getFillable());
            $this->assertSame(['*'], $model->getGuarded());
            $this->assertFalse($model->isFillable('answer'));
            $this->assertFalse($model->isFillable('user_id'));
        }
    }

    public function test_migrations_roll_back_and_run_again(): void
    {
        $tables = ['assembly_votes', 'assembly_candidates', 'assembly_vote_exclusions', 'assembly_voters', 'assembly_ballots'];
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
        // The migration file itself, so a newer migration does not change what this test undoes. The tables that point at users and
        // assemblies go in the order of the file's own down().
        $migration = require base_path('database/migrations/2026_12_27_100000_create_assembly_votes_tables.php');
        $migration->down();
        foreach ($tables as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $migration->up();
        foreach ($tables as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }
}
