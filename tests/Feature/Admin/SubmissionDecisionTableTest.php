<?php

namespace Tests\Feature\Admin;

use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: the column "Final decision" of the table. Time is pinned. */
class SubmissionDecisionTableTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
    }

    private function table(?User $by = null): string
    {
        return $this->actingAs($by ?? $this->admin)->get('/admin/conference/ernc28/submissions')->assertOk()->getContent();
    }

    /** The cells of the column for one title. */
    private function cell(string $html, string $title): string
    {
        $this->assertSame(1, preg_match('/'.preg_quote($title, '/').'.*?<td>[^<]*<\/td>\s*<td>[^<]*<\/td>\s*<td[^>]*>(.*?)<\/td>/s', $html, $found), $title);

        return trim(strip_tags($found[1]));
    }

    public function test_the_column_shows_the_result_or_not_decided(): void
    {
        $decided = Submission::factory()->create(['conference_id' => $this->conference->id, 'title' => 'Alpha Decided Title']);
        Submission::factory()->create(['conference_id' => $this->conference->id, 'title' => 'Beta Undecided Title']);
        SubmissionDecision::factory()->result('revise')->create(['submission_id' => $decided->id]);

        $html = $this->table();

        $this->assertSame('Acceptance subject to revisions', $this->cell($html, 'Alpha Decided Title'));
        $this->assertSame('Not decided', $this->cell($html, 'Beta Undecided Title'));
    }

    public function test_the_highest_round_counts(): void
    {
        $row = Submission::factory()->create(['conference_id' => $this->conference->id, 'title' => 'Gamma Round Title', 'status' => Submission::REVISED]);
        SubmissionDecision::factory()->result('revise')->sent()->create(['submission_id' => $row->id]);
        SubmissionDecision::factory()->result('reject', 2)->create(['submission_id' => $row->id]);

        $this->assertSame('Rejection', $this->cell($this->table(), 'Gamma Round Title'));
    }

    public function test_with_the_conflict_declared_and_nothing_decided_the_row_says_so(): void
    {
        Submission::factory()->create(['conference_id' => $this->conference->id, 'title' => 'Delta Conflict Title', 'editor_conflict' => true]);

        $this->assertSame('Not decided Decided by an admin', preg_replace('/\s+/', ' ', $this->cell($this->table(), 'Delta Conflict Title')));
    }

    public function test_the_own_row_still_shows_only_the_number(): void
    {
        $own = Submission::factory()->forUser($this->admin)->create(['conference_id' => $this->conference->id, 'title' => 'Epsilon Own Title']);
        SubmissionDecision::factory()->create(['submission_id' => $own->id]);

        $html = $this->table();

        $this->assertStringContainsString($own->reference, $html);
        $this->assertStringContainsString('Your own submission', $html);
        $this->assertStringNotContainsString('Epsilon Own Title', $html);
        $this->assertStringNotContainsString('Acceptance', $html);
    }

    public function test_the_query_count_stays_bounded(): void
    {
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->table();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        $count();
        $one = $count();
        for ($i = 0; $i < 6; $i++) {
            $row = Submission::factory()->create(['conference_id' => $this->conference->id]);
            SubmissionDecision::factory()->create(['submission_id' => $row->id]);
        }

        $this->assertSame($one, $count());
    }
}
