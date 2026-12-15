<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionRevision;
use App\Conference\WordCount;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\MemberSeeder;
use Database\Seeders\SubmissionSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/** R5-02: the six invented submissions of ERNC99. */
class SubmissionSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
    }

    /** @return Collection<int, Submission> */
    private function seeded()
    {
        $this->seed(SubmissionSeeder::class);

        return Submission::orderBy('id')->get();
    }

    public function test_six_submissions_one_per_state_for_the_draft_conference_ernc99(): void
    {
        $rows = $this->seeded();

        $conference = Conference::where('slug', 'ernc99')->first();
        $this->assertSame('ERNC99', $conference->name);
        $this->assertSame(Conference::DRAFT, $conference->status);
        $this->assertStringEndsWith('(example)', $conference->theme);
        $this->assertTrue($conference->submissions_on_platform);
        $this->assertSame('2029-06-01', $conference->start_date->toDateString());
        // 8 weeks before the start, 23:59 in Berlin (summer time: UTC+2).
        $this->assertSame('2029-04-06 21:59:00', $conference->submission_deadline_at->format('Y-m-d H:i:s'));
        $this->assertSame(500, $conference->submission_word_limit);
        $this->assertGreaterThanOrEqual(2, count($conference->submission_strands));
        $this->assertNotNull($conference->decisions_on);
        $this->assertNotNull($conference->revisions_due_on);
        $this->assertNotNull($conference->register_by_on);

        $this->assertCount(6, $rows);
        $this->assertSame(['draft', 'submitted', 'submitted', 'accepted', 'revising', 'revised'], $rows->pluck('status')->all());
        $this->assertSame(6, $conference->submissions_next_number);
        $this->assertNull($rows[0]->user_id);
        $this->assertNotNull($rows[5]->before_revision);
        $this->assertNotNull($rows[5]->revised_at);
        $this->assertNull($rows[4]->revised_at);
    }

    public function test_the_first_version_of_the_revised_submission_has_every_key_and_stays_invented(): void
    {
        $rows = $this->seeded();
        $first = $rows[5]->firstVersion();

        $this->assertTrue($first['extended']);
        $this->assertSame(['talk', 'poster'], [$rows[5]->format, $first['format']]);
        $this->assertSame('Media and business', $first['strand']);
        $this->assertStringContainsString('(example)', (string) $first['affiliation']);
        $this->assertNull($first['coauthors']);
        $this->assertCount(1, $first['unavailable_days']);
        $this->assertCount(6, $first['sections']);
        $this->assertContains('Format', SubmissionRevision::changedParts($rows[5]));
        $this->assertContains('Co-authors', SubmissionRevision::changedParts($rows[5]));
        $this->assertContains('Days on which the authors cannot present', SubmissionRevision::changedParts($rows[5]));
    }

    public function test_every_address_ends_in_example_org(): void
    {
        foreach ($this->seeded() as $row) {
            $this->assertMatchesRegularExpression('/\A[a-z]+\.[a-z]+@example\.org\z/', $row->email);
        }
    }

    public function test_every_institution_and_co_author_line_says_example(): void
    {
        foreach ($this->seeded() as $row) {
            $this->assertStringEndsWith(' (example)', $row->affiliation);
            foreach (array_filter(explode("\n", (string) $row->coauthors)) as $line) {
                $this->assertMatchesRegularExpression('/\A[^,]+, .+ \(example\)\z/', $line);
            }
            foreach (array_filter(explode("\n", (string) $row->reference_list)) as $line) {
                $this->assertStringContainsString('(example)', $line);
                $this->assertStringNotContainsString('doi', strtolower($line));
                $this->assertStringNotContainsString('http', $line);
            }
        }
    }

    public function test_no_title_name_or_text_comes_from_the_mockup(): void
    {
        $mockup = mb_strtolower((string) file_get_contents(base_path('docs/mockup/data.json')));
        foreach (glob(base_path('docs/mockup/js/*.js')) ?: [] as $file) {
            $mockup .= "\n".mb_strtolower((string) file_get_contents($file));
        }

        foreach ($this->seeded() as $row) {
            $pieces = [$row->title, $row->author_name, $row->email, $row->affiliation];
            foreach (array_filter(explode("\n", (string) $row->coauthors)) as $line) {
                $pieces[] = explode(',', $line)[0];
            }
            foreach ($row->sections as $section) {
                foreach (preg_split('/(?<=\.)\s+/', $section['text']) ?: [] as $sentence) {
                    if (mb_strlen($sentence) >= 25) {
                        $pieces[] = $sentence;
                    }
                }
            }
            foreach ($pieces as $piece) {
                if ($piece !== null && $piece !== '') {
                    $this->assertFalse(str_contains($mockup, mb_strtolower($piece)), 'Found in the mockup: '.$piece);
                }
            }
        }
    }

    public function test_the_numbers_are_unique_and_the_draft_has_none(): void
    {
        $rows = $this->seeded();

        $this->assertNull($rows[0]->reference);
        $this->assertSame(['ERNC99-001', 'ERNC99-002', 'ERNC99-003', 'ERNC99-004', 'ERNC99-005'], $rows->slice(1)->pluck('reference')->all());
        $this->assertCount(6, $rows->pluck('token_hash')->unique());
        foreach ($rows as $row) {
            $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $row->token_hash);
        }
    }

    public function test_each_submitted_row_is_complete_and_within_the_word_limit(): void
    {
        $rows = $this->seeded();

        foreach ($rows->slice(1) as $row) {
            $this->assertNotEmpty($row->title);
            $this->assertContains($row->format, ['talk', 'online', 'poster']);
            $this->assertContains($row->strand, Conference::where('slug', 'ernc99')->first()->submission_strands);
            $this->assertNotEmpty($row->author_name);
            $this->assertCount(6, $row->sections);
            foreach ($row->sections as $section) {
                $this->assertNotSame('', $section['text'], $row->reference);
            }
            $count = WordCount::forSubmission($row);
            $this->assertLessThanOrEqual(500, $count, $row->reference);
            $this->assertGreaterThan(60, $count, $row->reference);
            $keywords = array_map('trim', explode(',', (string) $row->keywords));
            $this->assertGreaterThanOrEqual(3, count($keywords));
            $this->assertLessThanOrEqual(5, count($keywords));
            $this->assertTrue($row->registration_promised);
            $this->assertTrue($row->coauthors_agreed);
            $this->assertNotNull($row->submitted_at);
        }
        $this->assertFalse($rows[0]->registration_promised);
        $this->assertNull($rows[0]->submitted_at);
        $this->assertLessThan(500, WordCount::forSubmission($rows[0]));
    }

    public function test_seeding_twice_adds_nothing(): void
    {
        $this->seed(SubmissionSeeder::class);
        $this->seed(SubmissionSeeder::class);

        $this->assertSame(6, Submission::count());
        $this->assertSame(1, Conference::where('slug', 'ernc99')->count());
    }

    public function test_the_database_seeder_makes_the_submissions_and_the_content_seeder_makes_none(): void
    {
        $this->seed(ContentSeeder::class);
        $this->assertSame(0, Submission::count());
        $this->assertSame(0, Conference::where('slug', 'ernc99')->count());

        config(['ern.seed_password' => 'a-local-test-password']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame(6, Submission::count());
    }

    public function test_the_seeder_refuses_on_staging_and_live(): void
    {
        foreach (['staging', 'production'] as $environment) {
            $this->app['env'] = $environment;
            try {
                $this->app->make(SubmissionSeeder::class)->setContainer($this->app)->__invoke();
                $this->fail('The seeder ran on '.$environment);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('never in production or on staging', $e->getMessage());
            }
        }
        $this->assertSame(0, Submission::count());
        $this->assertSame(0, Conference::where('slug', 'ernc99')->count());
    }

    private function seedReviewers(): void
    {
        $this->seed(MemberSeeder::class);
    }

    public function test_the_seeder_adds_reviews_once_and_only_with_invented_reviewers(): void
    {
        $this->seedReviewers();
        $this->seed(SubmissionSeeder::class);
        $count = SubmissionReview::count();
        $this->seed(SubmissionSeeder::class);

        $this->assertSame($count, SubmissionReview::count());
        $byReference = fn (string $reference) => SubmissionReview::query()
            ->whereIn('submission_id', Submission::where('reference', $reference)->select('id'))->orderBy('id')->get();
        $amara = User::where('email', 'amara.okafor@example.test')->value('id');
        $aiko = User::where('email', 'aiko.tanabe@example.test')->value('id');

        $first = $byReference('ERNC99-001');
        $this->assertSame([[$aiko, 'open'], [$amara, 'done']], $first->map(fn ($r) => [$r->reviewer_id, $r->status])->all());
        $second = $byReference('ERNC99-002');
        $this->assertSame([[$amara, 'conflict']], $second->map(fn ($r) => [$r->reviewer_id, $r->status])->all());
        foreach (['ERNC99-003', 'ERNC99-004', 'ERNC99-005'] as $reference) {
            $this->assertSame(['done', 'done'], $byReference($reference)->pluck('status')->all());
        }
        foreach (SubmissionReview::all() as $row) {
            $this->assertContains($row->reviewer_id, [$amara, $aiko]);
            if ($row->status === 'done') {
                $this->assertNotEmpty($row->comments);
                $this->assertNotNull($row->completed_at);
            }
        }
        // The seeded status words: "In review" with "1 of 2 done", and "Received" for the handed-back one.
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($team)->get('/admin/conference/ernc99/submissions')->assertOk()->assertSee('1 of 2 done')->assertSee('In review')->assertSee('Reviews complete');
    }

    public function test_the_seeder_runs_without_the_member_seeder(): void
    {
        $this->seed(SubmissionSeeder::class);

        $this->assertSame(6, Submission::count());
        $this->assertSame(0, SubmissionReview::count());
    }

    public function test_the_seeded_comments_are_not_from_the_mockup(): void
    {
        $this->seedReviewers();
        $this->seed(SubmissionSeeder::class);
        $mockup = mb_strtolower((string) file_get_contents(base_path('docs/mockup/data.json')));
        foreach (glob(base_path('docs/mockup/js/*.js')) ?: [] as $file) {
            $mockup .= "\n".mb_strtolower((string) file_get_contents($file));
        }

        foreach (SubmissionReview::whereNotNull('comments')->pluck('comments') as $comment) {
            foreach (preg_split('/(?<=\.)\s+/', $comment) ?: [] as $sentence) {
                $this->assertFalse(str_contains($mockup, mb_strtolower($sentence)), 'Found in the mockup: '.$sentence);
            }
        }
    }

    public function test_the_seeder_adds_sent_decisions_that_match_the_states_once(): void
    {
        $this->seedReviewers();
        $this->seed(SubmissionSeeder::class);
        $this->seed(SubmissionSeeder::class);

        $this->assertSame(3, SubmissionDecision::count());
        $byReference = fn (string $reference) => SubmissionDecision::query()
            ->whereIn('submission_id', Submission::where('reference', $reference)->select('id'))->orderBy('round')->get();
        $lukas = User::where('email', 'lukas.brandt@example.test')->value('id');

        $this->assertSame([[1, 'accept']], $byReference('ERNC99-003')->map(fn ($r) => [$r->round, $r->result])->all());
        $this->assertSame([[1, 'revise']], $byReference('ERNC99-004')->map(fn ($r) => [$r->round, $r->result])->all());
        // Revised since, and no round-2 decision yet.
        $this->assertSame([[1, 'revise']], $byReference('ERNC99-005')->map(fn ($r) => [$r->round, $r->result])->all());
        foreach (['ERNC99-001', 'ERNC99-002'] as $reference) {
            $this->assertCount(0, $byReference($reference));
        }
        foreach (SubmissionDecision::all() as $row) {
            // R5-11: the date of the revision is stored at sending, for "Acceptance subject to revisions" only.
            $this->assertSame($row->result === 'revise', $row->revisions_due_on !== null);
            $this->assertNotNull($row->sent_at);
            $this->assertNotNull($row->saved_at);
            $this->assertSame($lukas, $row->decided_by);
            $this->assertNotEmpty($row->feedback);
        }
        // The seeded rows are in the table and the page.
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $this->actingAs($team)->get('/admin/conference/ernc99/submissions')->assertOk()->assertSee('Acceptance subject to revisions')->assertSee('Not decided');
    }

    public function test_the_seeded_feedback_is_not_from_the_mockup(): void
    {
        $this->seedReviewers();
        $this->seed(SubmissionSeeder::class);
        $mockup = mb_strtolower((string) file_get_contents(base_path('docs/mockup/data.json')));
        foreach (glob(base_path('docs/mockup/js/*.js')) ?: [] as $file) {
            $mockup .= "\n".mb_strtolower((string) file_get_contents($file));
        }

        foreach (SubmissionDecision::pluck('feedback') as $feedback) {
            foreach (preg_split('/(?<=\.)\s+/', (string) $feedback) ?: [] as $sentence) {
                $this->assertFalse(str_contains($mockup, mb_strtolower($sentence)), 'Found in the mockup: '.$sentence);
            }
        }
    }
}
