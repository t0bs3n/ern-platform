<?php

namespace Tests\Feature\Conference;

use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesRevisions;
use Tests\TestCase;

/**
 * R5-12: a revision that is long may meet an expired page (419) or the request limit (429). The text must not be lost; it is view data of
 * that one answer. Invented data only.
 */
class SubmissionRevisionExpiredTest extends TestCase
{
    use MakesRevisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    private function expiredPost(string $token, string $do, array $extra = [], array $headers = [])
    {
        $this->app->instance('env', 'staging');

        return $this->withSession(['_token' => 'token'])->post('/submissions/'.$token, ['do' => $do, '_token' => 'old-token'] + $extra, $headers);
    }

    public function test_a_419_from_the_site_keeps_the_text_with_a_fresh_token(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();

        foreach (['revision-preview', 'revision-submit', 'revision-edit'] as $do) {
            $page = $this->expiredPost($token, $do, $this->revisionFields(['sub_title' => 'My long expired title']))->assertStatus(419)
                ->assertSee('The page was open for a long time. Your text is still here: please send it again.')
                ->assertSee('My long expired title')->assertSee('The revised invented methods with the sponsors named.')
                ->assertSee('name="_token"', false)->assertSee('Preview the revision')->assertSee('You are revising '.$row->reference);
            $this->assertStringNotContainsString('old-token', $page->getContent());
            $this->assertStringNotContainsString($token, $page->getContent());
            $this->assertStringNotContainsString('name="sub_name"', $page->getContent());
        }
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_a_419_after_the_due_date_shows_the_closed_notice_with_the_text(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();
        $this->travelTo('2027-04-16 04:00:00');

        $this->expiredPost($token, 'revision-submit', $this->revisionFields(['sub_title' => 'My late title']))->assertStatus(419)
            ->assertSee('The date for the revision has passed.')->assertSee('My late title')->assertSee('Nothing was stored.');
        $this->assertSame($before, $row->fresh()->getAttributes());
    }

    public function test_a_419_from_another_site_or_for_another_state_is_plain(): void
    {
        [$row, $token] = $this->makeRevising();
        $this->expiredPost($token, 'revision-submit', $this->revisionFields(), ['Origin' => 'https://elsewhere.example.test'])->assertStatus(419)
            ->assertDontSee('Your text is still here')->assertDontSee('The revised invented title');

        foreach ([Submission::SUBMITTED, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED] as $status) {
            [, $other] = $this->makeRevising(status: $status, decisionDue: null);
            $this->expiredPost($other, 'revision-submit', $this->revisionFields())->assertStatus(419)->assertDontSee('Your text is still here')->assertDontSee('The revised invented title');
        }
        // A word that is not a revision word on a revising row is plain, too.
        $this->expiredPost($token, 'draft', $this->revisionFields())->assertStatus(419)->assertDontSee('Your text is still here');
        // An unknown token gives the 404 page.
        $this->expiredPost(str_repeat('q', 48), 'revision-submit')->assertNotFound()->assertSee('This link does not work anymore.');
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
    }

    public function test_a_429_keeps_the_text_and_leaves_the_row_alone(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();
        $net = ['REMOTE_ADDR' => '203.0.113.55'];
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables($net)->get('/submissions/'.$token)->assertOk();
        }

        $this->withServerVariables($net)->post('/submissions/'.$token, ['do' => 'revision-submit'] + $this->revisionFields(['sub_title' => 'My title at the limit']))
            ->assertStatus(429)->assertSee('Your text is still here.')->assertSee('My title at the limit')->assertSee('Preview the revision');
        $this->assertSame($before, $row->fresh()->getAttributes());

        // A post from another site, or for a word that is no revision word, is the plain 429.
        $this->withServerVariables($net)->post('/submissions/'.$token, ['do' => 'revision-submit'] + $this->revisionFields(), ['Origin' => 'https://elsewhere.example.test'])
            ->assertStatus(429)->assertDontSee('My title');
        $this->withServerVariables($net)->post('/submissions/'.$token, ['do' => 'draft'] + $this->revisionFields())->assertStatus(429)->assertDontSee('Your text is still here');
        Mail::assertNothingSent();
    }

    public function test_a_429_after_the_due_date_shows_the_closed_notice_with_the_text(): void
    {
        [, $token] = $this->makeRevising();
        $net = ['REMOTE_ADDR' => '203.0.113.56'];
        $this->travelTo('2027-04-16 04:00:00');
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables($net)->get('/submissions/'.$token);
        }

        $this->withServerVariables($net)->post('/submissions/'.$token, ['do' => 'revision-submit'] + $this->revisionFields(['sub_title' => 'My late limited title']))
            ->assertStatus(429)->assertSee('The date for the revision has passed.')->assertSee('My late limited title');
    }
}
