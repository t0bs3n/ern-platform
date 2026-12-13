<?php

namespace Tests\Feature\Mail;

use App\Mail\SubmissionDraftSaved;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

/** R5-04: the link to a saved draft. All names are invented. */
class SubmissionDraftSavedTest extends TestCase
{
    private function mail(string $link = 'https://example.test/submissions/'.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): SubmissionDraftSaved
    {
        return new SubmissionDraftSaved('EXNEXT', 'Tuesday 9 March 2027, 23:59 (Raleigh time)', $link);
    }

    public function test_it_has_the_subject_and_the_fixed_text_in_both_versions(): void
    {
        $mail = $this->mail();

        $mail->assertHasSubject('EXNEXT: your draft is saved');
        foreach (['Hello,', 'A draft abstract for EXNEXT was saved with this e-mail address.', 'Open your draft to continue',
            'The link brings you back to your draft until the deadline on Tuesday 9 March 2027, 23:59 (Raleigh time). Drafts that were not submitted are deleted 30 days after the deadline.',
            'Anyone with this link can change your draft. Do not forward it.', 'If you did not save a draft, ignore this e-mail or write to '.config('ern.conference_email').' and we delete it.',
            'Esports Research Network', 'https://example.test/submissions/'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
        $mail->assertSeeInHtml('Open my draft');
    }

    public function test_it_takes_three_strings_and_is_not_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, $this->mail());
        $parameters = (new \ReflectionClass(SubmissionDraftSaved::class))->getConstructor()->getParameters();
        $this->assertSame(['conference', 'deadline', 'link'], array_map(fn ($p) => $p->getName(), $parameters));
        foreach ($parameters as $parameter) {
            $this->assertSame('string', (string) $parameter->getType());
        }
    }

    public function test_the_plain_text_version_has_no_markup_and_the_link_is_escaped(): void
    {
        $mail = $this->mail('https://example.test/x?a=1&b=<b>2</b>');

        $this->assertSame('mail.submission-draft-saved', $mail->content()->view);
        $this->assertSame('mail.submission-draft-saved-text', $mail->content()->text);
        $this->assertStringNotContainsString('<b>2</b>', $mail->render());
        $this->assertStringContainsString('&lt;b&gt;2&lt;/b&gt;', $mail->render());
        $text = view('mail.submission-draft-saved-text', ['conference' => 'EXNEXT', 'deadline' => 'a day', 'link' => 'https://example.test/x', 'team' => 'ernc@example.test'])->render();
        $this->assertStringNotContainsString('<', $text);
        foreach (['submission-draft-saved', 'submission-draft-saved-text'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/mail/'.$view.'.blade.php')));
        }
    }
}
