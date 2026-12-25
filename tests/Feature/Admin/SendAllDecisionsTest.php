<?php

namespace Tests\Feature\Admin;

use App\Conference\DecisionSender;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R5-11: "Send all saved decisions": the confirmation page and the marking. The job that sends is in SendDecisionsCommandTest. */
class SendAllDecisionsTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
    }

    private function confirm(?User $by = null): string
    {
        return $this->actingAs($by ?? $this->editor)->get($this->sendAllUrl())->assertOk()->getContent();
    }

    public function test_the_confirmation_page_counts_only_saved_unsent_decisions_it_may_send(): void
    {
        $this->saved('accept');
        $this->saved('reject', $this->another('b@example.org'));
        // Not counted: already waiting, already sent, a draft, another conference, the person's own, and a row of the wrong round.
        $this->saved('accept', $this->another('c@example.org'), ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);
        $done = $this->another('d@example.org');
        $done->forceFill(['status' => Submission::ACCEPTED])->save();
        SubmissionDecision::factory()->sent()->create(['submission_id' => $done->id]);
        $own = Submission::factory()->forUser($this->editor)->create(['conference_id' => $this->conference->id]);
        $this->saved('accept', $own);
        $other = Submission::factory()->create();
        $this->saved('accept', $other);
        $wrong = $this->another('e@example.org');
        $wrong->forceFill(['status' => Submission::REVISING])->save();
        $this->saved('revise', $wrong);

        $html = $this->confirm();

        $this->assertStringContainsString('<h2 class="x-card-h" style="margin:0">Send all saved decisions</h2>', $html);
        $this->assertStringContainsString('2 saved and not sent.', $html);
        $this->assertStringContainsString('Each corresponding author gets an e-mail with the decision and a new private link. The e-mails go out in small batches over the next minutes. A sent decision cannot be changed.', $html);
        $this->assertStringContainsString('Cancel', $html);
        $this->assertStringNotContainsString('cannot be sent until', $html);
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(1, SubmissionDecision::whereNotNull('send_requested_at')->count());
    }

    public function test_getting_the_page_changes_nothing(): void
    {
        $row = $this->saved('accept');

        $this->confirm();

        $this->assertNull($row->fresh()->send_requested_at);
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
    }

    public function test_the_count_of_decisions_that_wait_for_the_date(): void
    {
        $this->conference->forceFill(['revisions_due_on' => '2028-11-30'])->save();
        $this->saved('revise');
        $this->saved('accept', $this->another());

        $html = $this->confirm();

        $this->assertStringContainsString('2 saved and not sent.', $html);
        $this->assertStringContainsString('1 of them cannot be sent until the date for revised abstracts is today or later.', $html);
    }

    public function test_zero_says_so_and_has_no_button(): void
    {
        $html = $this->confirm();

        $this->assertStringContainsString('There is no saved decision waiting to be sent.', $html);
        $this->assertStringNotContainsString('<button class="btn btn-primary x-btn-sm" type="submit">Send all saved decisions', $html);
        $this->assertStringNotContainsString('0 saved and not sent', $html);
    }

    public function test_switched_off_says_so_and_has_no_button_and_marks_nothing(): void
    {
        config(['mail.default' => 'log']);
        $row = $this->saved('accept');

        $html = $this->confirm();
        $this->assertStringContainsString('Sending is switched off: the mail settings are not complete.', $html);
        $this->assertStringNotContainsString('Cancel', $html);

        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertRedirect('/admin/conference/ernc28/submissions')
            ->assertSessionHas('status', 'Sending is switched off: the mail settings are not complete.');
        $this->assertNull($row->fresh()->send_requested_at);
    }

    public function test_the_press_marks_with_time_and_person_and_sends_nothing(): void
    {
        $one = $this->saved('accept');
        $two = $this->saved('reject', $this->another('b@example.org'));

        $this->actingAs($this->admin)->post($this->sendAllUrl())->assertRedirect('/admin/conference/ernc28/submissions')
            ->assertSessionHas('status', 'Sending 2 decisions. This takes a few minutes. This page shows how far it has got.');

        foreach ([$one, $two] as $row) {
            $fresh = $row->fresh();
            $this->assertSame('2028-12-01 12:00:00', $fresh->send_requested_at->format('Y-m-d H:i:s'));
            $this->assertSame($this->admin->id, $fresh->send_requested_by);
            $this->assertNull($fresh->sent_at);
            $this->assertSame(0, $fresh->send_failures);
        }
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
        $this->assertSame(Submission::SUBMITTED, $this->submission->fresh()->status);
    }

    public function test_one_decision_is_said_in_the_singular(): void
    {
        $this->saved('accept');

        $this->actingAs($this->editor)->post($this->sendAllUrl())
            ->assertSessionHas('status', 'Sending 1 decision. This takes a few minutes. This page shows how far it has got.');
    }

    public function test_nothing_to_mark_says_so(): void
    {
        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHas('status', 'There is no saved decision waiting to be sent.');
    }

    public function test_own_and_conflict_rows_are_never_counted_or_marked_for_the_final_editor(): void
    {
        $own = Submission::factory()->forUser($this->editor)->create(['conference_id' => $this->conference->id]);
        $ownRow = $this->saved('accept', $own);
        $conflict = $this->another('b@example.org');
        $conflict->forceFill(['editor_conflict' => true])->save();
        $conflictRow = $this->saved('accept', $conflict);
        $normal = $this->saved('accept');

        $html = $this->confirm();
        $this->assertStringContainsString('1 saved and not sent.', $html);
        $this->assertStringNotContainsString($own->reference, $html);

        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHas('status', 'Sending 1 decision. This takes a few minutes. This page shows how far it has got.');
        $this->assertNull($ownRow->fresh()->send_requested_at);
        $this->assertNull($conflictRow->fresh()->send_requested_at);
        $this->assertNotNull($normal->fresh()->send_requested_at);
    }

    public function test_an_admin_without_the_role_marks_conflict_rows_but_never_their_own(): void
    {
        $conflict = $this->another('b@example.org');
        $conflict->forceFill(['editor_conflict' => true])->save();
        $conflictRow = $this->saved('accept', $conflict);
        $ownRow = $this->saved('accept', Submission::factory()->forUser($this->admin)->create(['conference_id' => $this->conference->id]));
        $both = User::factory()->withRoles(Role::Admin, Role::FinalEditor)->create();

        $this->assertStringContainsString('1 saved and not sent.', $this->confirm($this->admin));
        // An admin who also holds the final editor role does not decide a declared conflict: for them only the admin's submission counts.
        $this->actingAs($both)->post($this->sendAllUrl());
        $this->assertNull($conflictRow->fresh()->send_requested_at);
        $this->assertNotNull($ownRow->fresh()->send_requested_at);
        $ownRow->forceFill(['send_requested_at' => null, 'send_requested_by' => null])->save();

        $this->actingAs($this->admin)->post($this->sendAllUrl());
        $this->assertNotNull($conflictRow->fresh()->send_requested_at);
        $this->assertNull($ownRow->fresh()->send_requested_at);
    }

    public function test_a_second_press_keeps_waiting_rows_and_marks_a_listed_row_again(): void
    {
        $waiting = $this->saved('accept', null, ['send_requested_at' => '2028-12-01 11:00:00', 'send_requested_by' => $this->admin->id, 'send_failures' => 1]);
        $listed = $this->saved('accept', $this->another('b@example.org'), ['send_failures' => 3]);

        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHas('status', 'Sending 1 decision. This takes a few minutes. This page shows how far it has got.');

        $waiting = $waiting->fresh();
        $this->assertSame('2028-12-01 11:00:00', $waiting->send_requested_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->admin->id, $waiting->send_requested_by);
        $this->assertSame(1, $waiting->send_failures);
        $listed = $listed->fresh();
        $this->assertSame('2028-12-01 12:00:00', $listed->send_requested_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->editor->id, $listed->send_requested_by);
        $this->assertSame(0, $listed->send_failures);
    }

    public function test_a_sent_row_is_never_marked_and_a_draft_or_other_conference_is_left_alone(): void
    {
        $sent = SubmissionDecision::factory()->sent()->create(['submission_id' => $this->submission->id, 'result' => 'accept']);
        $this->submission->forceFill(['status' => Submission::ACCEPTED])->save();
        $draft = Submission::factory()->draft()->create(['conference_id' => $this->conference->id]);
        $other = $this->saved('accept', $draft);

        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHas('status', 'There is no saved decision waiting to be sent.');

        $this->assertNull($sent->fresh()->send_requested_at);
        $this->assertNull($other->fresh()->send_requested_at);
    }

    public function test_the_marking_is_in_the_conference_of_the_address(): void
    {
        $second = Conference::factory()->upcoming()->create(['slug' => 'ernc29', 'name' => 'ERNC29', 'submissions_on_platform' => true]);
        $elsewhere = $this->saved('accept', Submission::factory()->create(['conference_id' => $second->id]));
        $here = $this->saved('accept');

        $this->actingAs($this->editor)->post($this->sendAllUrl())->assertSessionHas('status', 'Sending 1 decision. This takes a few minutes. This page shows how far it has got.');

        $this->assertNotNull($here->fresh()->send_requested_at);
        $this->assertNull($elsewhere->fresh()->send_requested_at);
    }

    /** R1-86: during a pause the answer says so, and one confirmed "Send to the author" ends the pause. */
    public function test_send_all_during_a_pause_says_so_and_a_confirmed_one_ends_it(): void
    {
        $this->finished();
        $this->saved('accept');
        $other = $this->another();
        $this->saved('accept', $other);
        SystemValue::put(SystemValue::DECISIONS_UNCONFIRMED_AT, now()->toIso8601String());
        SystemValue::put(SystemValue::DECISIONS_WAIT_UNTIL, now()->addHour()->toIso8601String());

        $this->actingAs($this->editor)->post($this->sendAllUrl())
            ->assertSessionHas('status', 'Saved for sending: 2 decisions. Sending is paused, because the mail server did not confirm the last e-mails. It tries again within an hour.');
        Artisan::call('ern:send-decisions');
        $this->assertCount(0, $this->transport->messages);

        $this->actingAs($this->editor)->post($this->sendUrl($other), $this->seen($other))->assertSessionHas('status', 'Sent to the corresponding author.');
        $this->assertFalse(DecisionSender::isPaused());
        Artisan::call('ern:send-decisions');
        $this->assertCount(2, $this->transport->messages);
    }
}
