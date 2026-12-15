<?php

namespace Tests\Feature\Mail;

use App\Mail\RevisionReceived;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

/** R5-12: the confirmation of a revised abstract. All names are invented. */
class RevisionReceivedTest extends TestCase
{
    private function mail(): RevisionReceived
    {
        return new RevisionReceived('EXNEXT', 'EXNEXT-007');
    }

    public function test_it_has_the_subject_and_the_fixed_text_in_both_versions(): void
    {
        $mail = $this->mail();

        $mail->assertHasSubject('EXNEXT: your revised abstract EXNEXT-007 is received');
        foreach (['Hello,', 'We received the revised abstract EXNEXT-007 for EXNEXT. The final editor checks it. You hear from us by e-mail.',
            'Your submission page shows how far it has got. Open it with the link from the e-mail with the decision. Lost it?',
            'If you did not send a revision, write to '.config('ern.conference_email').' and name your reference number.',
            'Esports Research Network'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
    }

    public function test_it_names_the_lost_link_page_without_an_address(): void
    {
        $sentence = 'Use "Lost the link?" on your conference\'s Submit page.';

        $this->assertStringContainsString($sentence, $this->mail()->render());
        $this->mail()->assertSeeInText($sentence);
    }

    public function test_it_has_no_link_at_all_and_nothing_typed(): void
    {
        $text = view('mail.revision-received-text', ['conference' => 'EXNEXT', 'reference' => 'EXNEXT-007', 'team' => 'a@example.test'])->render();

        foreach ([$this->mail()->render(), $text] as $body) {
            $this->assertStringNotContainsString('/submissions', $body);
            $this->assertDoesNotMatchRegularExpression('#https?://#i', $body);
            $this->assertStringNotContainsString('<a ', $body);
            $this->assertStringNotContainsString('Feedback', $body);
        }
    }

    public function test_it_takes_two_strings_and_is_not_queued(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, $this->mail());
        $parameters = (new \ReflectionClass(RevisionReceived::class))->getConstructor()->getParameters();
        $this->assertSame(['conference', 'reference'], array_map(fn ($p) => $p->getName(), $parameters));
        foreach ($parameters as $parameter) {
            $this->assertSame('string', (string) $parameter->getType());
        }
    }

    public function test_the_text_version_has_no_markup_and_the_views_have_no_raw_output(): void
    {
        $text = view('mail.revision-received-text', ['conference' => 'EXNEXT', 'reference' => 'EXNEXT-007', 'team' => 'a@example.test'])->render();

        $this->assertStringNotContainsString('<', $text);
        $this->assertSame('mail.revision-received', $this->mail()->content()->view);
        $this->assertSame('mail.revision-received-text', $this->mail()->content()->text);
        foreach (['revision-received', 'revision-received-text'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/mail/'.$view.'.blade.php')));
        }
        $this->assertStringNotContainsString('<b>', (new RevisionReceived('<b>X</b>', 'R-1'))->render());
    }
}
