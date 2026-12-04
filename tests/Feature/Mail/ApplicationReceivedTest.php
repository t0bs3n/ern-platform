<?php

namespace Tests\Feature\Mail;

use App\Mail\ApplicationReceived;
use App\Models\MembershipApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationReceivedTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_has_an_html_and_a_plain_text_version_with_a_fixed_text(): void
    {
        $mail = new ApplicationReceived(MembershipApplication::factory()->create(['first_name' => 'Ada']));

        $mail->assertHasSubject('Your application to the Esports Research Network');
        $this->assertSame('mail.application-received', $mail->content()->view);
        $this->assertSame('mail.application-received-text', $mail->content()->text);

        foreach (['Hello,', 'was sent with this e-mail address', 'The board confirms every application.', 'If you did not apply'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
    }

    public function test_nothing_typed_into_the_form_is_repeated(): void
    {
        // Otherwise a stranger could send an ERN e-mail with their own words to anyone's address.
        $typed = [
            'first_name' => 'Visit', 'last_name' => 'cheap-pills.example', 'institution' => 'Buy now (example)',
            'country' => 'Spamland', 'city' => 'Clickhere', 'interests' => 'Free money at spam.example', 'discord_name' => 'spammer#1',
        ];
        $mail = new ApplicationReceived(MembershipApplication::factory()->create($typed));

        foreach ($typed as $value) {
            $mail->assertDontSeeInHtml($value);
            $mail->assertDontSeeInText($value);
        }
    }

    public function test_it_holds_no_link_with_a_token_and_promises_no_approval_time(): void
    {
        $mail = new ApplicationReceived(MembershipApplication::factory()->create());
        $html = $mail->render();

        $this->assertStringNotContainsString('href=', $html);
        $this->assertStringNotContainsString('token', $html);
        $this->assertDoesNotMatchRegularExpression('/\b(days?|weeks?|within)\b/i', strip_tags($html));
    }
}
