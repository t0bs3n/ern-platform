<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionForm;
use App\Conference\SubmissionLink;
use App\Conference\SubmissionRevision;
use App\Mail\RevisionReceived;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesRevisions;
use Tests\TestCase;

/**
 * R5-12: until when an author may revise. The day counts until its end in the conference's zone (New York, UTC-4 in April 2027):
 * 15 April, 23:59:59 is 16 April, 03:59:59 UTC. The date is the later of the one on the sent decision and the conference's. Invented data only.
 */
class SubmissionRevisionDueDateTest extends TestCase
{
    use MakesRevisions;
    use RefreshDatabase;

    private const END_OF_DUE_DAY = '2027-04-16 03:59:59';

    private const START_OF_NEXT_DAY = '2027-04-16 04:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    private function open(string $token): bool
    {
        return str_contains($this->get('/submissions/'.$token)->assertOk()->getContent(), 'Revise the abstract');
    }

    public function test_open_at_the_last_second_of_the_due_day_and_closed_at_midnight(): void
    {
        [$row, $token] = $this->makeRevising();

        $this->travelTo(self::END_OF_DUE_DAY);
        $this->assertTrue(SubmissionRevision::isOpen($row->fresh()));
        $this->assertTrue($this->open($token));
        $this->act($token, [], 'revise')->assertOk()->assertSee('Preview the revision');

        $this->travelTo(self::START_OF_NEXT_DAY);
        $this->assertFalse(SubmissionRevision::isOpen($row->fresh()));
        $this->assertFalse($this->open($token));
        $this->get('/submissions/'.$token)->assertSee('The date for the revision has passed. Please write to '.config('ern.conference_email').' and name your reference number.');
    }

    public function test_the_conference_date_moved_later_opens_it_for_the_author(): void
    {
        [$row, $token] = $this->makeRevising();
        $this->conference->forceFill(['revisions_due_on' => '2027-04-30'])->save();

        $this->travelTo('2027-04-20 12:00:00');
        $this->assertTrue($this->open($token));
        $this->get('/submissions/'.$token)->assertSee('The revised abstract is due on 30 April 2027.');
        $this->assertSame('2027-04-30', SubmissionRevision::dueOn($row->fresh())->format('Y-m-d'));

        $this->travelTo('2027-05-01 04:00:00');
        $this->assertFalse($this->open($token));
    }

    public function test_the_conference_date_moved_earlier_does_not_shorten_the_date_the_author_was_told(): void
    {
        [$row, $token] = $this->makeRevising();
        $this->conference->forceFill(['revisions_due_on' => '2027-04-05'])->save();

        $this->travelTo('2027-04-10 12:00:00');
        $this->assertTrue($this->open($token));
        $this->get('/submissions/'.$token)->assertSee('The revised abstract is due on 15 April 2027.');
        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk()->assertSee('Thank you, your revision is received');
        $this->assertSame(Submission::REVISED, $row->fresh()->status);
    }

    public function test_a_cleared_conference_date_leaves_the_stored_one(): void
    {
        [$row, $token] = $this->makeRevising();
        $this->conference->forceFill(['revisions_due_on' => null])->save();

        $this->travelTo('2027-04-10 12:00:00');
        $this->assertTrue($this->open($token));
        $this->assertSame('2027-04-15', SubmissionRevision::dueOn($row->fresh())->format('Y-m-d'));
        $this->travelTo(self::START_OF_NEXT_DAY);
        $this->assertFalse($this->open($token));
    }

    public function test_without_any_date_it_is_closed(): void
    {
        [$row, $token] = $this->makeRevising(decisionDue: null);
        $this->conference->forceFill(['revisions_due_on' => null])->save();

        $this->assertNull(SubmissionRevision::dueOn($row->fresh()));
        $this->assertFalse(SubmissionRevision::isOpen($row->fresh()));
        $this->assertFalse($this->open($token));
    }

    public function test_only_the_sent_round_one_decision_counts(): void
    {
        [$row, $token] = $this->makeRevising(decisionDue: null);
        // An unsent decision (a saved one) does not tell the author anything yet.
        SubmissionDecision::factory()->result(SubmissionDecision::REVISE)->create(['submission_id' => $row->id, 'revisions_due_on' => '2027-06-30']);
        $this->conference->forceFill(['revisions_due_on' => '2027-04-15'])->save();

        $this->assertSame('2027-04-15', SubmissionRevision::dueOn($row->fresh())->format('Y-m-d'));
    }

    public function test_the_status_sentence_shows_the_later_date(): void
    {
        [, $token] = $this->makeRevising(decisionDue: '2027-04-20');

        $this->get('/submissions/'.$token)->assertSee('Your abstract is accepted if you make the changes below. The revised abstract is due on 20 April 2027.');
        $this->conference->forceFill(['revisions_due_on' => '2027-05-02'])->save();
        $this->get('/submissions/'.$token)->assertSee('The revised abstract is due on 2 May 2027.');
    }

    public function test_when_closed_a_post_shows_the_text_read_only_and_stores_nothing(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();
        $this->travelTo(self::START_OF_NEXT_DAY);

        foreach (['revision-preview', 'revision-submit', 'revision-edit'] as $do) {
            $page = $this->act($token, $this->revisionFields(), $do)->assertOk()
                ->assertSee('The date for the revision has passed.')->assertSee('Please write to '.config('ern.conference_email').' and name your reference number.')
                ->assertSee('Your text is still here, so that you can copy it. Nothing was stored.')->assertSee('The revised invented title')
                ->assertDontSee('Submit the revision')->assertDontSee('Preview the revision');
            $this->assertStringNotContainsString('<textarea', $page->getContent());
        }
        $this->act($token, [], 'revise')->assertOk()->assertSee('The date for the revision has passed.')->assertDontSee('Your text is still here');
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_a_revision_whose_date_passes_under_the_lock_is_refused(): void
    {
        [$row, $token] = $this->makeRevising();
        // The author's request reads the row on the last day, and the day ends before the lock is taken.
        $this->travelTo(self::END_OF_DUE_DAY);
        Event::listen(TransactionBeginning::class, fn () => $this->travelTo(self::START_OF_NEXT_DAY));
        $before = $row->fresh()->getAttributes();

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk()
            ->assertSee('The date for the revision has passed.')->assertSee('Your text is still here, so that you can copy it. Nothing was stored.');

        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_a_stale_copy_is_refused_under_the_row_lock_and_a_deleted_row_is_gone(): void
    {
        [$row, $token] = $this->makeRevising();
        $stale = SubmissionLink::find($token);
        $typed = SubmissionForm::typedOf($row) + [];
        $typed['sub_title'] = 'Written by a stale tab';
        $typed['sub_registration'] = '1';
        $typed['sub_agreed'] = '1';

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();
        $this->assertSame('already', SubmissionRevision::submit($stale, $typed)['result']);
        $this->assertNotSame('Written by a stale tab', $row->fresh()->title);

        $row->delete();
        $this->assertSame(['result' => 'gone', 'submission' => null], SubmissionRevision::submit($stale, $typed));
    }

    public function test_a_row_that_already_holds_a_first_copy_is_never_overwritten(): void
    {
        [$row, $token] = $this->makeRevising();
        $row->forceFill(['before_revision' => ['title' => 'Kept first title']])->save();
        $typed = SubmissionForm::typedOf($row->fresh());
        $typed['sub_title'] = 'A new title';

        $this->assertSame('closed', SubmissionRevision::submit($row->fresh(), $typed)['result']);
        $this->assertSame('Kept first title', $row->fresh()->firstVersion()['title']);
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
    }

    public function test_the_revision_locks_the_submission_row_first_and_no_conference_row(): void
    {
        [, $token] = $this->makeRevising();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        $began = null;
        Event::listen(TransactionBeginning::class, function () use (&$queries, &$began) {
            $began ??= count($queries);
        });

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();

        $this->assertNotNull($began);
        $inside = array_slice($queries, $began);
        $first = $inside[0] ?? '';
        $this->assertMatchesRegularExpression('/^select .* from [`"]submissions[`"] where [`"]submissions[`"]\.[`"]id[`"] = \?/', $first);
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $first);
        }
        foreach ($inside as $sql) {
            $this->assertStringNotContainsString('for update', preg_match('/from [`"]conferences[`"]/', $sql) === 1 ? $sql : '');
        }
        Mail::assertSent(RevisionReceived::class, 1);
    }
}
