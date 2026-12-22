<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R5-43: conflicts declared before the table are filled in from the content log. */
class EditorConflictMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_the_person_of_a_conflict_that_is_still_set_is_filled_in(): void
    {
        [$first, $second] = User::factory()->count(2)->withRoles(Role::FinalEditor)->create()->all();
        [$set, $cleared, $silent] = Submission::factory()->count(3)->create()->all();
        foreach ([[$first, $set], [$second, $set], [$first, $cleared]] as [$person, $submission]) {
            ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::EDITOR_CONFLICT, $person->id, $submission->id);
        }
        DB::table('submissions')->whereIn('id', [$set->id, $silent->id])->update(['editor_conflict' => true]);
        $migration = require database_path('migrations/2027_02_02_100000_create_submission_editor_conflicts_table.php');
        $migration->down();

        $migration->up();

        $rows = DB::table('submission_editor_conflicts')->get()->map(fn ($row) => [(int) $row->submission_id, (int) $row->user_id])->all();
        $this->assertSame([[$set->id, $second->id]], $rows);
    }
}
