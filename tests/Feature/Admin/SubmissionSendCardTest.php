<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R5-11: the card "Send decisions", the column "Sent to author" and the history on the page. Time is pinned. */
class SubmissionSendCardTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
    }

    private function list(?User $by = null): string
    {
        return $this->actingAs($by ?? $this->editor)->get('/admin/conference/ernc28/submissions')->assertOk()->getContent();
    }

    /** A card is the text between its heading and the end of its box. */
    private function card(string $html): string
    {
        $this->assertSame(1, preg_match('~<h3 class="x-h4" style="margin:0">Send decisions</h3>.*?Send all saved decisions</a>~s', $html, $found));

        return $found[0];
    }

    public function test_the_card_counts_saved_and_not_sent_with_the_decision_day(): void
    {
        $this->conference->forceFill(['decisions_on' => '2029-03-15'])->save();
        $this->saved('accept');
        $this->saved('reject', $this->another('b@example.org'));

        $card = $this->card($this->list());

        $this->assertStringContainsString('2 saved and not sent. Sends every saved decision in one go, for example on 15 March 2029.', $card);
        $this->assertStringContainsString('href="http://localhost:8000/admin/conference/ernc28/submissions/send-all"', $card);
        $this->assertStringNotContainsString('Sending:', $card);
        $this->assertStringNotContainsString('Could not be sent', $card);
    }

    public function test_without_a_decision_day_the_sentence_has_no_example(): void
    {
        $this->conference->forceFill(['decisions_on' => null])->save();

        $card = $this->card($this->list());

        $this->assertStringContainsString('0 saved and not sent. Sends every saved decision in one go.', $card);
        $this->assertStringNotContainsString('for example', $card);
    }

    public function test_the_card_shows_how_far_sending_has_got(): void
    {
        // An older, finished sending is not counted; the three marked after the oldest waiting mark are.
        $old = $this->another('old@example.org');
        $old->forceFill(['status' => Submission::ACCEPTED])->save();
        SubmissionDecision::factory()->sent()->create(['submission_id' => $old->id, 'send_requested_at' => '2028-11-01 10:00:00']);
        $done = $this->another('done@example.org');
        $done->forceFill(['status' => Submission::ACCEPTED])->save();
        SubmissionDecision::factory()->sent()->create(['submission_id' => $done->id, 'send_requested_at' => '2028-12-01 11:00:00']);
        $this->saved('accept', null, ['send_requested_at' => '2028-12-01 11:00:00']);
        $this->saved('accept', $this->another('c@example.org'), ['send_requested_at' => '2028-12-01 11:00:01']);

        $card = $this->card($this->list());

        $this->assertStringContainsString('Sending: 1 of 3', $card);
        $this->assertStringContainsString('0 saved and not sent.', $card);
    }

    public function test_listed_references_and_the_hint(): void
    {
        $one = $this->saved('accept', null, ['send_failures' => 3]);
        $two = $this->saved('accept', $this->another('b@example.org'), ['send_failures' => 3]);
        $this->saved('accept', $this->another('c@example.org'), ['send_failures' => 1]);

        $card = $this->card($this->list());

        $this->assertStringContainsString('Could not be sent: '.$this->submission->reference.', '.$two->submission->reference, $card);
        $this->assertStringContainsString('Send each one from its page, or press Send all saved decisions again.', $card);
        $this->assertStringContainsString('3 saved and not sent.', $card);
        $this->assertNotNull($one);
    }

    /** R1-90: whoever sends it again has read that the author may have it already. */
    public function test_a_decision_that_may_have_arrived_has_its_own_line_and_a_warning_on_its_page(): void
    {
        $this->saved('accept', null, ['send_failures' => 10]);
        $this->saved('accept', $this->another('b@example.org'), ['send_failures' => 3]);
        $reference = $this->submission->reference;

        $card = $this->card($this->list());
        $this->assertStringContainsString('1 saved and not sent.', $card);
        $this->assertStringContainsString('Being sent, or not confirmed by the mail server: '.$reference, $card);
        $this->assertStringNotContainsString('Could not be sent: '.$reference, $card);

        $this->actingAs($this->editor)->get($this->sendAllUrl())->assertOk()->assertSee('1 saved and not sent.')
            ->assertSee('1 not counted here, because the author may have the e-mail already.');

        $page = $this->get($this->base())->assertOk()->assertSee('The author may have it already.')->assertDontSee('saved, not sent yet')->getContent();
        $this->assertSame(2, substr_count($page, '<input type="hidden" name="knows" value="10">'));
        $this->get('/admin/conference/ernc28/submissions/'.SubmissionDecision::query()->latest('id')->value('submission_id'))
            ->assertOk()->assertDontSee('The author may have it already.')->assertDontSee('name="knows"', false);
    }

    public function test_the_card_never_counts_or_names_the_viewers_own_submission(): void
    {
        $own = Submission::factory()->forUser($this->editor)->create(['conference_id' => $this->conference->id]);
        $this->saved('accept', $own, ['send_failures' => 3]);
        // A second own row that is waiting: "Sending:" would show if it were counted.
        $ownWaiting = Submission::factory()->forUser($this->editor)->create(['conference_id' => $this->conference->id]);
        $this->saved('accept', $ownWaiting, ['send_requested_at' => now(), 'send_requested_by' => $this->admin->id]);

        $card = $this->card($this->list());

        $this->assertStringContainsString('0 saved and not sent.', $card);
        $this->assertStringNotContainsString('Could not be sent', $card);
        $this->assertStringNotContainsString('Sending:', $card);
        $this->assertStringContainsString('Sending: 0 of 1', $this->card($this->list($this->admin)));
    }

    public function test_conflict_rows_are_not_counted_or_named_for_the_final_editor_but_are_for_an_admin(): void
    {
        $waiting = $this->another('w@example.org');
        $waiting->forceFill(['editor_conflict' => true])->save();
        $this->saved('accept', $waiting, ['send_requested_at' => now(), 'send_requested_by' => $this->admin->id]);
        $listed = $this->another('l@example.org');
        $listed->forceFill(['editor_conflict' => true])->save();
        $this->saved('accept', $listed, ['send_failures' => 3]);

        $editorCard = $this->card($this->list());
        $this->assertStringContainsString('0 saved and not sent.', $editorCard);
        $this->assertStringNotContainsString('Sending:', $editorCard);
        $this->assertStringNotContainsString('Could not be sent', $editorCard);
        $this->assertStringNotContainsString($listed->reference, $editorCard);

        $adminCard = $this->card($this->list($this->admin));
        $this->assertStringContainsString('1 saved and not sent.', $adminCard);
        $this->assertStringContainsString('Sending: 0 of 1', $adminCard);
        $this->assertStringContainsString('Could not be sent: '.$listed->reference, $adminCard);
    }

    public function test_the_column_shows_the_date_in_the_conference_zone_or_not_sent(): void
    {
        $sent = $this->another('sent@example.org');
        $sent->forceFill(['status' => Submission::ACCEPTED])->save();
        // 23:30 UTC on 1 December is 2 December in Berlin.
        SubmissionDecision::factory()->create(['submission_id' => $sent->id, 'sent_at' => '2028-12-01 23:30:00']);
        $this->saved('accept');

        $html = $this->list();

        $this->assertSame(1, preg_match('~<tr>\s*<td>'.$sent->reference.'</td>.*?</tr>~s', $html, $row));
        $this->assertStringContainsString('<td>2 December 2028</td>', $row[0]);
        $this->assertSame(1, preg_match('~<tr>\s*<td>'.$this->submission->reference.'</td>.*?</tr>~s', $html, $other));
        $this->assertStringContainsString('<td class="x-muted">Not sent</td>', $other[0]);
    }

    public function test_the_history_lists_each_sent_decision_with_its_date(): void
    {
        $this->finished();
        $this->saved('reject');
        $this->assertStringNotContainsString('sent to the corresponding author', $this->page());

        $this->actingAs($this->editor)->post($this->sendUrl(), ['decision' => SubmissionDecision::query()->latest('id')->value('id')])->assertSessionHasNoErrors();

        $html = $this->page();
        $this->assertStringContainsString('1 December 2028: “Rejection” sent to the corresponding author', $html);
        $this->assertSame(1, substr_count($html, 'sent to the corresponding author'));
    }

    public function test_the_team_without_the_role_sees_no_card_and_the_roles_see_the_column(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        foreach ([$this->editor, $this->admin] as $user) {
            $this->assertStringContainsString('Send decisions', $this->list($user));
        }
        $this->assertStringNotContainsString('Send decisions', $this->list($team));
        $this->assertStringContainsString('Sent to author', $this->list($team));
    }

    public function test_the_query_count_stays_bounded(): void
    {
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->list();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };
        // One row of each kind first (waiting and listed), so that the same queries run before and after.
        $this->saved('accept', null, ['send_requested_at' => now(), 'send_failures' => 0]);
        $this->saved('accept', $this->another('listed@example.org'), ['send_failures' => 3]);
        $count();
        $one = $count();
        for ($i = 0; $i < 8; $i++) {
            $row = $this->another('many'.$i.'@example.org');
            $this->saved($i % 2 === 0 ? 'accept' : 'reject', $row, $i % 3 === 0 ? ['send_requested_at' => now()] : ['send_failures' => 3]);
        }

        $this->assertSame($one, $count());
    }
}
