<?php

namespace Tests\Feature\Neighbors;

use App\Conference\AbstractFromSubmission;
use App\Conference\AbstractImportFile;
use App\Conference\AuthorClaims;
use App\Conference\FinalDecision;
use App\Conference\MemberAgenda;
use App\Conference\MemberSubmissions;
use App\Conference\OwnReview;
use App\Conference\ReviewerAssignment;
use App\Conference\ReviewerAssignmentException;
use App\Conference\SubmissionConflicts;
use App\Conference\SubmissionRetention;
use App\Conference\SubmissionRevision;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstractClaim;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesClaims;
use Tests\Support\MakesProgram;
use Tests\TestCase;

/** R1-84: a step for one submission, review, claim, abstract or conference finds nothing of another one. Invented people only. */
class ConferenceNeighborsTest extends TestCase
{
    use MakesClaims;
    use MakesProgram;
    use RefreshDatabase;

    private Conference $other;

    private Conference $mine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-01 12:00:00');
        $this->other = $this->makeConference('otherconf');
        $this->mine = $this->makeConference('mineconf');
    }

    private function submission(Conference $conference, string $status = Submission::SUBMITTED, array $values = []): Submission
    {
        return Submission::factory()->create($values + ['conference_id' => $conference->id, 'status' => $status]);
    }

    private function declared(Submission $submission, User $user): void
    {
        DB::table('submission_editor_conflicts')->insert(['submission_id' => $submission->id, 'user_id' => $user->id]);
    }

    public function test_accepted_submissions_get_numbers_and_refs_of_their_own_conference(): void
    {
        $this->makeAbstract($this->other, 'Foreign', attributes: ['ref' => 'SAME-001'])->forceFill(['position' => 40])->save();
        $row = $this->submission($this->mine, Submission::ACCEPTED, ['reference' => 'SAME-001']);
        SubmissionDecision::factory()->sent()->create(['submission_id' => $row->id]);

        $done = app(AbstractFromSubmission::class)->createAll($this->mine, User::factory()->withRoles(Role::Admin)->create());

        $this->assertSame(['created' => 1, 'existing' => 0, 'unfit' => 0], $done);
        $this->assertSame(1, (int) $row->fresh()->conferenceAbstract->position);
    }

    public function test_an_import_of_abstracts_compares_with_its_own_conference(): void
    {
        $foreign = $this->makeAbstract($this->other, 'Foreign', attributes: ['ref' => 'A-1']);
        $this->makeSlot($this->makeSession($this->other), null, $foreign);

        $this->assertSame([], AbstractImportFile::abstracts($this->mine));
        $this->assertSame([], AbstractImportFile::placedRefs($this->mine));
    }

    public function test_claims_belong_to_one_member_and_one_conference(): void
    {
        $foreign = $this->makeAbstract($this->other);
        $abstract = $this->makeAbstract($this->mine);
        $neighbor = $this->makeListedMember('Foreign', 'Neighbor');
        $me = $this->makeListedMember();
        $this->makeClaim($neighbor, $abstract, 0, ConferenceAbstractClaim::CONFIRMED);
        for ($i = 0; $i < ConferenceAbstractClaim::OPEN_MAX; $i++) {
            $this->makeClaim($neighbor, $this->makeAbstract($this->other, 'Foreign '.$i));
        }

        $this->assertCount(0, AuthorClaims::confirmedFor($me));
        // The full list of the neighbor and the claim on another abstract stop nothing here.
        $this->makeClaim($me, $foreign);
        $this->assertSame(ConferenceAbstractClaim::OPEN, app(AuthorClaims::class)->claim($me, $abstract, '1', null)->status);
        $this->assertSame(1, AuthorClaims::openCount($this->mine));

        $page = $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/conference/mineconf/claims')->assertOk();
        $this->assertCount(1, $page->viewData('claims'));
        $this->assertSame(['open' => 1, 'confirmed' => 1, 'refused' => 0], $page->viewData('counts'));
    }

    public function test_the_page_of_an_abstract_shows_the_own_claim_on_it_and_its_own_transcript(): void
    {
        $recording = ['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_minutes' => 20, 'recording_agreed' => true,
            'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-09-01'];
        $foreign = $this->makeAbstract($this->mine, 'Foreign');
        $foreign->forceFill($recording + ['transcript' => '0:00 A foreign line.'])->save();
        $abstract = $this->makeAbstract($this->mine, 'Mine');
        $abstract->forceFill($recording + ['transcript' => '0:00 An own line.'])->save();
        $me = $this->makeMember();
        $this->makeClaim($me, $foreign);

        $page = $this->actingAs($me)->get('/conferences/mineconf/abstracts/'.$abstract->id)->assertOk()->assertSee('An own line.')->assertDontSee('A foreign line.');
        $this->assertNull($page->viewData('ownClaim'));
    }

    public function test_an_agenda_is_filled_and_read_for_one_member(): void
    {
        $this->mine->forceFill(['status' => Conference::UPCOMING, 'program_published_at' => now()->subDay()])->save();
        $slot = $this->makeSlot($this->makeSession($this->mine, starts: '2026-11-03 14:00:00', ends: '2026-11-03 15:00:00'), null, $this->makeAbstract($this->mine), '2026-11-03 14:10:00', '2026-11-03 14:30:00');
        [$neighbor, $me] = [$this->makeMember(), $this->makeMember()];
        MemberAgenda::addMany($neighbor, $this->mine, [$slot->id]);

        $this->assertSame([], MemberAgenda::ids($me, $this->mine));
        MemberAgenda::addMany($me, $this->mine, [$slot->id]);
        $this->assertSame([$slot->id => true], MemberAgenda::ids($me, $this->mine));
    }

    public function test_the_member_page_counts_the_submissions_of_the_newest_conference(): void
    {
        $now = Conference::factory()->upcoming()->create(['submissions_on_platform' => true, 'submission_deadline_at' => now()->addMonth()]);
        $me = $this->makeMember();
        $this->submission($this->other, values: ['user_id' => $me->id, 'submitted_at' => now()->subYear()]);
        $this->submission($now, values: ['user_id' => $me->id]);

        $this->assertSame(1, MemberSubmissions::overview($me)['tile']['count'] ?? null);
    }

    public function test_a_reviewer_cannot_write_or_hand_back_the_review_of_somebody_else(): void
    {
        [$neighbor, $me] = [User::factory()->withRoles(Role::Reviewer)->create(), User::factory()->withRoles(Role::Reviewer)->create()];
        $review = SubmissionReview::factory()->create(['submission_id' => $this->submission($this->mine)->id, 'reviewer_id' => $neighbor->id]);

        foreach (['save', 'handBack'] as $step) {
            try {
                $step === 'save' ? app(OwnReview::class)->save($review, $me, 'reject', 'Foreign text.') : app(OwnReview::class)->handBack($review, $me);
                $this->fail('The review of somebody else was changed.');
            } catch (ReviewerAssignmentException $refused) {
                $this->assertTrue($refused->missing);
            }
        }
        $this->assertSame([SubmissionReview::OPEN, null], [$review->fresh()->status, $review->fresh()->comments]);
    }

    public function test_the_decision_on_another_submission_closes_nothing_here(): void
    {
        SubmissionDecision::factory()->create(['submission_id' => $this->submission($this->mine)->id]);

        $this->assertTrue(ReviewerAssignment::isOpenFor($this->submission($this->mine)));
    }

    public function test_a_conflict_hides_one_submission_from_one_person(): void
    {
        $foreign = $this->submission($this->mine);
        $row = $this->submission($this->mine);
        [$neighbor, $me] = [User::factory()->withRoles(Role::Reviewer)->create(), User::factory()->withRoles(Role::Reviewer)->create()];
        $this->declared($row, $neighbor);
        $this->declared($foreign, $me);

        $this->assertFalse(SubmissionConflicts::declared($me, $row));
        $this->assertTrue(SubmissionConflicts::declared($me, $foreign));
        $texts = SubmissionConflicts::hiddenTexts($me, [$row, $foreign]);
        $this->assertSame([null, SubmissionConflicts::DECLARED], [$texts[$row->id] ?? null, $texts[$foreign->id]]);
        $this->assertSame([$me->id], SubmissionConflicts::reviewerPool($row)->pluck('users.id')->all());
    }

    public function test_the_conflict_of_a_final_editor_touches_the_own_review_and_this_submission_only(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $me = User::factory()->withRoles(Role::FinalEditor, Role::Reviewer)->create();
        [$foreign, $row] = [$this->submission($this->mine), $this->submission($this->mine)];
        $review = SubmissionReview::factory()->create(['submission_id' => $row->id, 'reviewer_id' => User::factory()->withRoles(Role::Reviewer)->create()->id]);
        $decisions = app(FinalDecision::class);
        foreach ([$foreign, $row] as $one) {
            $decisions->declareConflict($one, $me);
        }
        $this->assertSame(SubmissionReview::OPEN, $review->fresh()->status);

        // Through the page: the sentence, too, looks at this submission only.
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => now()->unix()])
            ->delete('/admin/conference/mineconf/submissions/'.$row->id.'/editor-conflict')
            ->assertSessionHas('status', 'The final editor can decide again.');
        $this->assertFalse(SubmissionConflicts::declared($me, $row));
        $this->assertTrue(SubmissionConflicts::declared($me, $foreign));
    }

    public function test_the_time_limits_follow_the_decision_on_this_submission(): void
    {
        [$foreign, $row] = [$this->submission($this->mine, Submission::REJECTED), $this->submission($this->mine, Submission::REJECTED)];
        SubmissionDecision::factory()->result('reject')->create(['submission_id' => $foreign->id, 'sent_at' => now()]);
        SubmissionDecision::factory()->result('reject')->create(['submission_id' => $row->id, 'sent_at' => now()->subDays(91)]);
        $this->assertTrue(SubmissionRetention::isDue($row, CarbonImmutable::now()));
        $this->assertFalse(SubmissionRetention::isDue($foreign, CarbonImmutable::now()));

        [$foreign, $row] = [$this->submission($this->mine, Submission::REVISING), $this->submission($this->mine, Submission::REVISING)];
        SubmissionDecision::factory()->sent()->create(['submission_id' => $foreign->id, 'result' => SubmissionDecision::REVISE, 'revisions_due_on' => '2026-10-20']);
        SubmissionDecision::factory()->sent()->create(['submission_id' => $row->id, 'result' => SubmissionDecision::REVISE, 'revisions_due_on' => '2026-10-10']);
        $this->assertSame('2026-10-10', SubmissionRevision::dueOn($row)->format('Y-m-d'));
    }
}
