<?php

namespace Tests\Feature\Database;

use App\Models\PublicationCandidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-16: decided candidates go 180 days after the decision. */
class PruneCandidatesTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function candidate(string $status, ?int $decidedDaysAgo): PublicationCandidate
    {
        $candidate = new PublicationCandidate;
        $candidate->forceFill([
            'source' => 'crossref', 'source_id' => 'id-'.(++$this->n), 'type' => 'article', 'title' => 'Esports (example)',
            'authors' => 'Invented, A.', 'year' => 2026, 'venue' => 'Journal (example)', 'status' => $status,
            'decided_at' => $decidedDaysAgo === null ? null : now()->subDays($decidedDaysAgo),
        ])->save();

        return $candidate;
    }

    public function test_decided_candidates_are_deleted_after_180_days(): void
    {
        $old = $this->candidate(PublicationCandidate::REJECTED, 181);
        $dup = $this->candidate(PublicationCandidate::DUPLICATE, 200);
        $pub = $this->candidate(PublicationCandidate::PUBLISHED, 180);

        $this->artisan('ern:prune-candidates')->expectsOutput('Deleted 3 decided candidate(s).')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelMissing($dup);
        $this->assertModelMissing($pub);
    }

    public function test_decided_candidates_younger_than_180_days_stay(): void
    {
        $young = $this->candidate(PublicationCandidate::REJECTED, 179);

        $this->artisan('ern:prune-candidates')->expectsOutput('Deleted 0 decided candidate(s).')->assertSuccessful();

        $this->assertModelExists($young);
    }

    public function test_new_candidates_are_never_pruned(): void
    {
        $new = $this->candidate(PublicationCandidate::NEW, null);
        $odd = $this->candidate(PublicationCandidate::NEW, 400);
        $undated = $this->candidate(PublicationCandidate::REJECTED, null);

        $this->artisan('ern:prune-candidates')->assertSuccessful();

        $this->assertModelExists($new);
        $this->assertModelExists($odd);
        $this->assertModelExists($undated);
    }
}
