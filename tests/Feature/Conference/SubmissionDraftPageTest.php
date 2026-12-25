<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionDraft;
use App\Conference\SubmissionForm;
use App\Conference\SubmissionLimits;
use App\Conference\SubmissionLink;
use App\Conference\SubmissionWindow;
use App\Http\Controllers\SubmissionPageController;
use App\Mail\SubmissionDraftSaved;
use App\Mail\SubmissionReceived;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/**
 * R5-04: the page behind the link of a draft. The clock stands at 1 March 2027, 12:00 UTC; the deadline is 9 March 2027, 23:59 in
 * New York (10 March, 04:59 UTC). Invented data only.
 */
class SubmissionDraftPageTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    private const SAVED_LINE = 'Draft, last saved at 07:00 on 1 March 2027 (Raleigh time).';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
    }

    private function path(string $token): string
    {
        return '/submissions/'.$token;
    }

    /** The page with the changing form token taken out, so that two pages can be compared. */
    private function plain(string $html): string
    {
        return (string) preg_replace('/name="_token" value="[^"]*"/', 'name="_token" value="x"', $html);
    }

    /** A complete, valid post of the fields of the page (no address: it is the stored one). */
    private function fields(array $override = []): array
    {
        $data = $this->valid($override);
        unset($data['sub_email']);

        return $data;
    }

    // The page

    public function test_a_draft_link_shows_the_form_filled_with_last_saved_time_and_zone(): void
    {
        [$row, $token] = $this->makeDraft(['title' => 'My filled invented title', 'draft_saved_at' => '2027-03-01 12:00:00', 'coauthors' => 'Bo Beispiel, Other University (example)']);

        $page = $this->get($this->path($token))->assertOk()
            ->assertSee('My filled invented title')->assertSee(self::SAVED_LINE)->assertSee('Your draft is open again, as you left it.')
            ->assertSee('Wren Draftwriter')->assertSee('An invented text for the section Methods', false)
            ->assertSee('Bo Beispiel, Other University (example)')
            ->assertSee('name="do" value="preview"', false)->assertSee('Preview and submit')
            ->assertSee('name="do" value="draft"', false)->assertSee('Save the draft')->assertDontSee('Save as a draft')
            ->assertSee('E-mail address: <strong>wren@example.test</strong>. To change it, write to '.config('ern.conference_email').'.', false)
            ->assertDontSee('name="sub_email"', false)->assertDontSee('name="website"', false)
            ->assertSee('My submission')->assertSee('Conferences')->assertSee('EXNEXT');
        $this->assertSame(1, substr_count($page->getContent(), '<h1'));
        $this->assertStringContainsString('<h1>My submission</h1>', $page->getContent());
        // Both boxes are empty: they are ticked again at "Submit now".
        $this->assertStringNotContainsString('name="sub_registration" value="1"  checked', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('/name="sub_(registration|agreed)"[^>]*checked/', $page->getContent());
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
    }

    public function test_a_draft_without_text_shows_an_empty_form(): void
    {
        [, $token] = $this->makeDraft(['title' => null, 'format' => null, 'strand' => null, 'author_name' => null, 'affiliation' => null, 'keywords' => null, 'reference_list' => null, 'sections' => array_map(fn ($h) => ['heading' => $h, 'text' => ''], SubmissionWindow::HEADINGS)]);

        $this->get($this->path($token))->assertOk()->assertSee('Save the draft')->assertSee('<strong>0</strong> of 500 words', false);
    }

    public function test_the_forms_have_no_action_and_the_token_is_not_in_the_page(): void
    {
        [, $token] = $this->makeDraft();

        $html = $this->get($this->path($token))->assertOk()->getContent();
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringNotContainsString('/submissions/', $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction=/', $html);

        $html = $this->act($token, $this->fields(), 'preview')->assertOk()->assertSee('Check your abstract.')->getContent();
        $this->assertStringNotContainsString($token, $html);
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*\saction=/', $html);
        $this->assertStringContainsString('name="do" value="submit"', $html);
        // The stored address is never sent back through the preview.
        $this->assertStringNotContainsString('name="sub_email"', $html);
    }

    public function test_an_unknown_a_renewed_and_a_deleted_token_give_the_same_404(): void
    {
        [$renewed, $old] = $this->makeDraft(['email' => 'one@example.test']);
        SubmissionLink::issue($renewed);
        [$deleted, $gone] = $this->makeDraft(['email' => 'two@example.test']);
        $deleted->delete();
        $unknown = str_repeat('a', 48);

        // R5-38: a post from the site itself with text shows that text (see SubmissionLinkRenewedTextTest); a GET and a post without
        // text give the plain page. Within each kind the three answers are the same.
        $kinds = [
            'get' => fn (string $token) => $this->get($this->path($token)),
            'empty post' => fn (string $token) => $this->post($this->path($token), ['do' => 'draft']),
            'post with text' => fn (string $token) => $this->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Words']),
        ];
        $firsts = [];
        foreach ($kinds as $kind => $send) {
            $answers = array_map($send, [$unknown, $old, $gone]);
            $firsts[$kind] = $this->plain($answers[0]->getContent());
            $first = $answers[0];
            $first->assertNotFound()->assertSee('This link does not work anymore.')->assertSee('Questions? Write to '.config('ern.conference_email').'.');
            foreach ($answers as $answer) {
                $this->assertSame(404, $answer->getStatusCode(), $kind);
                $this->assertSame($this->plain($first->getContent()), $this->plain($answer->getContent()), $kind);
                foreach (['Cache-Control', 'Referrer-Policy', 'X-Robots-Tag', 'Content-Type'] as $header) {
                    $this->assertSame($first->headers->get($header), $answer->headers->get($header), $kind.' '.$header);
                }
                $this->assertSame($kind === 'post with text', str_contains($answer->getContent(), 'Words'), $kind);
            }
        }
        // A GET and a post without text give the same plain page.
        $this->assertSame($firsts['get'], $firsts['empty post']);
        $this->assertNotSame($firsts['get'], $firsts['post with text']);
    }

    public function test_a_token_of_the_wrong_shape_gives_the_normal_404(): void
    {
        foreach ([str_repeat('a', 47), str_repeat('a', 49), str_repeat('-', 48), str_repeat('a', 47).'.'] as $token) {
            $this->get($this->path($token))->assertNotFound()->assertDontSee('This link does not work anymore.');
            $this->post($this->path($token), ['do' => 'draft'])->assertNotFound();
        }
    }

    public function test_a_get_changes_nothing_and_sends_nothing(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft(['draft_saved_at' => '2027-02-20 10:00:00']);
        $before = DB::table('submissions')->get()->toJson();
        $this->travelTo('2027-03-02 12:00:00');

        $this->get($this->path($token))->assertOk();

        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    // Save the draft

    public function test_save_the_draft_changes_the_text_sends_nothing_and_keeps_the_token_hash(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();
        $hash = $row->getAttributes()['token_hash'];
        $this->travelTo('2027-03-02 15:30:00');

        $this->act($token, $this->fields(['sub_title' => 'A changed invented title', 'sub_name' => 'Wren Changed']), 'draft')->assertOk()
            ->assertSee('Your draft is saved.')->assertSee('A changed invented title')
            ->assertSee('Draft, last saved at 10:30 on 2 March 2027 (Raleigh time).');

        $row->refresh();
        $this->assertSame('A changed invented title', $row->title);
        $this->assertSame('Wren Changed', $row->author_name);
        $this->assertSame('An invented method.', $row->sectionText('Methods'));
        $this->assertSame(Submission::DRAFT, $row->status);
        $this->assertNull($row->reference);
        $this->assertSame($hash, $row->getAttributes()['token_hash']);
        $this->assertSame('2027-03-02 15:30:00', $row->draft_saved_at->format('Y-m-d H:i:s'));
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(1, Submission::count());
        // The same link still works, and nothing was counted against the limits.
        $this->get($this->path($token))->assertOk()->assertSee('A changed invented title');
    }

    public function test_save_the_draft_checks_lengths_only_and_keeps_the_text_on_errors(): void
    {
        [$row, $token] = $this->makeDraft(['title' => 'Kept title']);

        // Nothing is needed: an empty form is a valid draft.
        $this->act($token, [], 'draft')->assertOk()->assertSee('Your draft is saved.');
        $this->assertNull($row->fresh()->title);

        $page = $this->act($token, $this->fields(['sub_title' => str_repeat('t', 301), 'sub_s2' => 'Words that must stay in the form']), 'draft')->assertStatus(422)
            ->assertSee('This is too long.')->assertSee('Words that must stay in the form')->assertSee('Save the draft');
        $this->assertStringContainsString('Not saved.', $page->getContent());
        $this->assertNull($row->fresh()->title);
        $this->act($token, ['sub_format' => 'keynote'], 'draft')->assertStatus(422)->assertSee('Please choose one.');
        $this->act($token, ['sub_name' => str_repeat('n', 121)], 'draft')->assertStatus(422)->assertSee('This is too long.');
    }

    public function test_a_forwarded_link_cannot_change_the_address(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft(['email' => 'real@example.test']);

        $this->act($token, $this->fields(['sub_email' => 'victim@example.test']), 'draft')->assertOk();
        $this->assertSame('real@example.test', $row->fresh()->email);

        $this->act($token, $this->fields(['sub_email' => 'victim@example.test']), 'preview')->assertOk()->assertDontSee('victim@example.test');
        $this->act($token, $this->fields(['sub_email' => 'victim@example.test']), 'submit')->assertOk()->assertSee('real@example.test')->assertDontSee('victim@example.test');
        $this->assertSame('real@example.test', $row->fresh()->email);
        Mail::assertSent(SubmissionReceived::class, fn (SubmissionReceived $mail) => $mail->hasTo('real@example.test') && ! $mail->hasTo('victim@example.test'));
        Mail::assertSentCount(1);
    }

    public function test_a_members_draft_keeps_the_stored_contact_whoever_is_signed_in(): void
    {
        Mail::fake();
        $owner = User::factory()->create(['first_name' => 'Mina', 'last_name' => 'Invented', 'email' => 'mina@example.test']);
        [$row, $token] = $this->makeDraft([], $owner);
        $other = User::factory()->create(['first_name' => 'Olli', 'last_name' => 'Other', 'email' => 'olli@example.test']);

        foreach ([null, $other, $owner] as $viewer) {
            $caller = $viewer === null ? $this : $this->actingAs($viewer);
            $caller->get($this->path($token))->assertOk()->assertSee('We use the name and e-mail address of your account.')
                ->assertSee('Mina Invented')->assertSee('mina@example.test')->assertDontSee('Olli')
                ->assertDontSee('name="sub_name"', false)->assertDontSee('name="sub_email"', false);
        }

        $this->actingAs($other)->post($this->path($token), ['do' => 'draft', 'sub_name' => 'Evil Name', 'sub_email' => 'evil@example.test', 'sub_title' => 'Saved by someone else'])->assertOk();
        $row->refresh();
        $this->assertSame('Saved by someone else', $row->title);
        $this->assertSame('Mina Invented', $row->author_name);
        $this->assertSame('mina@example.test', $row->email);
        $this->assertSame($owner->id, $row->user_id);

        $this->actingAs($other)->post($this->path($token), ['do' => 'submit', 'sub_name' => 'Evil Name'] + $this->fields())->assertOk();
        $row->refresh();
        $this->assertSame('Mina Invented', $row->author_name);
        $this->assertSame($owner->id, $row->user_id);
        Mail::assertSent(SubmissionReceived::class, fn (SubmissionReceived $mail) => $mail->hasTo('mina@example.test'));
    }

    public function test_a_signed_in_member_on_a_guest_draft_does_not_get_linked(): void
    {
        Mail::fake();
        $member = User::factory()->create(['email' => 'wren@example.test']);
        [$row, $token] = $this->makeDraft(['email' => 'wren@example.test']);

        $page = $this->actingAs($member)->get($this->path($token))->assertOk();
        $page->assertSee('name="sub_name"', false)->assertDontSee('We use the name and e-mail address of your account.');
        $this->actingAs($member)->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Still a guest draft'])->assertOk();
        $this->assertNull($row->fresh()->user_id);
        $this->actingAs($member)->post($this->path($token), ['do' => 'submit'] + $this->fields())->assertOk();
        $this->assertNull($row->fresh()->user_id);
    }

    public function test_posted_status_reference_user_and_conference_are_ignored(): void
    {
        Mail::fake();
        $other = Conference::factory()->upcoming()->create(['slug' => 'exother', 'name' => 'EXOTHER']);
        $user = User::factory()->create();
        [$row, $token] = $this->makeDraft();
        $hash = $row->getAttributes()['token_hash'];

        $this->act($token, ['status' => 'accepted', 'reference' => 'EXNEXT-099', 'user_id' => $user->id, 'conference_id' => $other->id, 'token_hash' => str_repeat('a', 64),
            'id' => 999, 'draft_saved_at' => '2020-01-01 00:00:00', 'submitted_at' => '2020-01-01 00:00:00', 'email' => 'x@example.test', 'sub_title' => 'Only this counts'], 'draft')->assertOk();

        $row->refresh();
        $this->assertSame('Only this counts', $row->title);
        $this->assertSame(Submission::DRAFT, $row->status);
        $this->assertNull($row->reference);
        $this->assertNull($row->user_id);
        $this->assertSame($this->conference->id, $row->conference_id);
        $this->assertSame($hash, $row->getAttributes()['token_hash']);
        $this->assertNull($row->submitted_at);
        $this->assertSame('2027-03-01 12:00:00', $row->draft_saved_at->format('Y-m-d H:i:s'));
        $this->assertSame('wren@example.test', $row->email);
        $this->assertSame(1, Submission::count());

        // The same at "Submit now".
        $this->act($token, ['status' => 'accepted', 'reference' => 'EXNEXT-099', 'user_id' => $user->id, 'conference_id' => $other->id] + $this->fields(), 'submit')->assertOk();
        $row->refresh();
        $this->assertSame(Submission::SUBMITTED, $row->status);
        $this->assertSame('EXNEXT-001', $row->reference);
        $this->assertNull($row->user_id);
        $this->assertSame($this->conference->id, $row->conference_id);
    }

    // Preview and submit

    public function test_preview_through_the_link_stores_nothing_and_back_to_edit_keeps_the_text(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();
        $before = DB::table('submissions')->get()->toJson();

        $this->act($token, $this->fields(['sub_title' => 'A previewed title']), 'preview')->assertOk()
            ->assertSee('Check your abstract. This is how the reviewers will see it.')->assertSee('A previewed title')
            ->assertSee('Submit now')->assertSee('Back to edit');
        $this->assertSame($before, DB::table('submissions')->get()->toJson());

        $this->act($token, $this->fields(['sub_title' => 'A previewed title']), 'edit')->assertOk()
            ->assertSee('A previewed title')->assertSee('Save the draft')->assertSee('An invented method.');
        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        $this->act($token, $this->fields(['sub_title' => 'A previewed title']), 'nonsense')->assertOk()->assertSee('Save the draft');
        Mail::assertNothingSent();

        // A preview with a missing field is refused with the text kept.
        $this->act($token, $this->fields(['sub_title' => '', 'sub_s3' => 'Kept result text']), 'preview')->assertStatus(422)->assertSee('This field is needed.')->assertSee('Kept result text');
    }

    public function test_submit_from_the_draft_gives_the_reference_and_the_confirmation_with_the_same_link(): void
    {
        Mail::fake();
        config(['app.url' => 'https://configured.example.test']);
        [$row, $token] = $this->makeDraft(['draft_saved_at' => '2027-02-25 09:00:00']);
        $hash = $row->getAttributes()['token_hash'];

        $page = $this->act($token, $this->fields(['sub_title' => 'The submitted invented title']), 'submit')->assertOk()
            ->assertSee('Thank you, your abstract is submitted')->assertSee('The submitted invented title')
            ->assertSee('Presentation, in person · Players and teams · Reference number EXNEXT-001')
            ->assertSee('We sent a confirmation to', false)->assertSee('wren@example.test')
            ->assertSee('It holds the link to your submission page, where you follow the review.');
        $this->assertStringNotContainsString($token, $page->getContent());
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));

        $row->refresh();
        $this->assertSame(Submission::SUBMITTED, $row->status);
        $this->assertSame('EXNEXT-001', $row->reference);
        $this->assertTrue($row->submitted_at->equalTo(now()));
        $this->assertTrue($row->registration_promised);
        $this->assertTrue($row->coauthors_agreed);
        $this->assertSame('The submitted invented title', $row->title);
        $this->assertSame($hash, $row->getAttributes()['token_hash']);
        $this->assertSame('2027-02-25 09:00:00', $row->draft_saved_at->format('Y-m-d H:i:s'));
        $this->assertSame(2, (int) $this->conference->fresh()->submissions_next_number);

        Mail::assertSentCount(1);
        Mail::assertSent(SubmissionReceived::class, function (SubmissionReceived $mail) use ($token) {
            return $mail->hasTo('wren@example.test') && $mail->reference === 'EXNEXT-001' && $mail->link === 'https://configured.example.test/submissions/'.$token;
        });
        Mail::assertNotSent(SubmissionDraftSaved::class);
        Mail::assertNotQueued(SubmissionReceived::class);

        // The draft's link is the link of the submission page.
        $this->get($this->path($token))->assertOk()->assertSee('Reference number EXNEXT-001 · Presentation, in person · Players and teams')->assertSee('The submitted invented title')
            ->assertDontSee('Save the draft');
    }

    public function test_submit_from_the_draft_checks_every_field_the_boxes_and_the_word_limit(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();

        foreach (['sub_title' => 'This field is needed.', 'sub_format' => 'Please choose one.', 'sub_strand' => 'Please choose one.', 'sub_name' => 'This field is needed.',
            'sub_affiliation' => 'This field is needed.', 'sub_s0' => 'Every abstract has this section.', 'sub_s5' => 'Every abstract has this section.',
            'sub_keywords' => 'Enter three to five keywords, separated by commas.', 'sub_registration' => 'Please confirm this.', 'sub_agreed' => 'Please confirm this.'] as $field => $message) {
            $this->act($token, $this->fields([$field => '']), 'submit')->assertStatus(422)->assertSee($message);
        }
        $this->act($token, $this->fields(['sub_keywords' => 'one, two']), 'submit')->assertStatus(422)->assertSee('Enter three to five keywords, separated by commas.');
        $this->act($token, $this->fields(['sub_s0' => implode(' ', array_fill(0, 600, 'word'))]), 'submit')->assertStatus(422)
            ->assertSee('The abstract has', false)->assertSee('words. The limit is 500, including references.', false);
        // The address is not asked for.
        $this->act($token, $this->fields(), 'submit')->assertOk()->assertSee('Thank you, your abstract is submitted');

        $this->assertSame(1, Submission::count());
        Mail::assertSentCount(1);
    }

    public function test_submit_from_the_draft_locks_the_conference_before_reading_the_submission(): void
    {
        Mail::fake();
        [, $token] = $this->makeDraft();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });
        $began = null;
        Event::listen(TransactionBeginning::class, function () use (&$queries, &$began) {
            $began ??= count($queries);
        });

        $this->act($token, $this->fields(), 'submit')->assertOk();

        $rowLock = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'select') && (str_contains($sql, 'from `submissions`') || str_contains($sql, 'from "submissions"')) && (str_contains($sql, '`id` = ?') || str_contains($sql, '"id" = ?')) && ! str_contains($sql, 'token_hash'));
        // The conference is first read without a lock (the page needs it); the lock is the last read of the conference before the row lock.
        $reads = collect($queries)->keys()->filter(fn (int $i) => str_starts_with($queries[$i], 'select') && preg_match('/from [`"]conferences[`"]/', $queries[$i]) === 1 && ! str_contains($queries[$i], ' in ('));
        $lock = $reads->filter(fn (int $i) => $i < $rowLock)->last();
        $update = collect($queries)->search(fn (string $sql) => str_starts_with($sql, 'update `submissions`') || str_starts_with($sql, 'update "submissions"'));
        $this->assertNotFalse($rowLock);
        $this->assertNotNull($lock);
        $this->assertNotFalse($update);
        $this->assertLessThan($rowLock, $lock);
        $this->assertLessThan($update, $rowLock);
        // The transaction opens before the conference lock, and the conference is read at least twice (the page, then the lock) before the row lock.
        $this->assertNotNull($began);
        $this->assertLessThanOrEqual($lock, $began);
        $this->assertGreaterThanOrEqual(2, $reads->filter(fn (int $i) => $i < $rowLock)->count());
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $queries[$lock]);
            $this->assertStringContainsString('for update', $queries[$rowLock]);
        }
    }

    public function test_two_submits_of_one_draft_give_one_reference_and_one_mail(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();

        $this->act($token, $this->fields(), 'submit')->assertOk()->assertSee('Reference number EXNEXT-001');
        // A second click from the same page: the page of the submission, with the reference of the first, and a line that nothing was changed.
        $this->act($token, $this->fields(['sub_title' => 'A second click with other text']), 'submit')->assertOk()
            ->assertSee('This abstract was submitted already. The changes were not saved.')->assertSee('Reference number EXNEXT-001')->assertDontSee('A second click with other text');

        $this->assertSame(1, Submission::count());
        $this->assertSame('EXNEXT-001', $row->fresh()->reference);
        $this->assertNotSame('A second click with other text', $row->fresh()->title);
        $this->assertSame(2, (int) $this->conference->fresh()->submissions_next_number);
        Mail::assertSentCount(1);
    }

    public function test_save_after_submit_changes_nothing(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();
        $this->act($token, $this->fields(['sub_title' => 'The final invented title']), 'submit')->assertOk();
        $before = DB::table('submissions')->get()->toJson();
        $this->travelTo('2027-03-02 12:00:00');

        $this->act($token, ['sub_title' => 'Too late a change'], 'draft')->assertOk()
            ->assertSee('This abstract was submitted already. The changes were not saved.')->assertSee('Reference number EXNEXT-001')->assertDontSee('Too late a change');
        $this->act($token, $this->fields(['sub_title' => 'Too late a change']), 'submit')->assertOk()->assertDontSee('Too late a change');
        $this->act($token, $this->fields(['sub_title' => 'Too late a change']), 'preview')->assertOk()->assertDontSee('Too late a change');

        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        Mail::assertSentCount(1);
    }

    public function test_a_stale_save_or_submit_is_refused_under_the_row_lock(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();
        $stale = SubmissionLink::find($token);
        $typed = SubmissionForm::typedOf($row) + [];
        $typed['sub_title'] = 'Written by a stale tab';
        $typed['sub_registration'] = '1';
        $typed['sub_agreed'] = '1';

        // The draft is submitted while an older copy of it is still open in memory.
        $this->act($token, $this->fields(), 'submit')->assertOk();
        $this->assertSame('submitted', SubmissionDraft::save($stale, $typed));
        $this->assertSame('already', SubmissionDraft::submit($stale, $typed)['result']);
        $this->assertNotSame('Written by a stale tab', $row->fresh()->title);

        // The submission is deleted after the page was read.
        $row->delete();
        $this->assertSame('gone', SubmissionDraft::save($stale, $typed));
        $this->assertSame(['result' => 'gone', 'submission' => null], SubmissionDraft::submit($stale, $typed));
    }

    public function test_the_link_page_does_not_count_against_the_address_limit(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft(['email' => 'full@example.test']);
        $key = LimitKey::for('submission-mail', 'full@example.test');
        for ($i = 0; $i < SubmissionLimits::PER_ADDRESS_PER_DAY; $i++) {
            RateLimiter::hit($key, 86400);
        }
        $network = LimitKey::for('submission-net', '198.51.100.7');
        $before = [RateLimiter::attempts($key), RateLimiter::attempts($network), RateLimiter::attempts('submission-site')];

        $this->act($token, $this->fields(), 'draft', ip: '198.51.100.7')->assertOk()->assertSee('Your draft is saved.');
        $this->act($token, $this->fields(), 'submit', ip: '198.51.100.7')->assertOk()->assertSee('Thank you, your abstract is submitted');

        $this->assertSame($before, [RateLimiter::attempts($key), RateLimiter::attempts($network), RateLimiter::attempts('submission-site')]);
        $this->assertSame(Submission::SUBMITTED, $row->fresh()->status);
    }

    public function test_a_confirmation_mail_failure_after_submit_logs_id_kind_and_class_only(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('The server refused wren@example.test'));
        [$row, $token] = $this->makeDraft();

        $this->act($token, $this->fields(), 'submit')->assertOk()->assertSee('Thank you, your abstract is submitted');

        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($row, $token) {
            $this->assertSame('A submission confirmation could not be sent.', $message);
            $this->assertSame(['submission' => $row->id, 'kind' => 'received', 'error' => \RuntimeException::class], $context);
            $this->assertStringNotContainsString('@', $message.json_encode($context));
            $this->assertStringNotContainsString($token, $message.json_encode($context));

            return true;
        });
    }

    // After the deadline

    public function test_after_the_deadline_the_page_says_so_read_only_with_the_deletion_line(): void
    {
        [, $token] = $this->makeDraft(['title' => 'A closed invented title']);
        $this->travelTo('2027-03-10 04:59:00');

        $page = $this->get($this->path($token))->assertOk()
            ->assertSee('The deadline has passed. This draft was not submitted.')
            ->assertSee('Drafts that were not submitted are deleted 30 days after the deadline.')
            ->assertSee('A closed invented title')->assertSee('An invented text for the section Methods', false)
            ->assertDontSee('Save the draft')->assertDontSee('Preview and submit')->assertDontSee('Your text is still here');
        $this->assertStringNotContainsString('<textarea', $page->getContent());
        // R5-39: the only form is the one with "Delete this draft" (a confirmation step, nothing is deleted by it).
        $main = substr($page->getContent(), (int) strpos($page->getContent(), '<main'));
        $this->assertSame(1, substr_count($main, '<form'));
        $this->assertSame(1, substr_count($main, '<button'));
        $this->assertStringContainsString('name="do" value="delete"', $main);
        $this->assertSame(1, substr_count($page->getContent(), '<h1'));
    }

    public function test_after_the_deadline_a_draft_without_text_shows_only_the_notice(): void
    {
        [, $token] = $this->makeDraft(['title' => null, 'reference_list' => null, 'sections' => array_map(fn ($h) => ['heading' => $h, 'text' => ''], SubmissionWindow::HEADINGS)]);
        $this->travelTo('2027-03-11 12:00:00');

        $this->get($this->path($token))->assertOk()->assertSee('The deadline has passed. This draft was not submitted.')->assertDontSee('Keywords:');
    }

    public function test_after_the_deadline_every_do_is_refused_with_the_same_sentence_and_the_posted_text_shown(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft(['title' => 'Stored title']);
        $before = DB::table('submissions')->get()->toJson();
        $this->travelTo('2027-03-10 04:59:00');

        foreach (['draft', 'preview', 'submit', 'edit', 'nonsense'] as $do) {
            $this->act($token, $this->fields(['sub_title' => 'Posted late title']), $do)->assertOk()
                ->assertSee('The deadline has passed. This draft was not submitted.')->assertSee('Posted late title')
                ->assertSee('Your text is still here, so that you can copy it. Nothing was stored.')->assertDontSee('Save the draft');
        }
        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        Mail::assertNothingSent();
    }

    // Headers, session, log

    public function test_the_three_headers_on_the_page_the_404_the_419_and_the_429(): void
    {
        [, $token] = $this->makeDraft();
        $this->app['env'] = 'production';
        $check = function ($response, string $what): void {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'), $what);
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'), $what);
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'), $what);
            $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'), $what);
        };

        $check($this->get($this->path($token))->assertOk(), 'page');
        $check($this->get($this->path(str_repeat('b', 48)))->assertNotFound(), '404');
        $check($this->get($this->path(str_repeat('b', 47)))->assertNotFound(), 'wrong shape');
        // Production checks the CSRF token: the post has none.
        $check($this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old'])->assertStatus(419)->assertSee('Your text is still here'), '419');
        $check($this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old'], ['Origin' => 'https://elsewhere.example.test'])->assertStatus(419), '419 from elsewhere');

        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->get($this->path($token));
        }
        $check($this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->get($this->path($token))->assertStatus(429), '429');
        $check($this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])->get($this->path(str_repeat('b', 48)))->assertStatus(429), '429 unknown');
    }

    public function test_the_token_is_not_in_the_session_after_get_and_posts(): void
    {
        config(['session.driver' => 'database']);
        Mail::fake();
        [, $token] = $this->makeDraft();

        $this->get('/conferences/exnext/call')->assertOk();
        $this->get($this->path($token))->assertOk();
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertSame(url('/conferences/exnext/call'), session('_previous.url'));
        foreach (['edit', 'draft', 'preview', 'submit'] as $do) {
            $this->post($this->path($token), ['do' => $do, '_token' => csrf_token()] + $this->fields())->assertOk();
        }
        $this->get($this->path($token))->assertOk();
        $this->get($this->path(str_repeat('c', 48)))->assertNotFound();
        // A 419 (the CSRF token is checked outside the testing environment) and a 429 leave no token in the session either.
        $this->app->instance('env', 'staging');
        $this->post($this->path($token), ['do' => 'draft', '_token' => 'old'] + $this->fields())->assertStatus(419);
        $this->app->instance('env', 'testing');
        for ($i = 0; $i < 60; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])->get($this->path($token));
        }
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.90'])->post($this->path($token), ['do' => 'draft', '_token' => csrf_token()] + $this->fields())->assertStatus(429);

        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('/submissions/', $text);
        }
        $this->assertStringNotContainsString($token, json_encode(session()->all()));
        $this->assertSame(url('/conferences/exnext/call'), session('_previous.url'));
    }

    public function test_no_typed_text_is_in_the_session_after_save_preview_errors_419_and_submit(): void
    {
        config(['session.driver' => 'database']);
        Mail::fake();
        [, $token] = $this->makeDraft();
        $marker = 'Zq7Marker';

        $this->act($token, $this->fields(['sub_title' => $marker.' draft']), 'draft')->assertOk();
        $this->act($token, $this->fields(['sub_title' => $marker.' preview']), 'preview')->assertOk();
        $this->act($token, $this->fields(['sub_title' => $marker.' error', 'sub_s0' => '']), 'preview')->assertStatus(422);
        $this->act($token, $this->fields(['sub_title' => $marker.' toolong'.str_repeat('x', 300)]), 'draft')->assertStatus(422);
        $this->app->instance('env', 'staging');
        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old', 'sub_title' => $marker.' expired'])->assertStatus(419)->assertSee($marker.' expired');
        $this->app->instance('env', 'testing');
        $this->act($token, $this->fields(['sub_title' => $marker.' submit']), 'submit')->assertOk();

        $this->assertGreaterThan(0, DB::table('sessions')->count());
        foreach (DB::table('sessions')->get() as $row) {
            $this->assertStringNotContainsString($marker, json_encode($row).base64_decode((string) $row->payload));
        }
        $this->assertStringNotContainsString($marker, json_encode(session()->all()));
    }

    public function test_the_token_is_not_in_a_log_the_cache_keys_or_the_jobs_table(): void
    {
        Log::spy();
        Mail::fake();
        [, $token] = $this->makeDraft();

        $this->get($this->path($token))->assertOk();
        $this->act($token, $this->fields(), 'draft')->assertOk();
        $this->act($token, $this->fields(), 'submit')->assertOk();
        $this->get($this->path(str_repeat('z', 48)))->assertNotFound();

        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        foreach (Schema::getTableListing() as $table) {
            if ($table !== 'submissions') {
                $this->assertStringNotContainsString($token, (string) json_encode(DB::table($table)->get()), $table);
            }
        }
        $store = Cache::getStore();
        $this->assertStringNotContainsString($token, json_encode((new \ReflectionProperty($store, 'storage'))->getValue($store)));
    }

    public function test_a_419_from_the_site_shows_the_text_with_a_fresh_token_and_from_another_site_the_plain_page(): void
    {
        [$row, $token] = $this->makeDraft(['title' => 'Stored title']);
        $this->app->instance('env', 'staging');

        $page = $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old-token', 'sub_title' => 'My long expired title', 'sub_s1' => 'My long expired text'])
            ->assertStatus(419)->assertSee('The page was open for a long time. Your text is still here: please send it again.')
            ->assertSee('My long expired title')->assertSee('My long expired text')->assertSee('name="_token"', false)->assertSee('Save the draft');
        $this->assertStringNotContainsString('old-token', $page->getContent());
        $this->assertStringNotContainsString($token, $page->getContent());
        $this->assertSame('Stored title', $row->fresh()->title);

        // An unknown token gives the 404 page, a closed draft the closed notice, a submitted one the plain 419.
        $this->withSession(['_token' => 'token'])->post($this->path(str_repeat('q', 48)), ['do' => 'draft', '_token' => 'old'])->assertNotFound()->assertSee('This link does not work anymore.');
        $this->travelTo('2027-03-10 04:59:00');
        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old', 'sub_title' => 'Late words'])->assertStatus(419)
            ->assertSee('The deadline has passed. This draft was not submitted.')->assertSee('Late words');
        $this->travelTo('2027-03-02 12:00:00');
        $row->forceFill(['status' => Submission::SUBMITTED, 'reference' => 'EXNEXT-001'])->save();
        $page = $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'old', 'sub_title' => 'Late words'])->assertStatus(419);
        $this->assertStringNotContainsString('Late words', $page->getContent());

        // A post from another site gets the plain page, and none of its words.
        $this->travelTo('2027-03-01 12:00:00');
        $row->forceFill(['status' => Submission::DRAFT, 'reference' => null])->save();
        $page = $this->withSession(['_token' => 'token'])->withHeaders(['Origin' => 'https://elsewhere.example.test'])
            ->post($this->path($token), ['do' => 'draft', '_token' => 'old-token', 'sub_title' => 'Words from elsewhere'])->assertStatus(419);
        $this->assertStringNotContainsString('Words from elsewhere', $page->getContent());
        $this->assertStringNotContainsString('Your text is still here', $page->getContent());
    }

    public function test_the_link_limit_is_60_a_minute_per_network_gets_and_posts_together_and_429_keeps_the_text(): void
    {
        [, $token] = $this->makeDraft();
        $ip = '203.0.113.77';
        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($this->path($token))->assertOk();
            $this->withServerVariables(['REMOTE_ADDR' => $ip])->post($this->path($token), ['do' => 'edit'])->assertOk();
        }

        $page = $this->withServerVariables(['REMOTE_ADDR' => $ip])->post($this->path($token), ['do' => 'draft', 'sub_title' => 'My text after the flood'])->assertStatus(429)
            ->assertSee('Too many tries. Please try again in', false)->assertSee('Your text is still here.')->assertSee('My text after the flood')->assertSee('Save the draft');
        $this->assertSame('no-store, private', $page->headers->get('Cache-Control'));
        $this->assertSame('Too Many Requests', $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($this->path($token))->assertStatus(429)->getContent());
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post($this->path(str_repeat('b', 48)), ['do' => 'draft'])->assertStatus(429);
        $this->assertNotSame('My text after the flood', Submission::sole()->title);
        // Another network is not affected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.78'])->get($this->path($token))->assertOk();
        // Limits are not keyed by the token or the address.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.78'])->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Elsewhere'], ['Origin' => 'https://elsewhere.example.test'])->assertOk();
    }

    public function test_a_429_from_another_site_or_after_the_deadline_or_after_submit(): void
    {
        [$row, $token] = $this->makeDraft();
        $flood = function (string $ip) use ($token) {
            for ($i = 0; $i < 60; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => $ip])->get($this->path($token));
            }
        };

        $this->travelTo('2027-03-10 04:59:00');
        $flood('203.0.113.80');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.80'])->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Late words'])->assertStatus(429)
            ->assertSee('The deadline has passed. This draft was not submitted.')->assertSee('Late words');

        $this->travelTo('2027-03-02 12:00:00');
        $row->forceFill(['status' => Submission::SUBMITTED, 'reference' => 'EXNEXT-001'])->save();
        $flood('203.0.113.81');
        $page = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.81'])->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Words after submit'])->assertStatus(429);
        $this->assertStringNotContainsString('Words after submit', $page->getContent());

        $row->forceFill(['status' => Submission::DRAFT, 'reference' => null])->save();
        $flood('203.0.113.82');
        $page = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.82'])->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Words from elsewhere'])->assertStatus(429);
        $this->assertStringNotContainsString('Words from elsewhere', $page->getContent());
    }

    // Structure

    public function test_the_route_has_the_throttle_and_the_pattern(): void
    {
        foreach (['submissions.private' => 'GET', 'submissions.private.act' => 'POST'] as $name => $method) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains($method, $route->methods());
            $this->assertContains('throttle:submission-link', $route->gatherMiddleware());
            $this->assertSame(SubmissionLink::TOKEN_PATTERN, $route->wheres['token']);
            $this->assertSame('submissions/{token}', $route->uri());
        }
    }

    public function test_the_token_parameters_are_marked_sensitive(): void
    {
        $methods = [
            new ReflectionMethod(SubmissionLink::class, 'find'),
            new ReflectionMethod(SubmissionLink::class, 'url'),
            new ReflectionMethod(SubmissionPageController::class, 'show'),
            new ReflectionMethod(SubmissionPageController::class, 'act'),
            new ReflectionMethod(SubmissionPageController::class, 'submit'),
        ];
        foreach ($methods as $method) {
            $param = collect($method->getParameters())->first(fn ($p) => $p->getName() === 'token');
            $this->assertNotNull($param, $method->class.'::'.$method->name);
            $this->assertCount(1, $param->getAttributes(\SensitiveParameter::class), $method->class.'::'.$method->name);
        }
    }

    public function test_the_controller_never_redirects_or_uses_back(): void
    {
        $source = (string) file_get_contents((new \ReflectionClass(SubmissionPageController::class))->getFileName());
        $code = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $source);

        foreach (['redirect(', 'back(', 'withInput', 'withErrors', 'session(', '->flash(', 'old(', 'Redirect::'] as $needle) {
            $this->assertStringNotContainsString($needle, $code, $needle);
        }
    }

    public function test_a_post_without_csrf_is_refused(): void
    {
        [$row, $token] = $this->makeDraft(['title' => 'Stored title']);
        $this->app->instance('env', 'staging');

        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', 'sub_title' => 'Changed'])->assertStatus(419);
        $this->assertSame('Stored title', $row->fresh()->title);
        $this->withSession(['_token' => 'token'])->post($this->path($token), ['do' => 'draft', '_token' => 'token', 'sub_title' => 'Changed'])->assertOk()->assertSee('Your draft is saved.');
        $this->assertSame('Changed', $row->fresh()->title);
    }

    public function test_a_submitted_link_shows_the_reference_card_and_a_post_changes_nothing(): void
    {
        Mail::fake();
        $token = str_repeat('s', 48);
        $row = Submission::factory()->create(['conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token), 'reference' => 'EXNEXT-005', 'title' => 'A submitted invented title', 'format' => 'poster', 'strand' => 'Technology']);
        $before = DB::table('submissions')->get()->toJson();

        $page = $this->get($this->path($token))->assertOk()->assertSee('Reference number EXNEXT-005 · Poster · Technology')->assertSee('A submitted invented title')
            ->assertDontSee('Save the draft')->assertDontSee('name="sub_title"', false);
        $this->assertSame(1, substr_count($page->getContent(), '<h1'));
        $this->assertStringContainsString('<h2 style="font-size:1.375rem;margin:.25rem 0 1rem">A submitted invented title</h2>', $page->getContent());
        foreach (['draft', 'preview', 'submit', 'edit'] as $do) {
            $this->act($token, $this->fields(['sub_title' => 'A changed title']), $do)->assertOk()->assertSee('Reference number EXNEXT-005')->assertDontSee('A changed title');
        }
        $this->assertSame($before, DB::table('submissions')->get()->toJson());
        Mail::assertNothingSent();
        $this->assertSame('submitted', $row->fresh()->status);
    }

    public function test_exactly_one_h1_and_no_unescaped_output(): void
    {
        [, $token] = $this->makeDraft(['title' => '<script>alert(1)</script> Title']);

        foreach ([$this->get($this->path($token)), $this->act($token, $this->fields(['sub_title' => '<b>bold</b>']), 'preview'),
            $this->act($token, $this->fields(['sub_title' => '<b>bold</b>', 'sub_s0' => '']), 'draft'), $this->get($this->path(str_repeat('a', 48)))] as $response) {
            $this->assertSame(1, substr_count($response->getContent(), '<h1'), $response->getStatusCode());
            $this->assertStringNotContainsString('<script>alert(1)', $response->getContent());
            $this->assertStringNotContainsString('<b>bold</b>', $response->getContent());
        }
        foreach (['submissions/page', 'submissions/invalid', 'conferences/submit/_done', 'conferences/submit/_form', 'conferences/submit/_preview', 'conferences/submit'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/'.$view.'.blade.php')), $view);
        }
    }

    public function test_a_conference_that_is_no_longer_upcoming_shows_the_closed_notice(): void
    {
        [, $token] = $this->makeDraft();
        $this->conference->forceFill(['status' => Conference::PAST])->save();

        $this->get($this->path($token))->assertOk()->assertSee('The deadline has passed. This draft was not submitted.');
        $this->act($token, $this->fields(), 'submit')->assertOk()->assertSee('The deadline has passed.');
        $this->assertSame(Submission::DRAFT, Submission::sole()->status);

        $this->conference->forceFill(['status' => Conference::UPCOMING, 'submissions_on_platform' => false])->save();
        $this->get($this->path($token))->assertOk()->assertSee('The deadline has passed. This draft was not submitted.');
    }

    /** R1-86: another tab sends the draft while this one saves it. The page showed an error, because it had no reference number yet. */
    public function test_a_save_while_another_tab_submits_shows_the_submission(): void
    {
        Mail::fake();
        [$row, $token] = $this->makeDraft();
        $done = false;
        Event::listen(TransactionBeginning::class, function () use (&$done, $row): void {
            if (! $done) {
                $done = true;
                DB::table('submissions')->where('id', $row->id)->update(['status' => Submission::SUBMITTED, 'submitted_at' => now(), 'reference' => 'EXNEXT-001']);
            }
        });

        $this->act($token, ['sub_title' => 'Too late a change'], 'draft')->assertOk()
            ->assertSee('This abstract was submitted already. The changes were not saved.')->assertSee('Reference number EXNEXT-001')->assertDontSee('Too late a change');
        $this->assertTrue($done);
    }
}
