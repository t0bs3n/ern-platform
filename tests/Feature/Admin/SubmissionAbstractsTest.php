<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\AbstractFromSubmission;
use App\Conference\AbstractLists;
use App\Conference\SubmissionForm;
use App\Conference\SubmissionWindow;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Support\MakesAcceptedSubmissions;
use Tests\TestCase;

/** R5-14: accepted submissions become abstract drafts. Time is pinned (1 December 2028). Invented people only. */
class SubmissionAbstractsTest extends TestCase
{
    use MakesAcceptedSubmissions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccepted();
    }

    private function listUrl(): string
    {
        return '/admin/conference/ernc28/submissions';
    }

    public function test_the_card_counts_and_reads_as_written(): void
    {
        $this->actingAs($this->team)->get($this->listUrl())->assertOk()
            ->assertSee('Book of Abstracts')
            ->assertSee('Abstract drafts are made from the accepted submissions. You check and publish them under Abstracts.')
            ->assertSee('0 accepted submissions have no abstract draft yet.')
            ->assertSee('Create abstract drafts from the accepted submissions');

        $this->accepted();
        $this->actingAs($this->team)->get($this->listUrl())->assertSee('1 accepted submission has no abstract draft yet.');

        $this->accepted();
        $this->actingAs($this->admin)->get($this->listUrl())->assertSee('2 accepted submissions have no abstract draft yet.')
            ->assertSee('href="'.url($this->abstractsUrl()).'"', false);
    }

    public function test_the_confirmation_page_counts_and_reads_as_written_and_has_no_button_at_zero(): void
    {
        $page = $this->actingAs($this->team)->get($this->abstractsUrl())->assertOk()
            ->assertSee('Create abstract drafts from the accepted submissions')
            ->assertSee('There is no accepted submission without an abstract draft.')
            ->assertDontSee('Create the abstract drafts')->getContent();
        $this->assertStringNotContainsString('<form method="post"', $page);

        $this->accepted();
        $this->actingAs($this->team)->get($this->abstractsUrl())
            ->assertSee('1 accepted submission has no abstract draft yet.')
            ->assertSee('Each becomes a draft under Abstracts, with the title, the names and institutions of all authors, the text, the keywords and the references. The e-mail address, the reviews, the decisions and the days are not copied. Nothing is public until you publish it.')
            ->assertSee('Create the abstract drafts')->assertSee('Cancel');

        $this->accepted();
        $this->actingAs($this->team)->get($this->abstractsUrl())->assertSee('2 accepted submissions have no abstract draft yet.');
    }

    public function test_only_accepted_and_sent_submissions_are_copied(): void
    {
        $good = $this->accepted(['title' => 'The one that counts']);
        // Not copied: a draft, submitted, a saved but unsent accept, a marked but unsent accept, revising, revised, rejected,
        // and the status "accepted" with a sent decision that is not an accept.
        Submission::factory()->draft()->create(['conference_id' => $this->conference->id, 'title' => 'A draft']);
        $this->accepted(['status' => Submission::SUBMITTED, 'title' => 'Submitted']);
        $this->accepted(['title' => 'Saved, not sent'], false);
        $marked = $this->accepted(['title' => 'Marked, not sent'], false);
        $marked->decisions()->update(['send_requested_at' => now(), 'send_requested_by' => $this->editor->id]);
        $this->accepted(['status' => Submission::REVISING, 'title' => 'Revising'], true, SubmissionDecision::REVISE);
        $this->accepted(['status' => Submission::REVISED, 'title' => 'Revised'], true, SubmissionDecision::REVISE);
        $this->accepted(['status' => Submission::REJECTED, 'title' => 'Rejected'], true, SubmissionDecision::REJECT);
        $this->accepted(['title' => 'Accepted, but the decision says reject'], true, SubmissionDecision::REJECT);
        $this->accepted(['conference_id' => Conference::factory()->upcoming()->create(['name' => 'ERNC29'])->id, 'title' => 'Another conference']);

        $this->assertSame(1, AbstractFromSubmission::count($this->conference, $this->team));
        $this->press()->assertRedirect('/admin/conference/ernc28/abstracts?status=draft')
            ->assertSessionHas('status', 'Created 1 abstract draft. Check each one before you publish it.');

        $this->assertSame(['The one that counts'], ConferenceAbstract::pluck('title')->all());
        $this->assertSame($good->id, Submission::whereNotNull('conference_abstract_id')->value('id'));
        $this->assertSame(1, Submission::whereNotNull('abstract_made_at')->count());
    }

    public function test_each_field_is_mapped(): void
    {
        ConferenceAbstract::factory()->create(['conference_id' => $this->conference->id, 'ref' => 'ERNC28-T777', 'position' => 7]);
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $sections[] = ['heading' => $heading, 'text' => "  Text of section $n.\n\n\n\nSecond paragraph.  "];
        }
        $row = $this->accepted([
            'reference' => 'ERNC28-T010', 'title' => '  A mapped title  ', 'author_name' => 'Mapa Author', 'affiliation' => 'Mapped University (example)',
            'coauthors' => "Bo Li, Other University (example)\n  Ada Lovelace Jr.  \n, Nameless Institute (example)\n\nCy Third, Third College (example), Town",
            'sections' => $sections, 'keywords' => 'Alpha, beta,  ALPHA , , Gamma', 'reference_list' => "First ref (example).\n\n  Second ref (example).  ",
            'format' => 'online', 'strand' => 'Strand X',
        ]);
        $first = $this->accepted(['reference' => 'ERNC28-T002', 'title' => 'Earlier number']);

        $this->press()->assertSessionHas('status', 'Created 2 abstract drafts. Check each one before you publish it.');

        $made = ConferenceAbstract::where('ref', 'ERNC28-T010')->firstOrFail();
        $this->assertSame($this->conference->id, $made->conference_id);
        $this->assertSame('A mapped title', $made->title);
        $this->assertSame('Mapa Author, Mapped University (example); Bo Li, Other University (example); Ada Lovelace Jr.; , Nameless Institute (example); Cy Third, Third College (example), Town', $made->byline);
        $this->assertSame(['Mapa Author', 'Bo Li', 'Ada Lovelace Jr.', 'Cy Third'], $made->authors);
        $expected = [];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $expected[] = ['heading' => $heading, 'text' => "Text of section $n.\n\nSecond paragraph."];
        }
        $this->assertSame($expected, $made->sections);
        $this->assertSame(['Alpha', 'beta', 'Gamma'], $made->keywords);
        $this->assertSame(['First ref (example).', 'Second ref (example).'], $made->references);
        $this->assertSame('online', $made->format);
        $this->assertSame(ConferenceAbstract::DRAFT, $made->status);
        $this->assertNull($made->book_page);
        foreach (ConferenceAbstract::RECORDING_FIELDS as $field) {
            $this->assertEmpty($made->{$field}, $field);
        }
        $this->assertFalse((bool) $made->transcript_checked);

        // Positions: after the existing maximum (7), in the natural order of the reference numbers.
        $this->assertSame(8, ConferenceAbstract::where('ref', 'ERNC28-T002')->value('position'));
        $this->assertSame(9, $made->position);
        $this->assertSame($made->id, $row->fresh()->conference_abstract_id);
        $this->assertSame(ConferenceAbstract::where('ref', 'ERNC28-T002')->value('id'), $first->fresh()->conference_abstract_id);
    }

    public function test_a_submission_accepted_after_a_revision_is_copied_with_its_revised_text(): void
    {
        $row = $this->accepted(['title' => 'Revised title']);
        $row->forceFill(['before_revision' => ['title' => 'The first title', 'sections' => [], 'reference_list' => null, 'keywords' => null], 'revised_at' => now()])->save();
        $row->decisions()->where('result', SubmissionDecision::ACCEPT)->update(['round' => 2]);
        SubmissionDecision::factory()->result(SubmissionDecision::REVISE)->sent()->create(['submission_id' => $row->id, 'round' => 1]);

        $this->press();

        $this->assertSame(['Revised title'], ConferenceAbstract::pluck('title')->all());
        $this->assertStringNotContainsString('first title', json_encode(DB::table('conference_abstracts')->first()));
    }

    public function test_the_abstract_holds_no_address_review_decision_feedback_strand_or_days(): void
    {
        $row = $this->accepted([
            'email' => 'secret.person@example.org', 'strand' => 'Strandzzz Special', 'unavailable_days' => ['2028-12-05'],
        ]);
        $row->decisions()->update(['feedback' => 'FeedbackQuokka for the author']);
        SubmissionReview::factory()->done('accept')->create([
            'submission_id' => $row->id, 'reviewer_id' => User::factory()->create()->id, 'comments' => 'ReviewZebra comment',
        ]);

        $this->press();

        $stored = json_encode(DB::table('conference_abstracts')->get()->all());
        foreach (['secret.person', 'Strandzzz', '2028-12-05', 'FeedbackQuokka', 'ReviewZebra', 'user_id', 'token'] as $word) {
            $this->assertStringNotContainsString($word, $stored, $word);
        }
        $this->assertSame(1, ConferenceAbstract::count());
    }

    public function test_the_abstract_is_a_draft_and_not_public(): void
    {
        $this->accepted(['title' => 'Quiet draft']);
        $this->press();
        $made = ConferenceAbstract::firstOrFail();

        $this->assertSame(ConferenceAbstract::DRAFT, $made->status);
        $this->assertSame(0, ConferenceAbstract::query()->public()->count());
        $this->get('/conferences/ernc28/abstracts/'.$made->id)->assertNotFound();
    }

    public function test_every_field_at_its_limit_fits(): void
    {
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $heading) {
            $sections[] = ['heading' => $heading, 'text' => str_repeat('é', Submission::SECTION_TEXT)];
        }
        $name = fn (string $letter) => str_repeat($letter, AbstractLists::MAX_AUTHOR);
        // A: the longest names. Five co-author lines with names of 120 characters fill 604 of the 650.
        $long = array_map(fn (string $l) => $name($l), ['b', 'c', 'd', 'e', 'f']);
        $coauthorsA = implode("\n", $long);
        $this->assertLessThanOrEqual(Submission::COAUTHORS, mb_strlen($coauthorsA));
        // B: the most lines. 29 lines of 20 characters (with the line breaks 29 * 21 - 1 = 608).
        $coauthorsB = implode("\n", array_map(fn (int $i) => 'Co '.str_pad((string) $i, 2, '0', STR_PAD_LEFT).', Inst (example)', range(1, Submission::COAUTHOR_LINES)));
        $this->assertLessThanOrEqual(Submission::COAUTHORS, mb_strlen($coauthorsB));

        $referencesA = implode("\n", array_merge(array_fill(0, 15, str_repeat('r', Submission::REFERENCE)), [str_repeat('s', 900)]));
        $this->assertLessThanOrEqual(SubmissionForm::REFERENCES_TOTAL, mb_strlen($referencesA));
        $referencesB = implode("\n", array_fill(0, Submission::REFERENCE_LINES, str_repeat('t', 199)));
        $this->assertLessThanOrEqual(SubmissionForm::REFERENCES_TOTAL, mb_strlen($referencesB));
        $keywords = implode(', ', array_map(fn (string $l) => str_repeat($l, Submission::KEYWORD), ['k', 'l', 'm', 'n', 'o']));
        $this->assertLessThanOrEqual(Submission::KEYWORDS, mb_strlen($keywords));

        $common = [
            'title' => str_repeat('T', Submission::TITLE), 'author_name' => $name('a'), 'affiliation' => str_repeat('i', Submission::AFFILIATION),
            'sections' => $sections, 'keywords' => $keywords,
        ];
        $rowA = $this->accepted($common + ['reference' => 'ERNC28-T901', 'coauthors' => $coauthorsA, 'reference_list' => $referencesA]);
        $rowB = $this->accepted($common + ['reference' => 'ERNC28-T902', 'coauthors' => $coauthorsB, 'reference_list' => $referencesB]);

        $this->press()->assertSessionHas('status', 'Created 2 abstract drafts. Check each one before you publish it.');

        foreach (['ERNC28-T901' => 6, 'ERNC28-T902' => 30] as $ref => $authors) {
            $made = ConferenceAbstract::where('ref', $ref)->firstOrFail();
            $this->assertLessThanOrEqual(ConferenceAbstract::BYLINE_MAX, mb_strlen($made->byline));
            $this->assertSame(Submission::TITLE, mb_strlen($made->title));
            $this->assertCount($authors, $made->authors);
            $this->assertCount(6, $made->sections);
            $this->assertSame(Submission::SECTION_TEXT, mb_strlen($made->sections[0]['text']));
            $this->assertCount(5, $made->keywords);
            // The editor of release 4 saves the copy unchanged.
            $this->actingAs($this->team)->put('/admin/conference/ernc28/abstracts/'.$made->id, [
                'title' => $made->title, 'byline' => $made->byline, 'author_names' => implode("\n", $made->authors), 'format' => $made->format,
                'book_page' => '', 'position' => (string) $made->position, 'sections' => $made->sections,
                'keywords' => implode(', ', $made->keywords), 'references' => implode("\n", $made->references),
            ])->assertSessionHasNoErrors()->assertSessionHas('status', 'Saved.');
            $this->assertSame($made->byline, $made->fresh()->byline);
        }
        $this->assertSame(80, count(ConferenceAbstract::where('ref', 'ERNC28-T902')->firstOrFail()->references));
        $this->assertNotNull($rowA->fresh()->conference_abstract_id);
        $this->assertNotNull($rowB->fresh()->conference_abstract_id);
    }

    public function test_a_second_press_copies_nothing_new(): void
    {
        $this->accepted();
        $this->press();
        $this->assertSame(1, ConferenceAbstract::count());
        $logs = ContentLog::count();

        $this->press()->assertRedirect('/admin/conference/ernc28/abstracts?status=draft')
            ->assertSessionHas('status', 'There is no accepted submission without an abstract draft.');
        $this->assertSame(1, ConferenceAbstract::count());
        $this->assertSame($logs, ContentLog::count());
    }

    public function test_an_abstract_deleted_by_an_admin_is_not_made_again(): void
    {
        $row = $this->accepted();
        $this->press();
        $made = ConferenceAbstract::firstOrFail();

        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin)
            ->delete('/admin/conference/ernc28/abstracts/'.$made->id)->assertSessionHasNoErrors();
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertNull($row->fresh()->conference_abstract_id);
        $this->assertNotNull($row->fresh()->abstract_made_at);

        $this->assertSame(0, AbstractFromSubmission::count($this->conference, $this->team));
        $this->press()->assertSessionHas('status', 'There is no accepted submission without an abstract draft.');
        $this->assertSame(0, ConferenceAbstract::count());
    }

    public function test_a_reference_that_exists_is_skipped_counted_and_not_linked(): void
    {
        $taken = $this->accepted(['reference' => 'ERNC28-T050']);
        $this->accepted(['reference' => 'ERNC28-T051']);
        ConferenceAbstract::factory()->create(['conference_id' => $this->conference->id, 'ref' => 'ERNC28-T050', 'title' => 'Already here']);

        $this->press()->assertSessionHas('status', 'Created 1 abstract draft. Check each one before you publish it. 1 skipped: an abstract with the same reference number exists.');

        $this->assertSame(2, ConferenceAbstract::count());
        $this->assertNull($taken->fresh()->conference_abstract_id);
        $this->assertNull($taken->fresh()->abstract_made_at);
        $this->assertSame('Already here', ConferenceAbstract::where('ref', 'ERNC28-T050')->value('title'));
    }

    public function test_a_row_that_does_not_fit_is_skipped_counted_and_not_linked(): void
    {
        // Past the form: 40 co-author lines make 41 authors (at most 30), and a keyword list of 12 words (at most 10).
        $tooMany = $this->accepted(['reference' => 'ERNC28-T060', 'coauthors' => implode("\n", array_map(fn (int $i) => 'Co '.$i, range(1, 40)))]);
        $tooManyWords = $this->accepted(['reference' => 'ERNC28-T061', 'keywords' => implode(', ', range(1, 12))]);
        $this->accepted(['reference' => 'ERNC28-T062']);

        $this->press()->assertSessionHas('status', 'Created 1 abstract draft. Check each one before you publish it. 2 could not be made: the text does not fit an abstract. Add them by hand.');

        $this->assertSame(['ERNC28-T062'], ConferenceAbstract::pluck('ref')->all());
        foreach ([$tooMany, $tooManyWords] as $row) {
            $this->assertNull($row->fresh()->conference_abstract_id);
            $this->assertNull($row->fresh()->abstract_made_at);
        }
    }

    public function test_link_time_and_both_log_lines_are_written_and_hold_ids_only(): void
    {
        $row = $this->accepted(['title' => 'Logged title', 'author_name' => 'Logged Person']);
        $this->press();
        $made = ConferenceAbstract::firstOrFail();

        $this->assertSame($made->id, $row->fresh()->conference_abstract_id);
        $this->assertSame('2028-12-01 12:00:00', $row->fresh()->abstract_made_at->format('Y-m-d H:i:s'));
        $lines = ContentLog::orderBy('id')->get();
        $this->assertSame([['abstract', 'created', $this->team->id, $made->id], ['submission', 'copied', $this->team->id, $row->id]],
            $lines->map(fn ($l) => [$l->kind, $l->action, $l->actor_id, $l->item_id])->all());
        $this->assertStringNotContainsString('Logged', json_encode($lines->toArray()));
    }

    public function test_a_failure_halfway_keeps_nothing(): void
    {
        $this->accepted(['reference' => 'ERNC28-T070']);
        $this->accepted(['reference' => 'ERNC28-T071']);
        $saved = 0;
        Event::listen('eloquent.saving: '.ConferenceAbstract::class, function () use (&$saved) {
            if (++$saved === 2) {
                throw new RuntimeException('Broken on the second abstract.');
            }
        });

        $this->withoutExceptionHandling();
        try {
            $this->press();
            $this->fail('The failure must reach the caller.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Broken on the second abstract.', $failure->getMessage());
        }

        $this->assertSame(2, $saved);
        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame(0, Submission::whereNotNull('conference_abstract_id')->count());
        $this->assertSame(0, Submission::whereNotNull('abstract_made_at')->count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_unique_clash_answers_with_the_sentence_and_keeps_nothing(): void
    {
        $this->accepted(['reference' => 'ERNC28-T080']);
        $this->accepted(['reference' => 'ERNC28-T081']);
        $saved = 0;
        Event::listen('eloquent.creating: '.ConferenceAbstract::class, function () use (&$saved) {
            if (++$saved === 2) {
                throw new UniqueConstraintViolationException('testing', 'insert into conference_abstracts', [], new RuntimeException('Duplicate entry'));
            }
        });

        $this->press()->assertRedirect($this->listUrl())
            ->assertSessionHas('status', 'Someone changed the abstracts in the meantime. Nothing was created. Please try again.');

        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame(0, Submission::whereNotNull('abstract_made_at')->count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_first_query_of_the_transaction_locks_the_submission_rows(): void
    {
        $this->accepted();
        $first = null;
        $waiting = false;
        Event::listen(TransactionBeginning::class, function () use (&$waiting, &$first) {
            $waiting = true;
            $first = null;
        });
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$waiting, &$first) {
            if ($waiting) {
                $first = $query->sql;
                $waiting = false;
            }
        });

        $this->press()->assertSessionHasNoErrors();

        $this->assertNotNull($first);
        $this->assertStringContainsString('from `submissions`', str_replace('"', '`', $first));
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $first);
        }
    }

    public function test_a_withheld_title_is_copied_as_a_draft_without_a_recording(): void
    {
        $this->accepted(['title' => WithheldTalks::TITLES[0]]);

        $this->press()->assertSessionHas('status', 'Created 1 abstract draft. Check each one before you publish it.');

        $made = ConferenceAbstract::firstOrFail();
        $this->assertSame(ConferenceAbstract::DRAFT, $made->status);
        $this->assertFalse($made->showsRecording());
        foreach (ConferenceAbstract::RECORDING_FIELDS as $field) {
            $this->assertEmpty($made->{$field}, $field);
        }
    }

    public function test_deleting_the_submission_keeps_the_abstract(): void
    {
        $row = $this->accepted(['title' => 'Stays after the submission']);
        $this->press();
        $made = ConferenceAbstract::firstOrFail();
        $before = $made->fresh()->getAttributes();

        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($this->admin)
            ->delete('/admin/conference/ernc28/submissions/'.$row->id)->assertSessionHas('status', 'The submission is deleted.');

        $this->assertNull(Submission::find($row->id));
        $this->assertSame($before, $made->fresh()->getAttributes());
    }

    public function test_a_title_with_script_shows_as_text_in_the_abstract_list(): void
    {
        $this->accepted(['title' => 'Plain <script>alert(7)</script> title']);
        $this->press();

        $page = $this->actingAs($this->team)->get('/admin/conference/ernc28/abstracts?status=draft')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(7)', $page);
        $this->assertStringContainsString('&lt;script&gt;alert(7)', $page);
    }

    public function test_the_log_line_text_for_copied(): void
    {
        $row = $this->accepted();
        $this->press();

        $texts = ContentLog::orderBy('id')->get()->map(fn ($line) => LogLines::describe('content', $line))->all();
        $this->assertSame('Made an abstract draft from submission '.$row->id, $texts[1]);
    }

    public function test_the_preview_and_the_abstract_have_the_same_byline(): void
    {
        $row = $this->accepted(['author_name' => 'Same Byline', 'affiliation' => 'Same University (example)', 'coauthors' => "One Two, Same College (example)\nThree Four"]);
        $this->press();

        $shown = SubmissionForm::shownOf($row->fresh(), 500);
        $this->assertSame($shown['byline'], ConferenceAbstract::firstOrFail()->byline);
        $this->assertSame('Same Byline, Same University (example); One Two, Same College (example); Three Four', $shown['byline']);
    }

    public function test_a_row_that_changes_between_the_count_and_the_lock_is_left_alone(): void
    {
        $becomesOwn = $this->accepted(['title' => 'Becomes own']);
        $becomesRevising = $this->accepted(['title' => 'Becomes revising']);
        $stays = $this->accepted(['title' => 'Stays']);
        // The moment after the candidates were read and before the lock is taken: the transaction begins.
        Event::listen(TransactionBeginning::class, function () use ($becomesOwn, $becomesRevising) {
            DB::table('submissions')->where('id', $becomesOwn->id)->update(['user_id' => $this->team->id]);
            DB::table('submissions')->where('id', $becomesRevising->id)->update(['status' => Submission::REVISING]);
        });

        $this->press()->assertSessionHas('status', 'Created 1 abstract draft. Check each one before you publish it.');

        $this->assertSame(['Stays'], ConferenceAbstract::pluck('title')->all());
        $this->assertNull($becomesOwn->fresh()->abstract_made_at);
        $this->assertNull($becomesRevising->fresh()->abstract_made_at);
        $this->assertNotNull($stays->fresh()->abstract_made_at);
    }

    public function test_an_existing_reference_is_matched_without_case_and_trailing_spaces(): void
    {
        $taken = $this->accepted(['reference' => 'ERNC28-T050']);
        $other = $this->accepted(['reference' => 'ERNC28-T051']);
        ConferenceAbstract::factory()->create(['conference_id' => $this->conference->id, 'ref' => 'ernc28-t050 ', 'title' => 'Typed by hand']);

        $this->press()->assertSessionHas('status', 'Created 1 abstract draft. Check each one before you publish it. 1 skipped: an abstract with the same reference number exists.');

        $this->assertNull($taken->fresh()->abstract_made_at);
        $this->assertNotNull($other->fresh()->conference_abstract_id);
        $this->assertSame(2, ConferenceAbstract::count());
    }

    public function test_a_role_lost_mid_request_answers_403_over_http_and_makes_nothing(): void
    {
        $this->accepted();
        Event::listen(TransactionBeginning::class, function () {
            DB::table('user_roles')->where('user_id', $this->team->id)->delete();
        });

        $this->press()->assertForbidden();

        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame(0, Submission::whereNotNull('abstract_made_at')->count());
        $this->assertSame(0, ContentLog::count());
    }
}
