<?php

namespace Tests\Feature\Teaching;

use App\Mail\ProposalAdded;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

/** R3-20: the e-mail "Your lecture on the ERN platform". A fixed text with the link and nothing typed. */
class ProposalAddedMailTest extends TestCase
{
    private const LINK = 'https://example.test/teaching/my-lectures/abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTU';

    /** @return list<string> the HTML and the plain-text part */
    private function bothParts(ProposalAdded $mail): array
    {
        $content = $mail->content();
        $this->assertSame('mail.proposal-added-text', $content->text);

        return [$mail->render(), view($content->text, $content->with)->render()];
    }

    public function test_the_subject_and_both_versions_hold_the_fixed_text_and_the_link(): void
    {
        $mail = new ProposalAdded(self::LINK);
        $this->assertSame('Your lecture on the ERN platform', $mail->envelope()->subject);
        $team = (string) config('ern.lecture_team_email');

        foreach ($this->bothParts($mail) as $part) {
            foreach ([
                'The ERN lecture team has added your lecture to the platform. Use this link to see it, give your permissions and send your materials.',
                self::LINK,
                'Anyone with this link can see and change this proposal. Do not forward it.',
                'If you did not expect this e-mail, write to the lecture team at '.$team.'.',
                'Esports Research Network',
            ] as $text) {
                $this->assertStringContainsString($text, $part);
            }
        }
        $this->assertStringContainsString('Open My lectures', $this->bothParts($mail)[0]);
        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
    }

    public function test_the_mail_takes_only_the_link(): void
    {
        $parameters = (new \ReflectionClass(ProposalAdded::class))->getConstructor()->getParameters();
        $this->assertCount(1, $parameters);
        $this->assertSame('link', $parameters[0]->getName());

        foreach ($this->bothParts(new ProposalAdded(self::LINK)) as $part) {
            $this->assertStringNotContainsString('Zora', $part);
            $this->assertStringNotContainsString('invented lecture', strtolower($part));
        }
    }
}
