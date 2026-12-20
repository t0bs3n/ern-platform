<?php

namespace Tests\Feature\Conference;

use App\Mail\SubmissionDraftSaved;
use App\Mail\SubmissionReceived;
use App\Models\ContentLog;
use App\Models\Submission;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/**
 * R5-16: a draft on the member's page, with the same classes, locks and rules as through the private link. The clock stands at 1 March 2027,
 * 12:00 UTC; the deadline is 9 March 2027, 23:59 in New York. Invented data only.
 */
class MySubmissionDraftTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        Mail::fake();
    }

    private function record(): string
    {
        $file = config('ern.withdrawal_folder').'/submissions-2027-03.txt';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    public function test_save_the_draft_changes_the_text_only_and_sends_no_mail(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'Old invented title'], $member);
        $kept = $row->only(['email', 'author_name', 'user_id', 'token_hash', 'reference', 'status', 'conference_id']);
        $this->travelTo('2027-03-02 12:00:00');

        $this->postMine($member, $row, $this->draftFields(['sub_title' => 'New invented title']), 'draft')->assertOk()
            ->assertSee('Your draft is saved.')->assertSee('New invented title');

        $fresh = $row->fresh();
        $this->assertSame('New invented title', $fresh->title);
        $this->assertSame($kept, $fresh->only(array_keys($kept)));
        $this->assertSame('2027-03-02 12:00:00', $fresh->draft_saved_at->format('Y-m-d H:i:s'));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_a_posted_address_name_user_status_and_reference_are_ignored(): void
    {
        $member = $this->member();
        $stranger = $this->member();
        [$row] = $this->makeDraft([], $member);
        $kept = $row->only(['email', 'author_name', 'user_id', 'token_hash', 'reference', 'status', 'conference_id']);

        $this->postMine($member, $row, $this->draftFields() + [
            'sub_email' => 'evil@example.test', 'sub_name' => 'Evil Name', 'user_id' => $stranger->id, 'status' => 'accepted',
            'reference' => 'EXNEXT-999', 'token_hash' => str_repeat('a', 64), 'conference_id' => 99,
        ], 'draft')->assertOk();

        $this->assertSame($kept, $row->fresh()->only(array_keys($kept)));
    }

    public function test_the_preview_stores_nothing(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'Stored invented title'], $member);
        $before = $row->fresh()->getAttributes();

        $this->postMine($member, $row, $this->draftFields(['sub_title' => 'Only previewed title']), 'preview')->assertOk()
            ->assertSee('Only previewed title')->assertSee('Submit now');

        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_submit_gives_a_reference_keeps_the_private_link_and_sends_the_member_confirmation(): void
    {
        $member = $this->member();
        [$row, $token] = $this->makeDraft([], $member);
        $hash = $row->token_hash;

        $page = $this->postMine($member, $row, $this->draftFields(['sub_title' => 'A very distinct typed title']), 'submit')->assertOk()
            ->assertSee('Thank you, your abstract is submitted')->assertSee('Your submission page is in your member area.')
            ->assertDontSee('It holds the link to your submission page');
        $this->assertStringNotContainsString($token, $page->getContent());

        $fresh = $row->fresh();
        $this->assertSame(Submission::SUBMITTED, $fresh->status);
        $this->assertSame('EXNEXT-001', $fresh->reference);
        $this->assertSame($hash, $fresh->token_hash);
        Mail::assertSent(SubmissionReceived::class, 1);
        Mail::assertSent(SubmissionReceived::class, function (SubmissionReceived $mail) use ($member, $row, $token) {
            $this->assertTrue($mail->hasTo($row->email));
            $this->assertTrue($mail->memberPage);
            $this->assertSame(route('submissions.mine', $row->id), $mail->link);
            $this->assertSame('EXNEXT: your abstract EXNEXT-001 is submitted', $mail->envelope()->subject);
            $html = $mail->render();
            $this->assertStringContainsString('You find your submission in your member area. The link from your draft e-mail keeps working.', $html);
            $this->assertStringNotContainsString('Anyone with this link can see your submission', $html);
            foreach ([$token, $member->first_name, 'A very distinct typed title', 'An invented introduction.'] as $secret) {
                $this->assertStringNotContainsString($secret, $html);
            }

            return true;
        });
        // The old private link still opens the submission.
        $this->get('/submissions/'.$token)->assertOk()->assertSee('The Scientific Committee is reading your abstract.');
    }

    public function test_submit_with_an_invalid_form_is_refused_and_nothing_is_sent(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft([], $member);

        $this->postMine($member, $row, $this->draftFields(['sub_title' => '']), 'submit')->assertStatus(422);

        $this->assertSame(Submission::DRAFT, $row->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_after_the_deadline_the_page_is_closed_and_every_post_is_refused(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'Kept invented title'], $member);
        $before = $row->fresh()->getAttributes();
        $this->travelTo('2027-03-11 12:00:00');

        $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertOk()->assertSee('The deadline has passed. This draft was not submitted.');
        foreach (['draft', 'preview', 'submit', 'edit'] as $do) {
            $this->postMine($member, $row, $this->draftFields(['sub_title' => 'Late typed title']), $do)->assertOk()
                ->assertSee('The deadline has passed. This draft was not submitted.')->assertSee('Late typed title')->assertSee('Nothing was stored.');
        }
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_delete_takes_two_steps_and_writes_the_log_and_record_lines_of_r5_39(): void
    {
        $member = $this->member();
        [$row, $token] = $this->makeDraft(['title' => 'Secret invented title'], $member);
        $created = (int) $row->created_at->getTimestamp();

        $this->postMine($member, $row, [], 'delete')->assertOk()->assertSee('Delete this draft?');
        $this->assertNotNull(Submission::find($row->id));
        $this->assertSame(0, ContentLog::count());

        $this->postMine($member, $row, [], 'delete-now')->assertOk()->assertSee('The draft is deleted.');

        $this->assertNull(Submission::find($row->id));
        $line = ContentLog::query()->sole();
        $this->assertSame(['submission', 'deleted', null, $row->id], [$line->kind, $line->action, $line->actor_id, $line->item_id]);
        $this->assertSame(strtotime('2027-03-01 12:00:00 UTC').' submission '.$row->id.' '.$created." deleted\n", $this->record());
        $this->assertStringNotContainsString('Secret invented', json_encode(DB::table('content_log')->get()).$this->record());
        $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertNotFound();
        $this->get('/submissions/'.$token)->assertNotFound();
        Mail::assertNothingSent();
    }

    public function test_a_row_deleted_under_the_lock_gives_the_plain_404_for_every_word(): void
    {
        $member = $this->member();
        foreach (['draft', 'submit', 'delete-now'] as $do) {
            [$row] = $this->makeDraft([], $member);
            Event::listen(TransactionBeginning::class, function () use ($row) {
                DB::table('submissions')->where('id', $row->id)->delete();
            });

            $response = $this->postMine($member, $row, $this->draftFields(), $do)->assertNotFound();
            $this->assertStringNotContainsString('This link does not work anymore.', $response->getContent(), $do);
            Event::forget(TransactionBeginning::class);
        }
        Mail::assertNothingSent();
    }

    public function test_save_submit_and_delete_write_no_content_log_line_apart_from_the_delete(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft([], $member);

        $this->postMine($member, $row, $this->draftFields(), 'draft')->assertOk();
        $this->postMine($member, $row, $this->draftFields(), 'submit')->assertOk();

        $this->assertSame(0, ContentLog::count());
        Mail::assertNotSent(SubmissionDraftSaved::class);
    }
}
