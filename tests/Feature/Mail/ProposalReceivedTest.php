<?php

namespace Tests\Feature\Mail;

use App\Mail\ProposalReceived;
use App\Models\LectureProposal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

/** R3-14: the confirmation of a lecture proposal. All people and texts are invented. */
class ProposalReceivedTest extends TestCase
{
    use RefreshDatabase;

    private const TYPED = [
        'title' => 'Zebra Pasta Seminar', 'description' => 'Quokka description words', 'outcomes' => 'Narwhal outcomes words',
        'name' => 'Ximena Quillfeather', 'expertise' => 'Wombat expertise words', 'availability' => 'Platypus availability words',
        'timezone_note' => 'Axolotl zone words', 'materials_offer' => 'Capybara materials words', 'support_wish' => 'Lemur support words',
    ];

    /** @return array<string, mixed> */
    private function valid(array $override = []): array
    {
        return $override + self::TYPED + ['email' => 'ximena@example.test', 'level' => 'Master', 'format' => 'Other'];
    }

    public function test_the_link_has_the_right_form_on_the_configured_host(): void
    {
        config(['app.url' => 'https://configured.example.test']);
        Mail::fake();

        $this->withServerVariables(['HTTP_HOST' => 'attacker.example.test'])->post('/teaching/propose', $this->valid());

        Mail::assertSent(ProposalReceived::class, function (ProposalReceived $mail) {
            $this->assertMatchesRegularExpression('#^https://configured\.example\.test/teaching/my-lectures/[A-Za-z0-9]{48}$#', $mail->link);
            $mail->assertSeeInHtml($mail->link);
            $mail->assertSeeInText($mail->link);

            return true;
        });
    }

    public function test_the_body_holds_nothing_typed(): void
    {
        Mail::fake();
        $this->post('/teaching/propose', $this->valid());

        Mail::assertSent(ProposalReceived::class, function (ProposalReceived $mail) {
            foreach (self::TYPED as $value) {
                $mail->assertDontSeeInHtml($value);
                $mail->assertDontSeeInText($value);
            }
            $mail->assertDontSeeInHtml('ximena@example.test');
            $mail->assertDontSeeInText('ximena@example.test');
            $mail->assertDontSeeInHtml('Ximena');

            return true;
        });
    }

    public function test_it_has_the_fixed_text_and_the_do_not_forward_line(): void
    {
        $mail = new ProposalReceived('https://example.test/teaching/my-lectures/'.str_repeat('a', 48));

        $mail->assertHasSubject('Your lecture proposal to the Esports Research Network');
        foreach (['Hello,', 'A lecture proposal for the ERN autumn series was sent with this e-mail address.', 'Anyone with this link can see and change this proposal. Do not forward it.', 'If you did not send a proposal', 'board@esportsresearch.net'] as $text) {
            $mail->assertSeeInHtml($text);
            $mail->assertSeeInText($text);
        }
    }

    public function test_it_has_a_plain_text_version_without_markup(): void
    {
        $mail = new ProposalReceived('https://example.test/teaching/my-lectures/'.str_repeat('a', 48));

        $this->assertSame('mail.proposal-received', $mail->content()->view);
        $this->assertSame('mail.proposal-received-text', $mail->content()->text);
        $text = view('mail.proposal-received-text', ['link' => 'https://example.test/x', 'team' => 'board@esportsresearch.net'])->render();
        $this->assertStringNotContainsString('<', $text);
        $this->assertStringContainsString('https://example.test/x', $text);
    }

    public function test_the_link_is_escaped_in_both_versions(): void
    {
        $mail = new ProposalReceived('https://example.test/x?a=1&b=<b>2</b>');

        $this->assertStringNotContainsString('<b>2</b>', $mail->render());
        $this->assertStringContainsString('&lt;b&gt;2&lt;/b&gt;', $mail->render());
        $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/mail/proposal-received.blade.php')));
        $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/mail/proposal-received-text.blade.php')));
    }

    public function test_a_failed_send_is_logged_without_personal_data(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('The server refused ximena@example.test'));

        $this->post('/teaching/propose', $this->valid())
            ->assertRedirect('/teaching/propose')->assertSessionHas('proposed', 'Zebra Pasta Seminar');

        $proposal = LectureProposal::sole();
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($proposal) {
            $this->assertSame(['proposal' => $proposal->id, 'error' => RuntimeException::class], $context);
            $this->assertStringNotContainsString('@', $message);
            $this->assertStringNotContainsString('Ximena', $message);
            $this->assertStringNotContainsString('teaching/my-lectures', $message.json_encode($context, JSON_UNESCAPED_SLASHES));

            return true;
        });
    }
}
