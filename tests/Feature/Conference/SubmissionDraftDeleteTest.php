<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionDraft;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/**
 * R5-39: "Delete this draft" on the page behind the private link. The clock stands at 1 March 2027, 12:00 UTC; the deadline is
 * 9 March 2027, 23:59 in New York. Invented data only.
 */
class SubmissionDraftDeleteTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    private function path(string $token): string
    {
        return '/submissions/'.$token;
    }

    private function record(): string
    {
        $file = config('ern.withdrawal_folder').'/submissions-2027-03.txt';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    private function ask(string $token, array $extra = [])
    {
        return $this->act($token, $extra, 'delete');
    }

    private function confirm(string $token, array $extra = [])
    {
        return $this->act($token, $extra, 'delete-now');
    }

    // The page and the confirmation step

    public function test_the_draft_page_has_the_link_and_the_link_deletes_nothing(): void
    {
        [$row, $token] = $this->makeDraft();

        $this->get($this->path($token))->assertOk()->assertSee('name="do" value="delete"', false)->assertSee('Delete this draft');
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
        $this->assertSame(1, substr_count($this->get($this->path($token))->getContent(), '<h1'));
    }

    public function test_the_confirmation_step_has_the_text_and_the_buttons_and_changes_nothing(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft(['title' => 'Stored invented title']);
        $before = DB::table('submissions')->get()->toJson();

        $html = $this->ask($token, ['sub_title' => 'Typed but not saved <b>'])->assertOk()
            ->assertSee('Delete this draft?')->assertSee('Its text is removed. This cannot be undone.')
            ->assertSee('name="do" value="delete-now"', false)->assertSee('name="do" value="edit"', false)->assertSee('Cancel')
            ->getContent();
        // The typed text travels back, escaped, so that "Cancel" keeps it; the token is not in the page and the form has no action.
        $this->assertStringContainsString('value="Typed but not saved &lt;b&gt;"', $html);
        $this->assertStringNotContainsString($token, $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction=/', $html);
        $this->assertStringNotContainsString('wren@example.test', $html);
        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        $this->assertSame(0, ContentLog::count());
        Mail::assertNothingSent();
    }

    public function test_cancel_shows_the_form_again_with_every_typed_value_and_deletes_nothing(): void
    {
        [$row, $token] = $this->makeDraft();
        $typed = $this->valid(['sub_title' => 'Kept invented title', 'sub_days' => ['2027-11-09', '2027-11-10']]);
        unset($typed['sub_email'], $typed['sub_name']);

        $html = $this->ask($token, $typed)->assertOk()->getContent();
        // Take the hidden inputs out of the confirmation page itself and post them back with "Cancel".
        preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)">/', $html, $found, PREG_SET_ORDER);
        $back = [];
        foreach ($found as [, $name, $value]) {
            if ($name === '_token') {
                continue;
            }
            $value = html_entity_decode($value, ENT_QUOTES);
            if (str_ends_with($name, '[]')) {
                $back[substr($name, 0, -2)][] = $value;
            } else {
                $back[$name] = $value;
            }
        }
        foreach (['sub_title', 'sub_s0', 'sub_s3', 'sub_s5', 'sub_keywords', 'sub_references', 'sub_coauthors', 'sub_registration', 'sub_agreed'] as $name) {
            $this->assertArrayHasKey($name, $back, $name);
        }
        $this->assertSame(['2027-11-09', '2027-11-10'], $back['sub_days']);

        $page = $this->act($token, $back, 'edit')->assertOk()->assertSee('Save the draft')->assertSee('Kept invented title');
        foreach (['sub_s0', 'sub_s3', 'sub_s5', 'sub_keywords'] as $name) {
            $page->assertSee(e($typed[$name]), false);
        }
        $page->assertSee('An invented introduction.')->assertSee('An invented conclusion.');
        $this->assertMatchesRegularExpression('/name="sub_days\[\]"[^>]*value="2027-11-09"[^>]*checked|value="2027-11-09"[^>]*checked/', $page->getContent());
        $this->assertMatchesRegularExpression('/value="2027-11-10"[^>]*checked/', $page->getContent());
        $this->assertMatchesRegularExpression('/name="sub_registration"[^>]*checked/', $page->getContent());
        $this->assertMatchesRegularExpression('/name="sub_agreed"[^>]*checked/', $page->getContent());
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
    }

    // The delete

    public function test_a_draft_is_deleted_and_the_plain_page_is_shown(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();

        $page = $this->confirm($token)->assertOk()->assertSee('The draft is deleted.')->assertHeader('Cache-Control', 'no-store, private');
        $html = $page->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        preg_match('/<main\b.*?<\/main>/s', $html, $main);
        $this->assertNotEmpty($main);
        $this->assertDoesNotMatchRegularExpression('/<(a|form|button)\b/', $main[0]);
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringNotContainsString('/submissions/', $html);
        $this->assertStringNotContainsString('Save the draft', $html);
        $this->assertDatabaseMissing('submissions', ['id' => $row->id]);
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_the_link_of_a_deleted_draft_and_a_second_post_show_the_404_page(): void
    {
        [, $token] = $this->makeDraft();
        $unknown = $this->get($this->path(str_repeat('z', 48)));
        $this->confirm($token)->assertOk();

        $this->get($this->path($token))->assertNotFound()->assertSee('This link does not work anymore.');
        $this->confirm($token)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->ask($token)->assertNotFound();
        $this->assertSame(1, ContentLog::count());
        $unknown->assertNotFound();
    }

    public function test_a_draft_can_be_deleted_after_the_deadline_too(): void
    {
        [$row, $token] = $this->makeDraft();
        $this->travelTo('2027-03-11 12:00:00');

        $this->get($this->path($token))->assertOk()->assertSee('The deadline has passed. This draft was not submitted.')->assertSee('name="do" value="delete"', false);
        $this->ask($token)->assertOk()->assertSee('Delete this draft?');
        $this->confirm($token)->assertOk()->assertSee('The draft is deleted.');
        $this->assertDatabaseMissing('submissions', ['id' => $row->id]);
    }

    public function test_a_member_draft_is_deleted_whoever_is_signed_in_and_the_account_stays(): void
    {
        $member = User::factory()->create();
        [$row, $token] = $this->makeDraft([], $member);

        $this->confirm($token)->assertOk()->assertSee('The draft is deleted.');
        $this->assertDatabaseMissing('submissions', ['id' => $row->id]);
        $this->assertDatabaseHas('users', ['id' => $member->id]);

        [$other, $token2] = $this->makeDraft();
        $this->act($token2, [], 'delete-now', $member)->assertOk()->assertSee('The draft is deleted.');
        $this->assertDatabaseMissing('submissions', ['id' => $other->id]);
    }

    public function test_the_log_line_holds_the_id_only_and_no_actor(): void
    {
        [$row, $token] = $this->makeDraft(['title' => 'Secret invented title']);
        $this->confirm($token)->assertOk();

        $line = ContentLog::query()->sole();
        $this->assertSame('submission', $line->kind);
        $this->assertSame('deleted', $line->action);
        $this->assertNull($line->actor_id);
        $this->assertSame($row->id, $line->item_id);
        $all = json_encode([DB::table('content_log')->get(), $this->logged]);
        foreach (['Secret invented', 'wren@example.test', 'Wren', $token, $row->token_hash] as $word) {
            $this->assertStringNotContainsString((string) $word, (string) $all);
        }
    }

    public function test_the_record_line_for_a_restore_is_written_with_id_and_time_only(): void
    {
        [$row, $token] = $this->makeDraft(['title' => 'Secret invented title']);
        $created = (int) $row->created_at->getTimestamp();

        $this->confirm($token)->assertOk();

        $this->assertSame(strtotime('2027-03-01 12:00:00 UTC').' submission '.$row->id.' '.$created." deleted\n", $this->record());
        foreach (['Secret', 'wren', 'Wren', 'EXNEXT', $token] as $word) {
            $this->assertStringNotContainsString($word, $this->record());
        }
    }

    public function test_the_record_is_written_after_the_commit_and_nothing_is_written_when_the_delete_is_refused(): void
    {
        [$row, $token] = $this->makeDraft();
        $atCommit = null;
        Event::listen(TransactionCommitted::class, function () use (&$atCommit) {
            $atCommit ??= $this->record();
        });
        $this->assertSame('', $this->record());
        $this->confirm($token)->assertOk();
        $this->assertSame('', $atCommit, 'The record line must not exist when the delete commits.');
        $this->assertStringContainsString(' submission '.$row->id.' ', $this->record(), 'The record line is written after the commit.');

        $submitted = Submission::factory()->create(['conference_id' => $this->conference->id, 'token_hash' => hash('sha256', 'p'.str_repeat('s', 47))]);
        $before = $this->record();
        $this->confirm('p'.str_repeat('s', 47))->assertOk();
        $this->assertSame($before, $this->record());
        $this->assertDatabaseHas('submissions', ['id' => $submitted->id]);
    }

    public function test_a_failed_record_still_deletes_and_logs_the_class_only(): void
    {
        $file = sys_get_temp_dir().'/ern-not-a-folder-'.bin2hex(random_bytes(4));
        file_put_contents($file, 'x');
        config(['ern.withdrawal_folder' => $file]);
        [$row, $token] = $this->makeDraft();

        $this->confirm($token)->assertOk()->assertSee('The draft is deleted.');
        unlink($file);

        $this->assertDatabaseMissing('submissions', ['id' => $row->id]);
        $warnings = array_values(array_filter($this->logged, fn (array $l) => $l[1] === 'A deleted submission could not be recorded.'));
        $this->assertCount(1, $warnings);
        $this->assertSame(['error'], array_keys($warnings[0][2]));
    }

    public function test_the_reference_number_is_not_given_again(): void
    {
        $this->conference->forceFill(['submissions_next_number' => 7])->save();
        [, $token] = $this->makeDraft();
        $this->confirm($token)->assertOk();

        $this->assertSame(7, (int) $this->conference->fresh()->submissions_next_number);
    }

    public function test_the_first_query_of_the_transaction_is_the_lock_on_the_submission_row(): void
    {
        [, $token] = $this->makeDraft();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        Event::listen(TransactionBeginning::class, function () use (&$queries) {
            $queries[] = 'BEGIN';
        });
        $this->confirm($token)->assertOk();

        $begin = array_search('BEGIN', $queries, true);
        $this->assertNotFalse($begin);
        $this->assertStringContainsString('from `submissions`', str_replace('"', '`', $queries[$begin + 1] ?? ''));
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $queries[$begin + 1] ?? '');
        }
    }

    // Refusals

    public function test_every_status_that_is_not_a_draft_stays_and_answers_as_before(): void
    {
        Mail::fake();
        foreach ([Submission::SUBMITTED, Submission::REVISING, Submission::REVISED, Submission::ACCEPTED, Submission::REJECTED] as $i => $status) {
            $token = $i.str_repeat('q', 47);
            $row = Submission::factory()->create(['conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token), 'status' => $status, 'title' => 'Stays '.$status]);
            SubmissionReview::factory()->create(['submission_id' => $row->id, 'reviewer_id' => User::factory()->create()->id]);
            $before = DB::table('submissions')->where('id', $row->id)->get()->toJson();

            foreach (['delete', 'delete-now'] as $do) {
                $notice = $status === Submission::REVISED ? 'Your revision was received already. Nothing was changed.' : 'This abstract was submitted already. The changes were not saved.';
                $this->act($token, [], $do)->assertOk()->assertSee($notice)
                    ->assertDontSee('The draft is deleted.')->assertDontSee('Delete this draft?');
            }
            $this->assertSame($before, DB::table('submissions')->where('id', $row->id)->get()->toJson(), $status);
            $this->assertSame(1, SubmissionReview::where('submission_id', $row->id)->count());
        }
        $this->assertSame(0, ContentLog::count());
        $this->assertSame('', $this->record());
        Mail::assertNothingSent();
    }

    public function test_a_decision_and_the_page_of_a_submitted_abstract_are_not_touched(): void
    {
        $token = 'd'.str_repeat('q', 47);
        $row = Submission::factory()->create(['conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token)]);
        SubmissionDecision::factory()->create(['submission_id' => $row->id]);

        $this->confirm($token)->assertOk();
        $this->assertSame(1, SubmissionDecision::where('submission_id', $row->id)->count());
        $this->get($this->path($token))->assertOk()->assertDontSee('Delete this draft');
    }

    public function test_a_row_that_was_submitted_after_the_page_was_shown_stays(): void
    {
        [$row, $token] = $this->makeDraft();
        // The page was shown while it was a draft; the status changes before the click on the second step.
        $this->get($this->path($token))->assertOk();
        $row->forceFill(['status' => Submission::SUBMITTED, 'reference' => 'EXNEXT-001', 'submitted_at' => now()])->save();

        $this->confirm($token)->assertOk()->assertSee('This abstract was submitted already.');
        $this->assertDatabaseHas('submissions', ['id' => $row->id, 'status' => 'submitted']);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_status_is_checked_again_under_the_lock(): void
    {
        [$row, $token] = $this->makeDraft();
        $stale = Submission::query()->find($row->id);
        $this->assertTrue($stale->isDraft());
        DB::table('submissions')->where('id', $row->id)->update(['status' => 'submitted']);

        $this->assertSame('submitted', SubmissionDraft::delete($stale)['result']);
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
        DB::table('submissions')->where('id', $row->id)->delete();
        $this->assertSame('gone', SubmissionDraft::delete($stale)['result']);
    }

    public function test_unknown_wrong_shape_and_renewed_tokens_give_the_404_pages_and_delete_nothing(): void
    {
        [$row, $token] = $this->makeDraft();
        $this->confirm(str_repeat('u', 48))->assertNotFound()->assertSee('This link does not work anymore.');
        $this->ask(str_repeat('u', 48))->assertNotFound()->assertSee('This link does not work anymore.');
        $this->post('/submissions/'.str_repeat('u', 47), ['do' => 'delete-now'])->assertNotFound()->assertDontSee('This link does not work anymore.');
        $row->forceFill(['token_hash' => hash('sha256', 'renewed')])->save();
        $this->confirm($token)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_post_without_a_csrf_token_is_refused_and_deletes_nothing(): void
    {
        [$row, $token] = $this->makeDraft();
        $this->app->instance('env', 'staging');

        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'delete-now'])->assertStatus(419);
        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'delete-now', '_token' => 'old'], ['Origin' => 'https://elsewhere.example.test'])->assertStatus(419);
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
        $this->assertSame(0, ContentLog::count());
        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'delete-now', '_token' => 'token'])->assertOk()->assertSee('The draft is deleted.');
        $this->assertDatabaseMissing('submissions', ['id' => $row->id]);
    }

    public function test_a_get_never_deletes_and_other_words_do_not_delete(): void
    {
        [$row, $token] = $this->makeDraft();
        $this->get($this->path($token).'?do=delete-now')->assertOk()->assertDontSee('The draft is deleted.');
        foreach (['', 'Delete', 'delete_now', 'remove', 'edit', 'draft'] as $do) {
            $this->act($token, $this->valid(['sub_email' => 'x@example.test']), $do)->assertDontSee('The draft is deleted.');
        }
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
    }

    public function test_the_limit_of_the_link_still_applies_to_the_delete(): void
    {
        [$row, $token] = $this->makeDraft();
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->get($this->path(str_repeat('b', 48)));
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])->post($this->path($token), ['do' => 'delete-now'])->assertStatus(429);
        $this->assertDatabaseHas('submissions', ['id' => $row->id]);
    }

    public function test_the_private_link_headers_and_the_session_skip_hold_on_every_delete_answer(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->makeDraft();
        // Control: an ordinary page does write a session row, so the check below can fail.
        $this->get('/conferences/exnext/submit')->assertOk();
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        DB::table('sessions')->delete();
        foreach ([$this->ask($token), $this->confirm($token), $this->confirm($token)] as $response) {
            $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('no-referrer', (string) $response->headers->get('Referrer-Policy'));
            $this->assertStringContainsString('noindex', (string) $response->headers->get('X-Robots-Tag'));
        }
        $this->assertSame(0, DB::table('sessions')->count());
    }

    public function test_nothing_typed_or_the_token_is_kept_in_the_session_or_any_table_after_the_delete(): void
    {
        [, $token] = $this->makeDraft();
        $marker = 'Marker invented text '.bin2hex(random_bytes(4));
        $this->ask($token, ['sub_title' => $marker]);
        $this->confirm($token, ['sub_title' => $marker]);

        foreach (Schema::getTableListing() as $table) {
            $table = (object) ['name' => preg_replace('/^[^.]*\\./', '', $table)];
            $dump = json_encode(DB::table($table->name)->get());
            $this->assertStringNotContainsString($marker, (string) $dump, $table->name);
            $this->assertStringNotContainsString($token, (string) $dump, $table->name);
        }
    }

    public function test_the_closed_page_of_a_draft_has_the_delete_link_and_the_confirmation_keeps_the_text(): void
    {
        [, $token] = $this->makeDraft(['title' => 'Closed invented title']);
        $this->travelTo('2027-03-11 12:00:00');

        $this->ask($token, ['sub_title' => 'Closed invented title'])->assertOk()->assertSee('value="Closed invented title"', false);
        $this->act($token, ['sub_title' => 'Closed invented title'], 'edit')->assertOk()->assertSee('The deadline has passed.');
    }
}
