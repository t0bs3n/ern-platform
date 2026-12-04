<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Mail\ConfirmNewEmail;
use App\Mail\MemberMessage;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Database\Seeders\EventSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Findings of the in-depth review of December 2026 (docs/briefs/REVIEW-2026-12-04.md). */
class SecurityReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_forged_list_instead_of_a_value_never_gives_an_error_page(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->post('/join', ['email' => ['x']])->assertRedirect();
        $this->post('/members/forgot-password', ['email' => ['x']])->assertRedirect();
        $this->post('/members/sign-in', ['email' => ['x'], 'password' => ['y']])->assertRedirect();
        $this->get('/members/reset-password/some-token?email[]=a')->assertOk();
        // Refused as an invalid link, as any forged link is.
        $this->post('/members/activate/'.$member->id.'/new-link', ['expires' => ['x'], 'signature' => ['y']])->assertForbidden();
        $this->actingAs($member)->get('/members/directory?q[]=x&topic[]=y&country[]=z')->assertOk();
        $this->actingAs($admin)->get('/admin/members?q[]=x')->assertOk();
    }

    public function test_one_internet_address_cannot_try_passwords_on_many_member_addresses(): void
    {
        for ($i = 1; $i <= 20; $i++) {
            $this->post('/members/sign-in', ['email' => 'person'.$i.'@example.test', 'password' => 'guess-1234'])->assertRedirect();
        }

        $this->post('/members/sign-in', ['email' => 'person21@example.test', 'password' => 'guess-1234'])->assertTooManyRequests();
    }

    public function test_many_internet_addresses_cannot_try_many_passwords_on_one_member_address(): void
    {
        for ($i = 1; $i <= 300; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.'.intdiv($i, 200).'.'.($i % 200).'.1'])
                ->post('/members/sign-in', ['email' => 'member@example.test', 'password' => 'guess-'.$i])->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])
            ->post('/members/sign-in', ['email' => 'member@example.test', 'password' => 'guess-301'])->assertTooManyRequests();
    }

    public function test_an_unknown_address_costs_a_password_check_like_a_member(): void
    {
        // The same work for both, so the answer time does not tell who is a member.
        $key = 'sign-in-stand-in-hash|'.config('hashing.bcrypt.rounds');
        $this->assertFalse(Cache::has($key));

        $this->post('/members/sign-in', ['email' => 'nobody@example.test', 'password' => 'some-password-1'])->assertRedirect();

        // The password was checked against the stand-in hash, made with the same cost as real ones.
        $this->assertTrue(Hash::info(Cache::get($key))['algoName'] === 'bcrypt');
    }

    public function test_private_files_have_no_framework_address(): void
    {
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
    }

    public function test_ending_a_membership_is_asked_at_most_three_times_a_day(): void
    {
        Mail::fake();
        $member = User::factory()->create();

        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($member)->post('/members/profile/end-membership', ['confirm' => '1'])->assertRedirect();
        }

        $this->actingAs($member)->post('/members/profile/end-membership', ['confirm' => '1'])->assertTooManyRequests();
    }

    public function test_e_mails_to_other_addresses_do_not_carry_a_name_the_member_typed_at_length(): void
    {
        $member = User::factory()->create(['first_name' => 'ERN Board: confirm your account at evil.example']);

        $confirm = new ConfirmNewEmail($member);
        $confirm->assertDontSeeInHtml('evil.example');
        $confirm->assertDontSeeInText('evil.example');

        $message = new MemberMessage($member, User::factory()->create(), 'Hello');
        $this->assertLessThanOrEqual(60 + strlen('... wrote to you through ERN'), mb_strlen($message->envelope()->subject));
    }

    public function test_feeds_set_no_cookie(): void
    {
        foreach (['/feed/news.xml', '/events.ics', '/feed/database.xml'] as $address) {
            $response = $this->get($address)->assertOk();
            $this->assertSame([], $response->headers->getCookies(), $address);
        }
    }

    public function test_a_member_without_a_password_also_costs_a_password_check(): void
    {
        $waiting = User::factory()->withoutPassword()->create(['email' => 'waiting@example.test']);
        $key = 'sign-in-stand-in-hash|'.config('hashing.bcrypt.rounds');
        $this->assertFalse(Cache::has($key));

        $this->post('/members/sign-in', ['email' => $waiting->email, 'password' => 'some-password-1'])->assertRedirect();

        $this->assertTrue(Cache::has($key));
    }

    public function test_no_page_has_a_script_the_security_policy_would_block(): void
    {
        $this->seed([ContentSeeder::class, EventSeeder::class]);
        $member = User::factory()->withRoles(Role::Admin)->create();

        $pages = ['/', '/news', '/about', '/get-involved', '/join', '/conferences', '/conferences/ernc27/call', '/events',
            '/database', '/database/lists', '/podcast', '/live', '/code-of-conduct', '/members/sign-in'];
        foreach ($pages as $address) {
            $this->assertNoInlineScript((string) $this->get($address)->assertOk()->getContent(), $address);
        }
        foreach (['/members', '/members/profile', '/members/directory', '/saved', '/admin', '/admin/members', '/admin/content', '/admin/database/entries', '/admin/database/entries/new'] as $address) {
            $this->assertNoInlineScript((string) $this->actingAs($member)->get($address)->assertOk()->getContent(), $address);
        }
    }

    private function assertNoInlineScript(string $html, string $address): void
    {
        $this->assertDoesNotMatchRegularExpression('/<script(?![^>]*\ssrc=)[^>]*>/i', $html, $address.': inline script');
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=\s*["\']/i', $html, $address.': on... attribute');
        $this->assertDoesNotMatchRegularExpression('/href\s*=\s*["\']\s*javascript:/i', $html, $address.': javascript: link');
    }

    public function test_every_page_sends_a_content_security_policy(): void
    {
        $policy = $this->get('/')->assertOk()->headers->get('Content-Security-Policy');

        $this->assertSame(SecurityHeaders::CSP, $policy);
        $this->assertStringContainsString("script-src 'self';", $policy);
        $this->assertStringContainsString('frame-src https://player.twitch.tv;', $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);
    }
}
