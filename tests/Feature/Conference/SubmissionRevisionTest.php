<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionForm;
use App\Conference\SubmissionRevision;
use App\Conference\SubmissionWindow;
use App\Mail\RevisionReceived;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesRevisions;
use Tests\TestCase;

/**
 * R5-12: the revision by the author, through the private link. The clock stands at 1 April 2027, 12:00 in New York; the date for
 * revisions is 15 April 2027. Invented data only.
 */
class SubmissionRevisionTest extends TestCase
{
    use MakesRevisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRevisions();
        Mail::fake();
    }

    private function path(string $token): string
    {
        return '/submissions/'.$token;
    }

    public function test_the_revising_page_shows_the_button_and_the_due_date(): void
    {
        [$row, $token] = $this->makeRevising();

        $page = $this->get($this->path($token))->assertOk()
            ->assertSee('Revisions requested')->assertSee('The revised abstract is due on 15 April 2027.')
            ->assertSee('Revise the abstract');
        $html = $page->getContent();
        $this->assertStringNotContainsString($token, $html);
        $this->assertSame(2, substr_count($html, '<form'));
        $this->assertDoesNotMatchRegularExpression('/<form[^>]*action="[^"]*submissions\/[A-Za-z0-9]{48}/', $html);
        $this->assertStringContainsString('name="do" value="revise"', $html);
        $this->assertStringNotContainsString('The date for the revision has passed', $html);
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
    }

    public function test_the_button_opens_the_filled_form_with_name_and_address_as_text_and_no_draft_button(): void
    {
        [$row, $token] = $this->makeRevising();

        $page = $this->act($token, [], 'revise')->assertOk()
            ->assertSee('You are revising '.$row->reference)->assertSee('Change the text where the editor asked for it, then submit the revision.')
            ->assertSee('The revised abstract is due on 15 April 2027. Fields marked with', false)
            ->assertSee('Preview the revision')->assertSee('The first invented title')->assertSee('The first text of Methods.')
            ->assertSee('To change the name or the e-mail address, write to '.config('ern.conference_email').' and name your reference number.')
            ->assertSee('Wren Reviser')->assertSee($row->email)
            ->assertDontSee('Save the draft')->assertDontSee('Save as a draft')->assertDontSee('Preview and submit');
        $html = $page->getContent();
        $this->assertStringNotContainsString('name="sub_name"', $html);
        $this->assertStringNotContainsString('name="sub_email"', $html);
        $this->assertStringNotContainsString($token, $html);
        $this->assertStringNotContainsString('Lost the link?', $html);
        $this->assertStringContainsString('Questions?', $html);
        // Both boxes must be ticked again.
        $this->assertMatchesRegularExpression('/id="f-sub_registration"(?![^>]*checked)/', $html);
        $this->assertMatchesRegularExpression('/id="f-sub_agreed"(?![^>]*checked)/', $html);
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
        $this->assertNull($row->fresh()->before_revision);
    }

    public function test_preview_stores_nothing_sends_nothing_and_back_to_edit_keeps_the_text(): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();

        $preview = $this->act($token, $this->revisionFields(), 'revision-preview')->assertOk()
            ->assertSee('Check your revised abstract. This is how the final editor will see it.')
            ->assertSee('The revised invented title')->assertSee('Not submitted yet.')->assertSee('Submit the revision')->assertSee('Back to edit');
        $this->assertStringNotContainsString('name="sub_name"', $preview->getContent());
        $this->assertStringNotContainsString('name="sub_email"', $preview->getContent());
        $this->assertStringContainsString('name="do" value="revision-submit"', $preview->getContent());

        $this->act($token, $this->revisionFields(), 'revision-edit')->assertOk()
            ->assertSee('The revised invented title')->assertSee('The revised invented methods with the sponsors named.')->assertSee('Preview the revision');

        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
    }

    public function test_submit_stores_the_text_keeps_the_first_version_and_the_old_link(): void
    {
        [$row, $token] = $this->makeRevising();
        $old = $row->fresh();
        $kept = $this->untouched($row);

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();

        $new = $row->fresh();
        $this->assertSame(Submission::REVISED, $new->status);
        $this->assertSame('2027-04-01 16:00:00', $new->revised_at->format('Y-m-d H:i:s'));
        $this->assertSame('The revised invented title', $new->title);
        $this->assertSame('talk', $new->format);
        $this->assertSame('Business and markets', $new->strand);
        $this->assertSame('The revised invented methods with the sponsors named.', $new->sectionText('Methods'));
        $this->assertSame('revised, new, text', $new->keywords);
        $this->assertSame($kept, $this->untouched($row));

        $first = $new->firstVersion();
        $this->assertTrue($first['extended']);
        $this->assertSame($old->title, $first['title']);
        $this->assertSame('poster', $first['format']);
        $this->assertSame('Technology', $first['strand']);
        $this->assertSame('First University (example)', $first['affiliation']);
        $this->assertSame('Bo Beispiel, Other University (example)', $first['coauthors']);
        $this->assertSame($old->reference_list, $first['reference_list']);
        $this->assertSame('first, old, text', $first['keywords']);
        $this->assertSame(['2027-11-09'], $first['unavailable_days']);
        $this->assertSame(array_column($old->sections, 'text'), array_column($first['sections'], 'text'));
        $this->assertSame(SubmissionWindow::HEADINGS, array_column($first['sections'], 'heading'));

        // The old link still works and now says "Revision received".
        $this->get($this->path($token))->assertOk()->assertSee('Revision received')
            ->assertSee('Thank you. The editor checks the revised abstract. You hear from us by e-mail.')->assertDontSee('Revise the abstract');
    }

    public function test_the_done_card_uses_the_words_of_the_mockup_and_sends_one_mail_to_the_stored_address(): void
    {
        [$row, $token] = $this->makeRevising();

        $page = $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk()
            ->assertSee('Thank you, your revision is received')->assertSee('The revised invented title')
            ->assertSee('Presentation, in person')->assertSee('Business and markets')->assertSee('Reference number '.$row->reference)
            ->assertSee('We sent a confirmation to')->assertSee($row->email)->assertSee('Your submission page keeps the same link.')
            ->assertSee('Open my submission page');
        $html = $page->getContent();
        $this->assertStringNotContainsString($token, $html);
        $this->assertMatchesRegularExpression('/<form method="GET">\s*<button/', $html);
        $this->assertSame(1, substr_count($html, '<h1'));

        Mail::assertSent(RevisionReceived::class, 1);
        Mail::assertSent(RevisionReceived::class, fn (RevisionReceived $mail) => $mail->hasTo($row->email) && ! $mail->hasCc($row->email)
            && $mail->conference === 'EXNEXT' && $mail->reference === $row->reference
            && count($mail->to) === 1 && $mail->cc === [] && $mail->bcc === []);
        Mail::assertNothingQueued();
    }

    public function test_a_posted_address_name_status_reference_user_conference_and_first_copy_are_ignored(): void
    {
        [$row, $token] = $this->makeRevising();
        $kept = $this->untouched($row);
        $other = Conference::factory()->upcoming()->create();

        $this->act($token, $this->revisionFields([
            'sub_email' => 'thief@example.test', 'sub_name' => 'Another Person', 'status' => 'accepted', 'reference' => 'ZZZ-999', 'user_id' => User::factory()->create()->id,
            'conference_id' => $other->id, 'before_revision' => '{"title":"forged"}', 'token_hash' => str_repeat('a', 64), 'revised_at' => '2020-01-01',
        ]), 'revision-submit')->assertOk();

        $new = $row->fresh();
        $this->assertSame($kept, $this->untouched($row));
        $this->assertSame('Wren Reviser', $new->author_name);
        $this->assertSame(Submission::REVISED, $new->status);
        $this->assertSame('The first invented title 1', $new->firstVersion()['title']);
        $this->assertNotSame('2020-01-01', $new->revised_at->format('Y-m-d'));
        Mail::assertSent(RevisionReceived::class, fn (RevisionReceived $mail) => $mail->hasTo($row->email) && ! $mail->hasTo('thief@example.test'));
    }

    public function test_a_members_row_is_treated_the_same_whoever_is_signed_in(): void
    {
        $member = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
        [$row, $token] = $this->makeRevising(user: $member);
        $kept = $this->untouched($row);
        $stranger = User::factory()->create();

        $this->act($token, [], 'revise', $stranger)->assertOk()->assertSee('Mia Member')->assertSee($member->email);
        $this->act($token, $this->revisionFields(['sub_name' => 'Intruder', 'sub_email' => 'in@example.test']), 'revision-submit', $stranger)->assertOk();

        $this->assertSame($kept, $this->untouched($row));
        $this->assertSame(Submission::REVISED, $row->fresh()->status);
        Mail::assertSent(RevisionReceived::class, fn (RevisionReceived $mail) => $mail->hasTo($member->email));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function refusals(): array
    {
        return [
            'no title' => [['sub_title' => ''], 'This field is needed.'],
            'no strand' => [['sub_strand' => ''], 'Please choose one.'],
            'no format' => [['sub_format' => ''], 'Please choose one.'],
            'no affiliation' => [['sub_affiliation' => ''], 'This field is needed.'],
            'no section' => [['sub_s3' => ''], 'Every abstract has this section.'],
            'two keywords' => [['sub_keywords' => 'one, two'], 'Enter three to five keywords, separated by commas.'],
            'registration box' => [['sub_registration' => ''], 'Please confirm this.'],
            'co-authors box' => [['sub_agreed' => ''], 'Please confirm this.'],
            'unknown day' => [['sub_days' => ['2030-01-01']], 'Please choose one.'],
        ];
    }

    #[DataProvider('refusals')]
    public function test_the_full_rules_apply_and_every_refusal_keeps_the_text(array $change, string $message): void
    {
        [$row, $token] = $this->makeRevising();
        $before = $row->fresh()->getAttributes();

        foreach (['revision-preview', 'revision-submit'] as $do) {
            $this->act($token, $this->revisionFields($change + ['sub_title' => 'A typed title to keep']), $do)->assertStatus(422)
                ->assertSee($message)->assertSee('Not sent.')->assertSee('The revised invented methods with the sponsors named.')
                ->assertSee('You are revising '.$row->reference)->assertSee('Preview the revision');
        }
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_the_word_limit_is_exact(): void
    {
        [$row, $token] = $this->makeRevising();
        $limit = (int) $this->conference->submission_word_limit;
        // The last section is filled with as many words as are needed to reach the limit exactly.
        $base = $this->revisionFields(['sub_s0' => 'x', 'sub_s1' => 'x', 'sub_s2' => 'x', 'sub_s3' => 'x', 'sub_s4' => 'x', 'sub_s5' => '', 'sub_references' => '']);
        $counted = SubmissionForm::wordCount($base);
        $filler = fn (int $n) => trim(str_repeat('word ', $n));

        $atLimit = $base;
        $atLimit['sub_s5'] = $filler($limit - $counted);
        $this->assertSame($limit, SubmissionForm::wordCount($atLimit));
        $this->act($token, $atLimit, 'revision-preview')->assertOk()->assertSee('Submit the revision');

        $over = $base;
        $over['sub_s5'] = $filler($limit - $counted + 1);
        $this->act($token, $over, 'revision-preview')->assertStatus(422)->assertSee('The abstract has '.($limit + 1).' words. The limit is '.$limit.', including references.');
        $this->act($token, $over, 'revision-submit')->assertStatus(422);
        $this->assertSame(Submission::REVISING, $row->fresh()->status);
    }

    public function test_an_identical_double_click_shows_the_done_card_again_with_one_mail_and_the_first_copy(): void
    {
        [$row, $token] = $this->makeRevising();

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();
        $first = $row->fresh();
        $this->travel(5)->minutes();
        $this->act($token, $this->revisionFields(['sub_registration' => '']), 'revision-submit')->assertOk()
            ->assertSee('Thank you, your revision is received');

        $second = $row->fresh();
        $this->assertSame($first->revised_at->getTimestamp(), $second->revised_at->getTimestamp());
        $this->assertSame($first->firstVersion(), $second->firstVersion());
        $this->assertSame('The first invented title 1', $second->firstVersion()['title']);
        Mail::assertSent(RevisionReceived::class, 1);
    }

    public function test_a_second_tab_with_other_text_is_not_stored_and_is_shown_read_only(): void
    {
        [$row, $token] = $this->makeRevising();

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();
        $first = $row->fresh();
        $page = $this->act($token, $this->revisionFields(['sub_title' => 'A second typed title']), 'revision-submit')->assertOk()
            ->assertSee('Your revision was received already. Nothing was changed.')->assertSee('A second typed title')
            ->assertSee('Your text is still here, so that you can copy it. Nothing was stored.')->assertDontSee('Thank you, your revision is received')
            ->assertDontSee('The date for the revision has passed');
        $this->assertStringNotContainsString('<textarea', $page->getContent());

        $this->assertSame('The revised invented title', $row->fresh()->title);
        $this->assertSame($first->firstVersion(), $row->fresh()->firstVersion());
        Mail::assertSent(RevisionReceived::class, 1);
    }

    public function test_a_failing_confirmation_logs_id_kind_and_class_only_and_the_revision_stays_stored(): void
    {
        Log::spy();
        [$row, $token] = $this->makeRevising();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp password hunter2 refused for wren@example.test'));

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk()->assertSee('Thank you, your revision is received');

        $this->assertSame(Submission::REVISED, $row->fresh()->status);
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($row) {
            return $context === ['submission' => $row->id, 'kind' => 'revision', 'error' => \RuntimeException::class]
                && ! str_contains($message.json_encode($context), 'hunter2') && ! str_contains($message.json_encode($context), 'example.test');
        });
    }

    public function test_the_revision_writes_no_content_log_line(): void
    {
        [, $token] = $this->makeRevising();
        $logs = DB::table('content_log')->count();

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();

        $this->assertSame($logs, DB::table('content_log')->count());
    }

    public function test_a_script_in_the_text_shows_as_text_and_there_is_one_h1(): void
    {
        [, $token] = $this->makeRevising();
        $fields = $this->revisionFields(['sub_title' => 'Title <script>alert(1)</script>', 'sub_s0' => 'Text <img src=x onerror=alert(2)>']);

        foreach (['revision-preview', 'revision-edit', 'revision-submit'] as $do) {
            $html = $this->act($token, $fields, $do)->getContent();
            $this->assertStringNotContainsString('<script>alert(1)', $html);
            $this->assertStringNotContainsString('<img src=x', $html);
            $this->assertSame(1, substr_count($html, '<h1'), $do);
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $this->act($token, $fields, 'revision-preview')->getContent());
    }

    public function test_no_token_or_typed_text_is_in_the_session_a_log_the_cache_or_the_jobs(): void
    {
        config(['session.driver' => 'database']);
        Log::spy();
        [, $token] = $this->makeRevising();
        $marker = 'Zq7RevMarker';

        $this->get($this->path($token))->assertOk();
        $this->act($token, [], 'revise')->assertOk();
        $this->act($token, $this->revisionFields(['sub_title' => $marker.' preview']), 'revision-preview')->assertOk();
        $this->act($token, $this->revisionFields(['sub_title' => $marker.' error', 'sub_s0' => '']), 'revision-submit')->assertStatus(422);
        $this->act($token, $this->revisionFields(['sub_title' => $marker.' submit']), 'revision-submit')->assertOk();

        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString($marker, $text);
            $this->assertStringNotContainsString('/submissions/', $text);
        }
        foreach (['info', 'debug', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        foreach (Schema::getTableListing() as $table) {
            if (! in_array(Str::afterLast($table, '.'), ['submissions', 'sessions'], true)) {
                $this->assertStringNotContainsString($token, (string) json_encode(DB::table($table)->get()), $table);
                $this->assertStringNotContainsString($marker, (string) json_encode(DB::table($table)->get()), $table);
            }
        }
        $store = Cache::getStore();
        $this->assertStringNotContainsString($token, json_encode((new \ReflectionProperty($store, 'storage'))->getValue($store)));
    }

    public function test_the_three_headers_are_on_the_revision_pages(): void
    {
        [, $token] = $this->makeRevising();
        $this->app['env'] = 'production';

        foreach ([$this->get($this->path($token)), $this->post($this->path($token), ['do' => 'revise'])] as $response) {
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
            $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        }
    }

    public function test_the_revision_does_not_depend_on_the_submission_switch_or_the_deadline(): void
    {
        $this->conference->forceFill(['submissions_on_platform' => false])->save();
        [$row, $token] = $this->makeRevising();

        $this->act($token, [], 'revise')->assertOk()->assertSee('Preview the revision');
        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk()->assertSee('Thank you, your revision is received');
        $this->assertSame(Submission::REVISED, $row->fresh()->status);
    }

    public function test_the_snapshot_is_the_locked_row_and_reads_back_in_a_fixed_order_after_a_reload(): void
    {
        [$row, $token] = $this->makeRevising(['reference_list' => null, 'coauthors' => null, 'unavailable_days' => null]);

        $this->act($token, $this->revisionFields(), 'revision-submit')->assertOk();

        $first = Submission::query()->find($row->id)->firstVersion();
        $this->assertSame(['title', 'sections', 'reference_list', 'keywords', 'format', 'strand', 'affiliation', 'coauthors', 'unavailable_days', 'extended'], array_keys($first));
        $this->assertNull($first['reference_list']);
        $this->assertNull($first['coauthors']);
        $this->assertNull($first['unavailable_days']);
        $this->assertTrue($first['extended']);
        foreach ($first['sections'] as $section) {
            $this->assertSame(['heading', 'text'], array_keys($section));
        }
    }

    public function test_changed_parts_name_what_the_author_changed(): void
    {
        [$row, $token] = $this->makeRevising();

        $this->act($token, $this->revisionFields(['sub_title' => 'The first invented title 1', 'sub_format' => 'poster', 'sub_strand' => 'Technology', 'sub_affiliation' => 'First University (example)',
            'sub_coauthors' => "Bo Beispiel, Other University (example)\r\n", 'sub_s0' => 'The first text of Introduction.', 'sub_s1' => 'The first text of Purpose.',
            'sub_s2' => 'Changed methods.', 'sub_s3' => 'The first text of Results.', 'sub_s4' => 'The first text of Practical Implications.', 'sub_s5' => 'The first text of Conclusion.',
            'sub_references' => 'Author, A. (2020). The first invented article. Journal of Invented Studies (example), 1(1), 1-10.', 'sub_keywords' => 'first, old, text', 'sub_days' => ['2027-11-09']]), 'revision-submit')->assertOk();

        $this->assertSame(['Methods'], SubmissionRevision::changedParts($row->fresh()));
    }

    /** R1-83: the team can empty the list of strands after the call. A revision keeps the strand it was sent in with. */
    public function test_a_revision_keeps_its_strand_when_the_list_was_changed_or_emptied(): void
    {
        foreach ([[], ['Another strand']] as $strands) {
            [$row, $token] = $this->makeRevising();
            $row->conference->forceFill(['submission_strands' => $strands])->save();
            $fields = $this->revisionFields(['sub_strand' => $row->strand]);

            $this->act($token, $fields, 'revision-edit')->assertOk()->assertSee('<option value="'.$row->strand.'" selected', false);
            $this->act($token, $this->revisionFields(['sub_strand' => 'Never offered']), 'revision-submit')->assertStatus(422);
            $this->act($token, $fields, 'revision-preview')->assertOk();
            $this->act($token, $fields, 'revision-submit')->assertOk();

            $this->assertSame(Submission::REVISED, $row->fresh()->status);
            $this->assertSame($row->strand, $row->fresh()->strand);
        }
    }
}
