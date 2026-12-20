<?php

namespace Tests\Feature\Conference;

use App\Mail\RevisionReceived;
use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/** R5-16: a revision on the member's page, through SubmissionRevision as on the private link. The clock stands at 1 April 2027; revisions are due on 15 April. Invented data only. */
class MySubmissionRevisionTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    public function test_the_revise_button_shows_only_while_the_date_is_open_and_the_closed_sentence_after(): void
    {
        $member = $this->member();
        [$row] = $this->makeRevising(user: $member);

        $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertOk()->assertSee('Revise the abstract')->assertSee('The revised abstract is due on 15 April 2027.');
        $this->postMine($member, $row, [], 'revise')->assertOk()->assertSee('You are revising '.$row->reference)->assertSee('Preview the revision');

        $this->travelTo('2027-04-16 12:00:00');
        $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertOk()->assertDontSee('Revise the abstract')
            ->assertSee('The date for the revision has passed.');
        $this->postMine($member, $row, $this->revisionFields(), 'revision-submit')->assertOk()->assertSee('The date for the revision has passed.');
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_the_revision_stores_the_first_version_and_sends_one_confirmation(): void
    {
        $member = $this->member();
        [$row] = $this->makeRevising(user: $member);
        $firstTitle = $row->title;

        $this->postMine($member, $row, $this->revisionFields(), 'revision-preview')->assertOk()->assertSee('The revised invented title');
        $this->assertSame(Submission::REVISING, $row->fresh()->status);

        $this->postMine($member, $row, $this->revisionFields(), 'revision-submit')->assertOk()
            ->assertSee('Thank you, your revision is received')->assertSee('Your submission page is in your member area.')
            ->assertDontSee('keeps the same link');

        $fresh = $row->fresh();
        $this->assertSame(Submission::REVISED, $fresh->status);
        $this->assertSame('The revised invented title', $fresh->title);
        $this->assertSame($firstTitle, $fresh->firstVersion()['title'] ?? null, 'The first title was kept as the first version.');
        Mail::assertSent(RevisionReceived::class, 1);
        $this->assertTrue(Mail::sent(RevisionReceived::class)->first()->hasTo($row->email));

        // A second click gets the card again and no second e-mail.
        $this->postMine($member, $row, $this->revisionFields(), 'revision-submit')->assertOk()->assertSee('Thank you, your revision is received');
        Mail::assertSent(RevisionReceived::class, 1);
    }

    public function test_the_name_and_the_address_of_a_revision_stay_the_stored_ones(): void
    {
        $member = $this->member();
        [$row] = $this->makeRevising(user: $member);
        $kept = $this->untouched($row);

        $this->postMine($member, $row, $this->revisionFields() + ['sub_name' => 'Evil Name', 'sub_email' => 'evil@example.test'], 'revision-submit')->assertOk();

        $this->assertSame(Submission::REVISED, $row->fresh()->status);
        $this->assertSame($kept, $this->untouched($row));
        $this->assertSame($member->email, $row->fresh()->email);
    }
}
