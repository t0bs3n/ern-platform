<?php

namespace Tests\Feature\Admin;

use App\Conference\DecisionSender;
use App\Models\SubmissionDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SendsDecisions;
use Tests\TestCase;

/** R5-11: what the sent e-mail says. A fixed text: nothing typed by anybody is repeated. */
class SubmissionDecidedSendContentTest extends TestCase
{
    use RefreshDatabase;
    use SendsDecisions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSending();
        $this->finished(null, 'accept', 'Reviewer Secret Wombat words.');
    }

    /** @return array<string, mixed> */
    private function body(SubmissionDecision $row, ?string $link): array
    {
        $mail = DecisionSender::mailFor($this->conference, $this->submission, $row, $link);

        return ['conference' => $mail->conference, 'reference' => $mail->reference, 'result' => $mail->result, 'due' => $mail->due, 'hasFeedback' => $mail->hasFeedback, 'link' => $mail->link];
    }

    public function test_the_e_mail_holds_no_title_feedback_reviewer_word_or_name(): void
    {
        $row = $this->saved('revise', null, ['feedback' => 'Distinct Feedback Okapi <script>alert(2)</script>']);

        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();

        $message = $this->transport->messages[0];
        foreach (['html', 'text', 'subject'] as $part) {
            foreach (['Zebrafish', 'Okapi', 'Wombat', 'Gwendolyn', 'Marsh-Quill', 'Edda', 'Editorial', 'script', 'alert(', 'Example University'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $message[$part], $part.' holds '.$forbidden);
            }
        }
        // The one place the address is: the address line of the envelope, never the body.
        $this->assertStringNotContainsString('gwendolyn.secret', $message['html'].$message['text']);
        $this->assertStringContainsString($this->submission->reference, $message['text']);
        $this->assertStringContainsString('Decision: Revisions requested. The revised abstract is due on 15 January 2029.', $message['text']);
        $this->assertStringContainsString('Read the feedback from the editor on your submission page:', $message['text']);
        $this->assertNotNull($row->fresh()->sent_at);
    }

    public function test_without_feedback_the_other_sentence_is_sent(): void
    {
        $this->saved('reject', null, ['feedback' => null]);

        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();

        $this->assertStringContainsString('Your submission page shows the decision:', $this->transport->messages[0]['text']);
        $this->assertStringContainsString('Decision: Not accepted.', $this->transport->messages[0]['text']);
    }

    public function test_the_sent_e_mail_is_the_preview_except_for_the_link(): void
    {
        $row = $this->saved('accept', null, ['feedback' => 'Distinct Feedback Okapi.']);
        $page = $this->page();
        $this->assertStringContainsString(trim(view('mail._submission-decided-body', $this->body($row, null))->render()), $page);

        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();

        $link = $this->linkOf();
        $this->assertNotNull($link);
        $sent = $this->transport->messages[0];
        $this->assertStringContainsString(trim(view('mail._submission-decided-body', $this->body($row->fresh(), $link))->render()), $sent['html']);
        $this->assertSame('ERNC28: decision on your abstract '.$this->submission->reference, $sent['subject']);
        // The same text with the link taken out of both.
        $withoutLink = fn (string $text) => preg_replace('~https?://\S+/submissions/[A-Za-z0-9]{48}~', 'LINK', $text);
        $this->assertStringContainsString('LINK', $withoutLink($sent['text']));
        $this->assertSame(1, preg_match_all('~/submissions/~', $sent['text']));
    }

    public function test_the_link_is_on_the_configured_host(): void
    {
        config(['app.url' => 'https://site.example.test']);
        $this->saved('accept');

        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();

        $this->assertStringStartsWith('https://site.example.test/submissions/', (string) $this->linkOf());
    }
}
