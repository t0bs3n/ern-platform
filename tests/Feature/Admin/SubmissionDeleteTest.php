<?php

namespace Tests\Feature\Admin;

use App\Conference\SubmissionContactRefused;
use App\Conference\SubmissionDeleter;
use App\Conference\SubmissionLinkResender;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/** R5-13: what "Delete this submission" does. Time is pinned (1 December 2028, 12:00 UTC). Invented people only. */
class SubmissionDeleteTest extends TestCase
{
    use ChangesSubmissionContact;
    use RefreshDatabase;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContact();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    private function record(): string
    {
        $file = config('ern.withdrawal_folder').'/submissions-2028-12.txt';

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    public function test_the_row_its_reviews_and_its_decisions_in_every_state_are_gone(): void
    {
        $this->finished();
        $this->openReview();
        SubmissionReview::factory()->create(['submission_id' => $this->submission->id, 'reviewer_id' => User::factory()->create()->id, 'status' => 'conflict']);
        $this->saved('revise', null, ['round' => 1]);
        $this->saved('accept', null, ['round' => 2, 'sent_at' => now()]);
        $waiting = $this->another();
        $this->saved('accept', $waiting, ['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);
        $this->assertSame(3, SubmissionReview::where('submission_id', $this->submission->id)->count());
        $this->assertSame(2, SubmissionDecision::where('submission_id', $this->submission->id)->count());

        $this->sure()->delete($this->base())->assertRedirect('/admin/conference/ernc28/submissions')->assertSessionHas('status', 'The submission is deleted.');
        $this->sure()->delete($this->base($waiting))->assertSessionHas('status', 'The submission is deleted.');

        $this->assertSame(0, Submission::count());
        $this->assertSame(0, SubmissionReview::count());
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_the_linked_abstract_stays_unchanged_and_other_submissions_are_untouched(): void
    {
        $abstract = ConferenceAbstract::factory()->create(['conference_id' => $this->conference->id]);
        $this->submission->forceFill(['conference_abstract_id' => $abstract->id])->save();
        $before = $abstract->fresh()->getAttributes();
        $other = $this->another();
        $this->finished($other);
        $this->saved('accept', $other);
        $otherBefore = $other->fresh()->getAttributes();

        $this->sure()->delete($this->base())->assertSessionHasNoErrors();

        $this->assertSame($before, $abstract->fresh()->getAttributes());
        $this->assertSame($otherBefore, $other->fresh()->getAttributes());
        $this->assertSame(1, SubmissionReview::where('submission_id', $other->id)->count());
        $this->assertSame(1, SubmissionDecision::where('submission_id', $other->id)->count());
    }

    public function test_one_deleted_line_with_ids_only(): void
    {
        $this->sure()->delete($this->base())->assertSessionHasNoErrors();

        $lines = ContentLog::all();
        $this->assertCount(1, $lines);
        $this->assertSame(['submission', 'deleted', $this->admin->id, $this->submission->id], [$lines[0]->kind, $lines[0]->action, $lines[0]->actor_id, $lines[0]->item_id]);
    }

    public function test_the_private_link_gives_404_afterwards_and_nothing_is_sent(): void
    {
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();

        $this->sure()->delete($this->base())->assertSessionHasNoErrors();

        $this->get('/submissions/'.self::OLD_TOKEN)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->assertSame([], $this->transport->messages);
    }

    public function test_the_record_line_is_exact_and_holds_nothing_else(): void
    {
        $this->travelTo('2028-12-01 12:00:00');
        $created = $this->submission->fresh()->created_at->getTimestamp();

        $this->sure()->delete($this->base())->assertSessionHasNoErrors();

        $this->assertSame(strtotime('2028-12-01 12:00:00 UTC').' submission '.$this->submission->id.' '.$created." deleted\n", $this->record());
        foreach (['Gwendolyn', 'Zebrafish', 'secret', $this->submission->reference, 'ERNC28'] as $word) {
            $this->assertStringNotContainsString($word, $this->record());
        }
    }

    public function test_a_failed_record_still_deletes_and_logs_the_class_only(): void
    {
        $file = sys_get_temp_dir().'/ern-not-a-folder-'.bin2hex(random_bytes(4));
        file_put_contents($file, 'x');
        config(['ern.withdrawal_folder' => $file]);

        $this->sure()->delete($this->base())->assertRedirect('/admin/conference/ernc28/submissions')->assertSessionHas('status', 'The submission is deleted.');
        unlink($file);

        $this->assertSame(0, Submission::count());
        $this->assertSame(1, ContentLog::count());
        $warnings = array_values(array_filter($this->logged, fn (array $l) => $l[1] === 'A deleted submission could not be recorded.'));
        $this->assertCount(1, $warnings);
        $this->assertSame(['error'], array_keys($warnings[0][2]));
        $this->assertStringNotContainsString($file, (string) json_encode($this->logged));
    }

    public function test_the_job_that_sends_decisions_and_the_resend_find_nothing_of_a_deleted_submission(): void
    {
        $this->finished();
        $row = $this->saved('accept');
        $row->forceFill(['send_requested_at' => now(), 'send_requested_by' => $this->editor->id])->save();

        $this->sure()->delete($this->base())->assertSessionHasNoErrors();
        $this->artisan('ern:send-decisions')->assertSuccessful();
        SubmissionLinkResender::send('gwendolyn.secret@example.org');

        $this->assertSame([], $this->transport->messages);
    }

    public function test_the_next_reference_number_is_not_given_again(): void
    {
        $conference = Conference::factory()->upcoming()->create(['slug' => 'ernc29', 'name' => 'ERNC29', 'submissions_next_number' => 5]);
        $row = Submission::factory()->create(['conference_id' => $conference->id, 'reference' => 'ERNC29-004']);

        $this->sure()->delete('/admin/conference/ernc29/submissions/'.$row->id)->assertSessionHasNoErrors();

        $this->assertSame(0, Submission::where('id', $row->id)->count());
        $this->assertSame(5, (int) $conference->fresh()->submissions_next_number);
    }

    public function test_a_second_delete_answers_404_and_writes_nothing_more(): void
    {
        $this->sure()->delete($this->base())->assertSessionHasNoErrors();

        $this->sure()->delete($this->base())->assertNotFound();

        $this->assertSame(1, ContentLog::count());
        $this->assertSame(1, substr_count($this->record(), "\n"));
    }

    public function test_the_confirmation_page_has_the_wording_one_h1_and_the_title_as_text(): void
    {
        $html = $this->sure()->get($this->deleteUrl())->assertOk()->getContent();

        $this->assertStringContainsString('Delete this submission?', $html);
        $this->assertStringContainsString('Its text, its reviews and its decisions are removed. An abstract made from it stays. This cannot be undone.', $html);
        $this->assertStringContainsString('<title>Delete submission | ERNC28 | Admin area', $html);
        $this->assertStringContainsString('Zebrafish Title &lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('gwendolyn.secret@example.org', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('>Delete this submission</button>', $html);
        $this->assertStringContainsString('href="http://localhost:8000/admin/conference/ernc28/submissions/'.$this->submission->id.'"', $html);
        $this->assertStringContainsString('>Cancel</a>', $html);
    }

    public function test_cascades_run_in_the_database_so_the_model_guard_of_sent_decisions_is_not_touched(): void
    {
        $this->finished();
        $this->saved('accept', null, ['sent_at' => now()]);

        $this->sure()->delete($this->base())->assertSessionHasNoErrors();

        $this->assertSame(0, DB::table('submission_decisions')->count());
    }

    public function test_a_role_lost_after_the_person_was_loaded_is_refused_inside_the_lock(): void
    {
        $this->admin->load('roles');
        $this->assertTrue($this->admin->hasRole(Role::Admin));
        $this->admin->roles()->delete();

        try {
            SubmissionDeleter::delete($this->submission, $this->admin);
            $this->fail('A person without the role must be refused.');
        } catch (SubmissionContactRefused $refused) {
            $this->assertSame(403, $refused->abort);
        }
        $this->assertSame(1, Submission::where('id', $this->submission->id)->count());
        $this->assertSame(0, ContentLog::count());
    }
}
