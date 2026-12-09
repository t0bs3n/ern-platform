<?php

namespace Tests\Feature\Mail;

use App\Mail\AssemblyInvitation;
use App\Models\Assembly;
use App\Support\Markdown;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use Tests\TestCase;

/** R8-08: the invitation e-mail object. No database needed: the assembly is only built, never saved. */
class AssemblyInvitationMailTest extends TestCase
{
    private function assembly(): Assembly
    {
        return (new Assembly)->forceFill([
            'id' => 7, 'title' => 'General Assembly 2027', 'format' => 'hybrid', 'timezone' => 'Europe/Berlin',
            'starts_at' => CarbonImmutable::parse('2027-03-12 18:00', 'Europe/Berlin')->utc(), 'place' => 'Invented hall',
            'video_link' => 'https://video.example.test/room', 'agenda' => "One\nTwo", 'names_merger' => true,
        ]);
    }

    public function test_it_is_not_queueable_and_holds_no_model(): void
    {
        $mail = new AssemblyInvitation('Subject', '', $this->assembly());

        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
        $this->assertNotContains(SerializesModels::class, class_uses_recursive($mail));
        foreach (get_object_vars($mail) as $value) {
            $this->assertNotInstanceOf(Model::class, $value);
        }
    }

    public function test_the_subject_has_the_format_invitation_title_on_date(): void
    {
        $assembly = $this->assembly();

        $this->assertSame('Invitation: General Assembly 2027 on 12 March 2027', $assembly->invitationSubject());
        $this->assertSame('Invitation: General Assembly 2027 on 12 March 2027', (new AssemblyInvitation($assembly->invitationSubject(), '', $assembly))->envelope()->subject);
    }

    public function test_markdown_for_e_mail_turns_every_image_into_its_text(): void
    {
        $html = (string) Markdown::forEmail('![local one](/img/a.png) and ![outside one](https://evil.example/a.png)');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('local one', $html);
        $this->assertStringContainsString('outside one', $html);
        // The page version keeps a local image.
        $this->assertStringContainsString('<img', (string) Markdown::toHtml('![local one](/img/a.png)'));
    }

    public function test_both_versions_hold_the_facts_and_the_html_prints_everything_escaped(): void
    {
        $assembly = $this->assembly();
        $assembly->forceFill(['place' => 'Hall <b>one</b> & two']);
        $mail = new AssemblyInvitation('Subject', 'Words', $assembly);

        $mail->assertSeeInText('When: 12 March 2027, 18:00 (Berlin time)');
        $mail->assertSeeInText('Where: In person at Hall <b>one</b> & two');
        $mail->assertSeeInText('The agenda includes a merger or split (statutes § 13 (5)).');
        $mail->assertSeeInHtml('Hall &lt;b&gt;one&lt;/b&gt; &amp; two', false);
        $mail->assertDontSeeInHtml('<b>one</b>', false);
    }
}
