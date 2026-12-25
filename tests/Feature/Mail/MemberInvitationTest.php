<?php

namespace Tests\Feature\Mail;

use App\Mail\MemberInvitation;
use App\Mail\WelcomeMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R1-19: the invitation e-mail to a member of the old list. */
class MemberInvitationTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->member = User::factory()->withoutPassword()->create([
            'first_name' => 'Noor', 'last_name' => 'Beispiel', 'email' => 'noor.beispiel@example.test',
            'institution' => 'Institute of Samples (example)', 'country' => 'Austria', 'city' => 'Exampleburg', 'imported_at' => now(),
        ]);
    }

    /** @return array{expires: string, signature: string} */
    private function signatureOf(string $link): array
    {
        parse_str(parse_url($link, PHP_URL_QUERY), $query);

        return ['expires' => $query['expires'], 'hash' => $query['hash'], 'signature' => $query['signature']];
    }

    public function test_the_invitation_has_a_fixed_text_with_the_first_name_and_a_working_link(): void
    {
        $mail = new MemberInvitation($this->member);

        $this->assertSame('Your account on the new ERN platform', $mail->envelope()->subject);
        $mail->assertSeeInHtml('Hello Noor,');
        $mail->assertSeeInText('Hello Noor,');
        $mail->assertSeeInText('ERN has a new platform at esportsresearch.net, and your membership has moved there.');
        $mail->assertSeeInText('The link works for 7 days and only once.');
        $mail->assertSeeInText('You are not shown in the member directory until you switch it on under "My details".');
        $mail->assertSeeInText('board@esportsresearch.net');
        $mail->assertSeeInHtml($mail->url);
        $mail->assertSeeInText($mail->url);

        foreach (['noor.beispiel', 'Beispiel', 'Samples', 'Austria', 'Exampleburg'] as $other) {
            $mail->assertDontSeeInHtml($other);
            $mail->assertDontSeeInText($other);
        }
        $this->assertStringNotContainsString('Beispiel', $mail->envelope()->subject);

        $this->get($mail->url)->assertOk()->assertSee('Choose a password');
    }

    public function test_the_first_name_is_escaped_in_the_html_version(): void
    {
        $this->member->first_name = '<b>Noor</b>';

        $mail = new MemberInvitation($this->member);

        $mail->assertDontSeeInHtml('<b>Noor</b>', false);
        $mail->assertSeeInHtml('&lt;b&gt;Noor&lt;/b&gt;', false);
    }

    public function test_an_expired_invitation_renews_with_the_invitation_text(): void
    {
        $link = (new MemberInvitation($this->member))->url;
        $this->travel(8)->days();

        $this->get($link)->assertStatus(410);
        $this->post(route('members.activate.resend', $this->member), $this->signatureOf($link))->assertOk();

        Mail::assertSent(MemberInvitation::class, fn (MemberInvitation $m) => $m->hasTo('noor.beispiel@example.test') && count($m->to) === 1);
        Mail::assertNotSent(WelcomeMember::class);
    }

    public function test_an_expired_welcome_link_of_another_member_still_renews_with_the_welcome_text(): void
    {
        $other = User::factory()->withoutPassword()->create(['email' => 'other@example.test']);
        $link = (new WelcomeMember($other))->url;
        $this->travel(8)->days();

        $this->post(route('members.activate.resend', $other), $this->signatureOf($link))->assertOk();

        Mail::assertSent(WelcomeMember::class, 1);
        Mail::assertNotSent(MemberInvitation::class);
    }

    public function test_the_invitation_link_stops_working_once_a_password_is_set(): void
    {
        $link = (new MemberInvitation($this->member))->url;

        $this->post($link, ['password' => 'a-good-password-for-tests', 'password_confirmation' => 'a-good-password-for-tests'])->assertRedirect('/members');
        auth()->logout();
        $this->flushSession();

        $this->get($link)->assertStatus(410);
    }
}
