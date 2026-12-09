<?php

namespace Tests\Feature\Mail;

use App\Mail\MemberMailingMail;
use Illuminate\Contracts\Queue\ShouldQueue;
use Tests\TestCase;

/** R8-05: the e-mail to all members (HTML and plain text). */
class MemberMailingMailTest extends TestCase
{
    public function test_the_mail_has_html_and_plain_text(): void
    {
        $mail = new MemberMailingMail('A subject', "Dear members,\n\n- one\n- two");

        $this->assertSame('A subject', $mail->envelope()->subject);
        $mail->assertSeeInHtml('<li>one</li>', false);
        $mail->assertSeeInText("Dear members,\n\n- one\n- two");
        $mail->assertSeeInText(MemberMailingMail::FOOTER);
        $mail->assertSeeInHtml(MemberMailingMail::FOOTER);
        $this->assertSame('[Test] A subject', (new MemberMailingMail('A subject', 'x', true))->envelope()->subject);
    }

    public function test_the_mail_is_not_queueable(): void
    {
        $this->assertNotInstanceOf(ShouldQueue::class, new MemberMailingMail('a', 'b'));
    }

    public function test_the_mail_holds_nothing_personal(): void
    {
        $html = (new MemberMailingMail('A subject', 'Text'))->render();

        $this->assertStringNotContainsString('Hello', $html);
        $this->assertStringNotContainsString('token', strtolower($html));
        $this->assertStringNotContainsString('<a ', $html);
    }
}
