<?php

namespace Tests\Feature\Mail;

use App\Mail\SubmissionReceived;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

/** R5-03: the confirmation of a submitted abstract. All names are invented. */
class SubmissionReceivedTest extends TestCase
{
    private function mail(string $link = 'https://example.test/submissions/'.'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'): SubmissionReceived
    {
        return new SubmissionReceived('EXNEXT', 'EXNEXT-007', $link);
    }

    public function test_it_has_the_subject_and_the_fixed_text_in_both_versions(): void
    {
        $mail = $this->mail();

        $mail->assertHasSubject('EXNEXT: your abstract EXNEXT-007 is submitted');
        foreach (['Hello,', 'An abstract for EXNEXT was submitted with this e-mail address. Its reference number is EXNEXT-007.', 'Open your submission page to follow the review',
            'Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.', 'If you did not submit an abstract', config('ern.conference_email'), 'Esports Research Network'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
        $mail->assertSeeInHtml('Open my submission page');
    }

    public function test_it_takes_three_strings_and_is_not_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, $this->mail());
        $parameters = (new \ReflectionClass(SubmissionReceived::class))->getConstructor()->getParameters();
        $this->assertSame(['conference', 'reference', 'link'], array_map(fn ($p) => $p->getName(), $parameters));
        foreach ($parameters as $parameter) {
            $this->assertSame('string', (string) $parameter->getType());
        }
    }

    public function test_the_plain_text_version_has_no_markup(): void
    {
        $mail = $this->mail();

        $this->assertSame('mail.submission-received', $mail->content()->view);
        $this->assertSame('mail.submission-received-text', $mail->content()->text);
        $text = view('mail.submission-received-text', ['conference' => 'EXNEXT', 'reference' => 'EXNEXT-007', 'link' => 'https://example.test/x', 'team' => 'ernc@example.test'])->render();
        $this->assertStringNotContainsString('<', $text);
        $this->assertStringContainsString('https://example.test/x', $text);
    }

    public function test_the_link_is_escaped_in_both_versions_and_the_views_have_no_raw_output(): void
    {
        $mail = $this->mail('https://example.test/x?a=1&b=<b>2</b>');

        $this->assertStringNotContainsString('<b>2</b>', $mail->render());
        $this->assertStringContainsString('&lt;b&gt;2&lt;/b&gt;', $mail->render());
        foreach (['submission-received', 'submission-received-text'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/mail/'.$view.'.blade.php')));
        }
    }

    public function test_the_member_page_version_has_no_private_link_and_names_the_member_area(): void
    {
        $page = 'https://example.test/submissions/mine/12';
        $mail = $this->mail($page)->forMemberPage();

        $mail->assertHasSubject('EXNEXT: your abstract EXNEXT-007 is submitted');
        foreach (['assertSeeInHtml', 'assertSeeInText'] as $assert) {
            $mail->$assert('You find your submission in your member area. The link from your draft e-mail keeps working.');
            $mail->$assert($page);
            $mail->$assert('An abstract for EXNEXT was submitted with this e-mail address. Its reference number is EXNEXT-007.');
            $mail->$assert('If you did not submit an abstract');
        }
        $mail->assertDontSeeInHtml('Anyone with this link can see your submission');
        $mail->assertDontSeeInText('Anyone with this link can see your submission');
        // The default version is unchanged, so the line above could fail.
        $this->mail()->assertSeeInText('Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.');
        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
    }
}
