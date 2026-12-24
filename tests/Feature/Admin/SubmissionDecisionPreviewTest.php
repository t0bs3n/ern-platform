<?php

namespace Tests\Feature\Admin;

use App\Conference\AuthorStatus;
use App\Mail\SubmissionDecided;
use App\Models\SubmissionDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: the preview of the e-mail to the author, and the e-mail class that R5-11 will send. Time is pinned. */
class SubmissionDecisionPreviewTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    private const LINK = 'https://example.test/submissions/AbCdEf0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
        $this->finished(null, 'accept', 'Reviewer Secret Wombat words.');
    }

    private function box(string $html): string
    {
        $this->assertSame(1, preg_match('/<div class="x-mail".*?<\/div>\s*<\/div>/s', $html, $found));

        return $found[0];
    }

    public function test_the_preview_shows_the_address_line_the_subject_and_the_fixed_text(): void
    {
        $this->save($this->editor, ['result' => 'accept', 'feedback' => 'Distinct Feedback Okapi.'])->assertSessionHasNoErrors();

        $box = $this->box($this->page());

        foreach ([
            'Preview of the e-mail to the author',
            'To:</strong> Gwendolyn Marsh-Quill, corresponding author',
            'Subject:</strong> ERNC28: decision on your abstract '.$this->submission->reference,
            'The final editor has decided on your abstract '.$this->submission->reference.' for ERNC28.',
            'Decision: Accepted.',
            'Read the feedback from the editor on your submission page:',
            '[A new private link to the submission page, made when the e-mail is sent]',
            'This link replaces the one you had before. Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.',
        ] as $text) {
            $this->assertStringContainsString($text, $box);
        }
        $this->assertStringNotContainsString('revised abstract is due', $box);
    }

    public function test_the_box_holds_no_feedback_no_reviewer_text_no_title_and_no_address(): void
    {
        $this->save($this->editor, ['result' => 'accept', 'feedback' => 'Distinct Feedback Okapi.'])->assertSessionHasNoErrors();
        $html = $this->page();

        $box = $this->box($html);
        foreach (['Distinct Feedback Okapi', 'Reviewer Secret Wombat', 'Zebrafish', 'gwendolyn.secret@example.org', 'Reviewer 1'] as $text) {
            $this->assertStringNotContainsString($text, $box);
        }
        // The feedback itself is shown above the box, as the editor wrote it.
        $this->assertStringContainsString('Distinct Feedback Okapi.', $html);
        $this->assertStringNotContainsString('gwendolyn.secret@example.org', $html);
    }

    public function test_revisions_requested_shows_the_due_date_and_the_word_the_author_reads(): void
    {
        $this->save($this->editor, ['result' => 'revise', 'feedback' => 'Add the numbers.'])->assertSessionHasNoErrors();

        $box = $this->box($this->page());

        $this->assertStringContainsString('Decision: Revisions requested. The revised abstract is due on 15 January 2029.', $box);
    }

    public function test_rejection_uses_the_word_not_accepted_and_no_feedback_changes_the_sentence(): void
    {
        $this->save($this->editor, ['result' => 'reject', 'feedback' => ''])->assertSessionHasNoErrors();

        $box = $this->box($this->page());

        $this->assertStringContainsString('Decision: Not accepted.', $box);
        $this->assertStringContainsString('Your submission page shows the decision:', $box);
        $this->assertStringNotContainsString('Read the feedback from the editor', $box);
    }

    public function test_the_words_the_author_reads_are_the_words_of_the_author_status(): void
    {
        $this->assertSame(
            ['accept' => AuthorStatus::LABELS['accepted'], 'revise' => AuthorStatus::LABELS['revise'], 'reject' => AuthorStatus::LABELS['rejected']],
            SubmissionDecision::AUTHOR_WORDS,
        );
    }

    public function test_the_html_and_the_text_version_hold_the_fixed_text_only(): void
    {
        $mail = new SubmissionDecided('ERNC28', 'ERNC28-007', 'Revisions requested', '15 January 2029', true, self::LINK);
        $html = $mail->render();
        $text = view('mail.submission-decided-text', ['conference' => 'ERNC28', 'reference' => 'ERNC28-007', 'result' => 'Revisions requested', 'due' => '15 January 2029', 'hasFeedback' => true, 'link' => self::LINK])->render();

        foreach ([$html, $text] as $body) {
            foreach (['The final editor has decided on your abstract ERNC28-007 for ERNC28.', 'Decision: Revisions requested. The revised abstract is due on 15 January 2029.', 'Read the feedback from the editor on your submission page:', self::LINK, 'Esports Research Network'] as $sentence) {
                $this->assertStringContainsString($sentence, $body);
            }
            foreach (['Zebrafish', 'Gwendolyn', 'Distinct Feedback', 'Reviewer', 'gwendolyn.secret', '@example.org'] as $word) {
                $this->assertStringNotContainsString($word, $body);
            }
        }
        $this->assertSame('ERNC28: decision on your abstract ERNC28-007', $mail->envelope()->subject);
        $this->assertStringContainsString('<a href="'.self::LINK.'">', $html);
    }

    public function test_the_class_takes_strings_and_a_flag_and_never_the_submission(): void
    {
        $parameters = (new \ReflectionClass(SubmissionDecided::class))->getConstructor()->getParameters();

        foreach ($parameters as $parameter) {
            $this->assertContains((string) $parameter->getType(), ['string', '?string', 'bool'], $parameter->getName());
        }
    }

    public function test_the_preview_is_the_e_mail_body_except_for_the_link(): void
    {
        $this->save($this->editor, ['result' => 'revise', 'feedback' => 'Add the numbers.'])->assertSessionHasNoErrors();
        $data = ['conference' => 'ERNC28', 'reference' => (string) $this->submission->reference, 'result' => 'Revisions requested', 'due' => '15 January 2029', 'hasFeedback' => true];
        $preview = view('mail._submission-decided-body', $data + ['link' => null])->render();
        $mail = (new SubmissionDecided('ERNC28', (string) $this->submission->reference, 'Revisions requested', '15 January 2029', true, self::LINK))->render();

        $this->assertStringContainsString($preview, $this->page());
        $this->assertStringContainsString(view('mail._submission-decided-body', $data + ['link' => self::LINK])->render(), $mail);
        $withoutLink = fn (string $body) => preg_replace('/<p[^>]*>(\[A new private link[^<]*|<a href[^<]*<\/a>)<\/p>/', '', $body);
        $this->assertSame($withoutLink($preview), $withoutLink(view('mail._submission-decided-body', $data + ['link' => self::LINK])->render()));
    }

    public function test_a_sent_decision_is_titled_what_the_author_received_and_has_no_buttons(): void
    {
        SubmissionDecision::factory()->sent()->create(['submission_id' => $this->submission->id, 'decided_by' => $this->editor->id]);

        $html = $this->page();

        $this->assertStringContainsString('sent on 1 December 2028', $html);
        $this->assertStringContainsString('What the author received', $html);
        $this->assertStringNotContainsString('Change the decision', $html);
        $this->assertStringNotContainsString('Save the decision', $html);
    }
}
