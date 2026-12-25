<?php

namespace Tests\Feature\Members;

use App\Conference\SubmissionConflicts;
use App\Enums\Role;
use App\Http\Controllers\ProfileController;
use App\Mail\ConfirmNewEmail;
use App\Mail\EmailChanged;
use App\Mail\MembershipEndRequested;
use App\Members\EmailChangeLink;
use App\Members\MembershipKind;
use App\Members\ProfilePhoto;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\MemberAdminLog;
use App\Models\MembershipDecision;
use App\Models\Submission;
use App\Models\TeamMember;
use App\Models\TeamSignIn;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestImages;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        Mail::fake();
        $this->member = User::factory()->create([
            'first_name' => 'Maja', 'last_name' => 'Lindqvist', 'slug' => 'maja-lindqvist',
            'email' => 'maja@example.test', 'institution' => 'Nordic University (example)',
        ]);
    }

    /** @return array<string, mixed> */
    private function details(array $override = []): array
    {
        return $override + [
            'first_name' => 'Maja', 'last_name' => 'Lindqvist', 'institution' => 'Nordic University (example)',
            'country' => 'Sweden', 'career_stage' => 'PhD student', 'interests' => 'Esports psychology',
            'orcid' => '0000-0002-1825-0097', 'discord_name' => 'maja.l',
        ];
    }

    private function confirmLinkFromMail(): string
    {
        $url = null;
        Mail::assertSent(ConfirmNewEmail::class, function (ConfirmNewEmail $mail) use (&$url) {
            $url = $mail->url;

            return true;
        });

        return $url;
    }

    /** @return array<string, array{string, string}> */
    public static function routes(): array
    {
        return [
            'profile' => ['get', '/members/profile'],
            'save' => ['put', '/members/profile'],
            'email' => ['post', '/members/profile/email'],
            'password' => ['put', '/members/profile/password'],
            'other-sessions' => ['post', '/members/profile/other-sessions'],
            'end' => ['post', '/members/profile/end-membership'],
            'data' => ['get', '/members/profile/data'],
        ];
    }

    #[DataProvider('routes')]
    public function test_a_guest_is_sent_to_sign_in_and_an_unapproved_user_is_refused(string $method, string $url): void
    {
        $this->{$method}($url)->assertRedirect('/members/sign-in');

        $this->member->forceFill(['approved_at' => null])->save();
        $this->actingAs($this->member)->{$method}($url, $this->details(['first_name' => 'Changed']))->assertForbidden();
        $this->assertSame('Maja', $this->member->fresh()->first_name);
        Mail::assertNothingSent();
    }

    public function test_the_profile_shows_the_mockup_wording_and_the_own_details(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('My details')
            ->assertSee('Keep your entry in the member list up to date yourself. No new application is needed.')
            ->assertSee('University or organization')
            ->assertSee('ORCID iD')
            ->assertSee('Discord name')
            ->assertSee('Visibility')
            ->assertSee('Show me in the member directory')
            ->assertSee('I am open to collaboration requests')
            ->assertSee('Show my Discord name in the member directory')
            ->assertSee('Save changes')
            ->assertSee('value="Nordic University (example)"', false)
            ->assertSee('maja@example.test')
            ->assertDontSee('I am available as');
    }

    public function test_the_profile_says_what_download_my_data_leaves_out(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('A file with the data the platform stores about you. The privacy policy lists what is not in it. Ask the board for the lecture team\'s internal notes.', false);
    }

    public function test_a_member_saves_details_and_choices(): void
    {
        $this->actingAs($this->member)->put('/members/profile', $this->details() + ['listed_in_directory' => '1', 'show_discord_in_directory' => '1'])
            ->assertRedirect('/members/profile')
            ->assertSessionHas('status', 'Your details are saved.');

        $member = $this->member->fresh();
        $this->assertSame('Sweden', $member->country);
        $this->assertSame('0000-0002-1825-0097', $member->orcid);
        $this->assertTrue($member->listed_in_directory);
        $this->assertFalse($member->open_to_collaboration);
        $this->assertTrue($member->show_discord_in_directory);

        // An unticked box is saved as "no".
        $this->actingAs($this->member)->put('/members/profile', $this->details());
        $this->assertFalse($this->member->fresh()->listed_in_directory);
    }

    public function test_wrong_input_is_refused(): void
    {
        $this->actingAs($this->member)->put('/members/profile', $this->details(['first_name' => '', 'orcid' => '1234', 'career_stage' => 'Wizard', 'interests' => str_repeat('a', 1001)]))
            ->assertSessionHasErrors([
                'first_name' => 'This field is needed.',
                'orcid' => 'Enter the ORCID iD as 16 digits in four groups, for example 0000-0002-1825-0097.',
                'career_stage' => 'Please choose one.',
                'interests' => 'This is too long.',
            ]);
    }

    public function test_a_member_changes_only_their_own_profile_and_nothing_protected(): void
    {
        $other = User::factory()->create(['first_name' => 'Other']);

        $this->actingAs($this->member)->put('/members/profile', $this->details() + [
            'id' => $other->id, 'user_id' => $other->id, 'email' => 'hacked@example.test',
            'approved_at' => null, 'slug' => 'sign-in', 'pending_email' => 'x@example.test', 'password' => 'new',
        ]);

        $this->assertSame('Other', $other->fresh()->first_name);
        $member = $this->member->fresh();
        $this->assertSame('maja@example.test', $member->email);
        $this->assertTrue($member->isApproved());
        $this->assertSame('maja-lindqvist', $member->slug);
        $this->assertNull($member->pending_email);
    }

    public function test_a_new_name_gets_a_new_address_that_avoids_reserved_ones(): void
    {
        $this->actingAs($this->member)->put('/members/profile', $this->details(['first_name' => 'Maja', 'last_name' => 'Berg']));
        $this->assertMatchesRegularExpression('/^maja-berg-[a-z0-9]{6}$/D', $this->member->fresh()->slug);

        $this->actingAs($this->member)->put('/members/profile', $this->details(['first_name' => 'Sign', 'last_name' => 'In']));
        $this->assertMatchesRegularExpression('/^sign-in-[a-z0-9]{6}$/D', $this->member->fresh()->slug);
    }

    public function test_changing_the_e_mail_needs_the_password_and_changes_nothing_until_confirmed(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'maja.new@example.test', 'current_password' => 'wrong'])
            ->assertSessionHasErrors(['current_password' => 'The password is not right.']);
        Mail::assertNothingSent();

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'Maja.New@example.test', 'current_password' => 'password'])
            ->assertSessionHas('status', 'Check the new address. If it can be used, a link to confirm it is on its way. Your address stays as it is until you click the link.');

        $this->assertSame('maja@example.test', $this->member->fresh()->email);
        $this->assertSame('maja.new@example.test', $this->member->fresh()->pending_email);
        Mail::assertSent(ConfirmNewEmail::class, fn ($mail) => $mail->hasTo('maja.new@example.test') && count($mail->to) === 1);
    }

    public function test_confirming_changes_the_address_and_tells_the_old_one_without_naming_the_new(): void
    {
        DB::table('password_reset_tokens')->insert(['email' => 'maja@example.test', 'token' => 'x', 'created_at' => now()]);
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'maja.new@example.test', 'current_password' => 'password']);
        $link = $this->confirmLinkFromMail();
        // The browser sends its session cookie, as a real one does, so a kept session would keep its id.
        $sessionBefore = session()->getId();

        $this->actingAs($this->member)->withCookie(config('session.cookie'), $sessionBefore)->get($link)
            ->assertRedirect('/members/profile')
            ->assertSessionHas('status', 'Your new e-mail address is saved. Use it to sign in from now on.');

        $member = $this->member->fresh();
        $this->assertSame('maja.new@example.test', $member->email);
        $this->assertNotSame($sessionBefore, session()->getId(), 'A new address gets a new session.');
        $this->assertNull($member->pending_email);
        $this->assertNotNull($member->email_verified_at);
        $this->assertDatabaseCount('password_reset_tokens', 0);

        Mail::assertSent(EmailChanged::class, function (EmailChanged $mail) {
            return $mail->hasTo('maja@example.test') && ! str_contains($mail->render(), 'maja.new@example.test');
        });

        // The same link does not work twice.
        $this->actingAs($member)->get($link)->assertForbidden()->assertSee('This link is not valid')->assertSee('Ask for a new link under "My details".', false);
    }

    public function test_bad_confirm_links_are_refused(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'first@example.test', 'current_password' => 'password']);
        $first = $this->confirmLinkFromMail();
        Mail::fake();
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'second@example.test', 'current_password' => 'password']);

        // A replaced request, a changed link, another member's session, an expired link.
        $this->actingAs($this->member)->get($first)->assertForbidden();
        $second = $this->confirmLinkFromMail();
        $this->actingAs($this->member)->get($second.'x')->assertForbidden();
        $this->actingAs(User::factory()->create())->get($second)->assertForbidden();
        $this->travel(25)->hours();
        $this->actingAs($this->member)->get($second)->assertForbidden();

        $this->assertSame('maja@example.test', $this->member->fresh()->email);
    }

    public function test_a_taken_address_gets_the_same_answer_and_no_e_mail(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'taken@example.test', 'current_password' => 'password'])
            ->assertSessionHas('status', 'Check the new address. If it can be used, a link to confirm it is on its way. Your address stays as it is until you click the link.');

        Mail::assertNothingSent();

        // The profile page looks the same as for a free address.
        $this->assertSame('taken@example.test', $this->member->fresh()->pending_email);
        $strip = fn (string $html) => preg_replace(['/name="_token" value="[^"]*"/', '/Waiting for confirmation since [^<]*/'], '', $html);
        $takenPage = $strip($this->actingAs($this->member)->get('/members/profile')->getContent());

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'free@example.test', 'current_password' => 'password']);
        $freePage = $strip($this->actingAs($this->member)->get('/members/profile')->getContent());

        $this->assertSame($takenPage, $freePage);
    }

    public function test_asking_for_the_own_address_sends_nothing(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'maja@example.test', 'current_password' => 'password'])
            ->assertSessionHas('status');

        Mail::assertNothingSent();
        $this->assertSame('maja@example.test', $this->member->fresh()->email);
    }

    public function test_confirming_renews_the_session(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'maja.new@example.test', 'current_password' => 'password']);
        $link = $this->confirmLinkFromMail();
        $before = session()->getId();

        $this->actingAs($this->member)->get($link);

        $this->assertNotSame($before, session()->getId());
    }

    public function test_the_confirm_link_needs_the_right_signed_in_member(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'maja.new@example.test', 'current_password' => 'password']);
        $link = $this->confirmLinkFromMail();

        // A guest is sent to sign-in, an unapproved member is refused.
        auth()->logout();
        $this->get($link)->assertRedirect('/members/sign-in');
        $this->member->forceFill(['approved_at' => null])->save();
        $this->actingAs($this->member)->get($link)->assertForbidden();
        $this->member->forceFill(['approved_at' => now()])->save();

        // A correctly signed link for another member is refused for this member.
        $other = User::factory()->create();
        $other->forceFill(['pending_email' => 'other.new@example.test', 'pending_email_requested_at' => now()])->save();
        $this->actingAs($this->member)->get(EmailChangeLink::for($other))->assertForbidden();

        $this->assertSame('maja@example.test', $this->member->fresh()->email);
        $this->assertSame($other->email, $other->fresh()->email);
    }

    public function test_an_address_taken_before_confirming_is_refused(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'race@example.test', 'current_password' => 'password']);
        $link = $this->confirmLinkFromMail();
        User::factory()->create(['email' => 'race@example.test']);

        $this->actingAs($this->member)->get($link)->assertSessionHas('status', 'This address cannot be used. Your e-mail address stays as it was.');
        $this->assertSame('maja@example.test', $this->member->fresh()->email);
    }

    public function test_a_failing_confirmation_e_mail_clears_the_request_and_logs_no_address(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('550 <new@example.test> rejected'));

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])
            ->assertSessionHas('status', 'Check the new address. If it can be used, a link to confirm it is on its way. Your address stays as it is until you click the link.');

        $this->assertNull($this->member->fresh()->pending_email);
        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context) => ! str_contains(json_encode($context), 'example.test'));
    }

    public function test_the_nightly_job_forgets_unconfirmed_addresses_and_is_scheduled(): void
    {
        $this->member->forceFill(['pending_email' => 'old@example.test', 'pending_email_requested_at' => now()->subHours(25)])->save();
        $fresh = User::factory()->create();
        $fresh->forceFill(['pending_email' => 'fresh@example.test', 'pending_email_requested_at' => now()->subHour()])->save();

        $this->artisan('ern:clear-expired-email-changes')->assertSuccessful();

        $this->assertNull($this->member->fresh()->pending_email);
        $this->assertSame('fresh@example.test', $fresh->fresh()->pending_email);
        $this->assertTrue(collect(app(Schedule::class)->events())->contains(fn ($e) => str_contains($e->command ?? '', 'ern:clear-expired-email-changes')));
    }

    public function test_ending_the_membership_writes_to_each_admin_and_deletes_nothing(): void
    {
        $admins = User::factory()->count(2)->withRoles(Role::Admin)->create();
        User::factory()->withRoles(Role::Admin)->unapproved()->create();

        $this->actingAs($this->member)->post('/members/profile/end-membership')->assertSessionHasErrors(['confirm' => 'Please check the box to confirm.']);
        Mail::assertNothingSent();

        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1'])
            ->assertSessionHas('status', 'You have left ERN. The board confirms it by e-mail. Within one month your account is anonymized.');

        Mail::assertSentCount(2);
        foreach ($admins as $admin) {
            Mail::assertSent(MembershipEndRequested::class, fn ($mail) => $mail->hasTo($admin->email) && count($mail->to) === 1);
        }

        $member = $this->member->fresh();
        $this->assertNotNull($member);
        $this->assertTrue($member->isApproved());
        $this->assertTrue($member->hasRole(Role::Member));
        $this->assertNotNull($member->membership_end_requested_at);

        // Once a day at most.
        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1']);
        Mail::assertSentCount(2);
    }

    public function test_a_repeat_request_keeps_the_first_date_and_sends_nothing(): void
    {
        User::factory()->count(2)->withRoles(Role::Admin)->create();
        $this->travelTo(now()->setTime(10, 0));

        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1']);
        Mail::assertSentCount(2);
        $first = $this->member->fresh()->membership_end_requested_at;

        // R1-31: a repeat keeps the first date, even after the old once-a-day window, so the one-month clock cannot be moved.
        $this->travel(2)->days();
        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1'])
            ->assertSessionHas('status', 'You have left ERN. The board confirms it by e-mail. Within one month your account is anonymized.');

        Mail::assertSentCount(2);
        $this->assertTrue($first->equalTo($this->member->fresh()->membership_end_requested_at));
    }

    public function test_the_end_request_e_mail_holds_no_profile_details(): void
    {
        $this->member->update(['interests' => 'Secret interests', 'discord_name' => 'secret.discord']);
        $html = (new MembershipEndRequested($this->member->fresh()))->render();

        $this->assertStringContainsString('Maja Lindqvist', $html);
        $this->assertStringContainsString('maja@example.test', $html);
        $this->assertStringNotContainsString('Secret interests', $html);
        $this->assertStringNotContainsString('secret.discord', $html);
    }

    public function test_a_failing_end_request_says_so_and_sets_nothing(): void
    {
        User::factory()->withRoles(Role::Admin)->create();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('down'));

        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1'])
            ->assertSessionHas('status', 'Your request could not be sent, so you are still a member. Please try again later, or write to board@esportsresearch.net.');

        $this->assertNull($this->member->fresh()->membership_end_requested_at);
    }

    public function test_the_city_is_saved_shown_to_the_member_and_in_the_download(): void
    {
        $this->actingAs($this->member)->put('/members/profile', $this->details(['city' => 'Uppsala']))->assertSessionHasNoErrors();
        $this->assertSame('Uppsala', $this->member->fresh()->city);

        $this->actingAs($this->member)->get('/members/profile')
            ->assertSee('value="Uppsala"', false)
            ->assertSee('Only you and the admins see your city.');
        $this->assertSame('Uppsala', $this->actingAs($this->member)->get('/members/profile/data')->json('city'));

        $this->actingAs($this->member)->put('/members/profile', $this->details(['city' => str_repeat('x', 101)]))->assertSessionHasErrors('city');
        $this->actingAs($this->member)->put('/members/profile', $this->details(['city' => '']));
        $this->assertNull($this->member->fresh()->city);
    }

    public function test_the_city_never_appears_in_the_directory(): void
    {
        $this->member->forceFill(['city' => 'Uppsala', 'listed_in_directory' => true])->save();
        $viewer = User::factory()->create();

        $this->actingAs($viewer)->get('/members/directory')->assertSee('Lindqvist')->assertDontSee('Uppsala');
        $this->actingAs($viewer)->get('/members/directory?q=Uppsala')->assertDontSee('Lindqvist');
        $this->actingAs($viewer)->get('/members/'.$this->member->slug)->assertOk()->assertDontSee('Uppsala');
        $this->assertNotContains('city', User::DIRECTORY_COLUMNS);
    }

    public function test_the_member_sees_their_own_kind(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()->assertSee('Your membership: Not set yet. The board adds it.');

        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();
        $this->actingAs($this->member)->get('/members/profile')->assertSee('Your membership: Ordinary member', false)->assertDontSee('honorary member');

        $this->member->forceFill(['membership_kind' => MembershipKind::Extraordinary, 'honorary' => true])->save();
        $this->actingAs($this->member)->get('/members/profile')->assertSee('Your membership: Extraordinary member, honorary member', false);
    }

    public function test_the_download_holds_the_own_kind_and_honorary_mark_not_another_members(): void
    {
        User::factory()->extraordinary()->honorary()->create();
        $this->member->forceFill(['membership_kind' => MembershipKind::Ordinary])->save();

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json();
        $this->assertSame('Ordinary member', $data['kind_of_membership']);
        $this->assertFalse($data['honorary_member']);

        $this->member->forceFill(['membership_kind' => null, 'honorary' => true])->save();
        $data = $this->actingAs($this->member)->get('/members/profile/data')->json();
        $this->assertSame('Not set', $data['kind_of_membership']);
        $this->assertTrue($data['honorary_member']);
    }

    public function test_the_profile_form_cannot_set_the_kind_or_the_mark(): void
    {
        $this->actingAs($this->member)->put('/members/profile', $this->details() + ['membership_kind' => 'ordinary', 'honorary' => '1'])
            ->assertRedirect('/members/profile');

        $member = $this->member->fresh();
        $this->assertNull($member->membership_kind);
        $this->assertFalse($member->honorary);
    }

    public function test_the_download_holds_the_own_data_only_as_a_json_file(): void
    {
        $other = User::factory()->create(['first_name' => 'Somebody', 'email' => 'other@example.test']);
        $decision = new MembershipDecision;
        $decision->forceFill(['application_id' => 1, 'decision' => 'approved', 'decided_by' => $other->id, 'member_id' => $this->member->id, 'applied_at' => '2026-11-01', 'agreed_at' => '2026-11-01 10:00:00'])->save();

        $response = $this->actingAs($this->member)->get('/members/profile/data')->assertOk();

        $this->assertStringContainsString('attachment; filename="ern-my-data-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $data = $response->json();
        $this->assertSame('maja@example.test', $data['email']);
        $this->assertSame('Nordic University (example)', $data['institution']);
        $this->assertSame(['Member'], $data['roles']);
        $this->assertSame('2026-11-01', $data['application']['applied_on']);

        $raw = $response->getContent();
        foreach (['password', 'remember_token', 'Somebody', 'other@example.test', '"id"', 'decided_by'] as $never) {
            $this->assertStringNotContainsString($never, $raw);
        }
    }

    public function test_the_download_holds_the_photo_and_its_time(): void
    {
        Storage::fake('local');
        app(ProfilePhoto::class)->save($this->member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $member = $this->member->fresh();

        $data = $this->actingAs($member)->get('/members/profile/data')->assertOk()->json();

        $this->assertStringStartsWith('data:image/jpeg;base64,', $data['photo']);
        $bytes = base64_decode(substr($data['photo'], strlen('data:image/jpeg;base64,')), true);
        $this->assertSame(Storage::disk('local')->get($member->photo_path), $bytes);
        $this->assertSame($member->photo_updated_at->toIso8601String(), $data['photo_updated_at']);
        $this->assertStringNotContainsString('photos/', json_encode($data, JSON_UNESCAPED_SLASHES));
    }

    public function test_the_download_without_a_photo_has_null(): void
    {
        Storage::fake('local');

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json();

        $this->assertArrayHasKey('photo', $data);
        $this->assertNull($data['photo']);
        $this->assertNull($data['photo_updated_at']);

        // A path whose file is gone also gives null, not an error.
        $this->member->forceFill(['photo_path' => 'photos/'.str_repeat('c', 40).'.jpg', 'photo_updated_at' => now()])->save();
        $this->assertNull($this->actingAs($this->member->fresh())->get('/members/profile/data')->assertOk()->json('photo'));
    }

    public function test_the_download_names_the_import_and_the_invitation_of_an_imported_member(): void
    {
        $this->member->forceFill(['imported_at' => '2026-12-20 09:00:00', 'invited_at' => '2026-12-21 10:30:00'])->save();

        $data = $this->actingAs($this->member)->get('/members/profile/data')->assertOk()->json();

        $this->assertSame('2026-12-20T09:00:00+00:00', $data['imported_from_old_member_list_at']);
        $this->assertSame('2026-12-21T10:30:00+00:00', $data['invitation_sent_at']);

        $plain = $this->actingAs(User::factory()->create())->get('/members/profile/data')->json();
        $this->assertNull($plain['imported_from_old_member_list_at']);
        $this->assertNull($plain['invitation_sent_at']);
    }

    private function linkedEntry(?User $member = null, string $group = 'board'): TeamMember
    {
        $entry = TeamMember::create(['group' => $group, 'name' => 'Maja Lindqvist', 'role_title' => 'Board Member']);
        $entry->forceFill(['user_id' => ($member ?? $this->member)->id])->save();

        return $entry;
    }

    public function test_profile_switch_shown_and_saved_only_while_linked(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()->assertDontSee('Show my photo on About Us');
        $this->actingAs($this->member)->put('/members/profile', $this->details(['show_photo_on_about' => '1']))->assertRedirect();
        $this->assertFalse((bool) $this->member->fresh()->show_photo_on_about);

        $this->linkedEntry();
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('Show my photo on About Us')
            ->assertSee('About Us is public. Your name and institution are shown there because you are on the board or a volunteer.');
        $this->assertFalse((bool) $this->member->fresh()->show_photo_on_about);

        $this->actingAs($this->member)->put('/members/profile', $this->details(['show_photo_on_about' => '1']))->assertRedirect();
        $this->assertTrue((bool) $this->member->fresh()->show_photo_on_about);
        $this->actingAs($this->member)->put('/members/profile', $this->details())->assertRedirect();
        $this->assertFalse((bool) $this->member->fresh()->show_photo_on_about);
    }

    private const ON_ABOUT_LINE = 'You are on About Us: your name and institution are shown there publicly.';

    public function test_profile_says_when_about_us_shows_the_member_publicly(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()->assertDontSee(self::ON_ABOUT_LINE);

        // Volunteer terms are ignored: an ended term does not hide the line.
        $this->linkedEntry(null, 'governance')
            ->forceFill(['term_until' => now(config('ern.event_timezone'))->subDay()->toDateString()])->save();
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('Show my photo on About Us')->assertSee(self::ON_ABOUT_LINE);
    }

    public function test_profile_line_shows_for_a_board_entry_with_an_open_term_only(): void
    {
        $entry = $this->linkedEntry();
        $this->actingAs($this->member)->get('/members/profile')->assertSee(self::ON_ABOUT_LINE);

        $entry->forceFill(['term_until' => TeamMember::today()])->save();
        $this->actingAs($this->member)->get('/members/profile')->assertSee(self::ON_ABOUT_LINE);

        $entry->forceFill(['term_until' => now(config('ern.event_timezone'))->subDay()->toDateString()])->save();
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('Show my photo on About Us')->assertDontSee(self::ON_ABOUT_LINE);

        // An ended board entry plus an open volunteer entry: the volunteer entry shows the member.
        $this->linkedEntry(null, 'governance');
        $this->actingAs($this->member)->get('/members/profile')->assertOk()->assertSee(self::ON_ABOUT_LINE);
    }

    public function test_profile_line_is_for_the_signed_in_members_own_link_only(): void
    {
        $this->linkedEntry(User::factory()->create());

        $this->actingAs($this->member)->get('/members/profile')->assertOk()->assertDontSee(self::ON_ABOUT_LINE);
    }

    public function test_profile_line_is_fixed_text_and_the_institution_stays_escaped(): void
    {
        $this->member->forceFill(['institution' => '<script>alert(1)</script> (example)'])->save();
        $this->linkedEntry();

        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee(self::ON_ABOUT_LINE)
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
    }

    public function test_member_cannot_change_another_members_switch(): void
    {
        $other = User::factory()->create();
        $this->linkedEntry($other);
        $this->linkedEntry();

        $this->actingAs($this->member)->put('/members/profile', $this->details(['show_photo_on_about' => '1', 'id' => $other->id, 'user_id' => $other->id, 'member' => $other->id]))->assertRedirect();

        $this->assertFalse((bool) $other->fresh()->show_photo_on_about);
        $this->assertTrue((bool) $this->member->fresh()->show_photo_on_about);
    }

    public function test_download_my_data_has_show_my_photo_on_about_us(): void
    {
        $this->assertFalse($this->actingAs($this->member)->get('/members/profile/data')->json('show_my_photo_on_about_us'));

        $this->member->forceFill(['show_photo_on_about' => true])->save();
        $this->assertTrue($this->actingAs($this->member)->get('/members/profile/data')->json('show_my_photo_on_about_us'));
    }

    public function test_download_my_data_lists_the_members_claims_without_ids(): void
    {
        $conference = Conference::factory()->create(['name' => 'ERNCX', 'status' => 'past']);
        $abstract = ConferenceAbstract::factory()->make(['title' => 'A downloaded title', 'authors' => ['Anna Berg', 'Carl Dahl']]);
        $abstract->conference_id = $conference->id;
        $abstract->status = 'published';
        $abstract->save();
        $other = User::factory()->create();
        (new ConferenceAbstractClaim)->forceFill([
            'conference_abstract_id' => $abstract->id, 'user_id' => $this->member->id, 'author_position' => 1, 'author_name' => 'Carl Dahl',
            'note' => 'My own note', 'status' => 'refused', 'refusal_reason' => 'Please ask the first author.', 'decided_at' => '2026-12-10 10:00:00',
        ])->save();
        (new ConferenceAbstractClaim)->forceFill([
            'conference_abstract_id' => $abstract->id, 'user_id' => $other->id, 'author_position' => 0, 'author_name' => 'Anna Berg',
            'note' => 'Somebody elses note', 'status' => 'open',
        ])->save();

        $response = $this->actingAs($this->member)->get('/members/profile/data')->assertOk();
        $claims = $response->json('abstract_claims');

        $this->assertCount(1, $claims);
        $this->assertSame(['conference', 'abstract_title', 'author_as_listed', 'note', 'status', 'refusal_reason', 'claimed_at', 'decided_at'], array_keys($claims[0]));
        $this->assertSame(['ERNCX', 'A downloaded title', 'Carl Dahl', 'My own note', 'Not confirmed', 'Please ask the first author.'], array_slice(array_values($claims[0]), 0, 6));
        $this->assertSame('2026-12-10T10:00:00+00:00', $claims[0]['decided_at']);
        $this->assertStringNotContainsString('Somebody elses note', $response->getContent());
        $this->assertStringNotContainsString('conference_abstract_id', $response->getContent());
    }

    /** The membership ends right after the request has read the signed-in member. */
    private function endMeanwhile(): void
    {
        $ended = false;
        User::retrieved(function (User $user) use (&$ended) {
            if (! $ended && $user->id === $this->member->id) {
                $ended = true;
                DB::table('users')->where('id', $user->id)->update(['approved_at' => null, 'membership_ended_at' => now(), 'first_name' => '', 'last_name' => '',
                    'email' => 'ended@members.invalid', 'institution' => null, 'interests' => null, 'city' => null, 'pending_email' => null]);
            }
        });
    }

    /** The request reads the member anew, as in real life. */
    private function asSignedIn(): static
    {
        return $this->withSession([Auth::guard()->getName() => $this->member->id]);
    }

    public function test_a_save_at_the_moment_the_membership_ends_writes_no_personal_data_back(): void
    {
        $this->endMeanwhile();
        $this->asSignedIn()->put('/members/profile', $this->details(['city' => 'Umea']))->assertNotFound();

        $row = DB::table('users')->where('id', $this->member->id)->first();
        $this->assertSame(['', '', null, null, null], [$row->first_name, $row->last_name, $row->institution, $row->interests, $row->city]);
    }

    public function test_a_new_address_at_the_moment_the_membership_ends_is_not_stored(): void
    {
        $this->endMeanwhile();
        $this->asSignedIn()->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])->assertNotFound();

        $this->assertNull(DB::table('users')->where('id', $this->member->id)->value('pending_email'));
        Mail::assertNothingSent();
    }

    public function test_confirming_an_address_at_the_moment_the_membership_ends_changes_nothing(): void
    {
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
        $link = $this->confirmLinkFromMail();
        $this->app['auth']->forgetGuards();
        $this->endMeanwhile();

        $this->asSignedIn()->get($link)->assertNotFound();

        $this->assertSame('ended@members.invalid', DB::table('users')->where('id', $this->member->id)->value('email'));
        Mail::assertNotSent(EmailChanged::class);
    }

    public function test_an_abstract_sent_without_signing_in_stays_the_reviewers_own_after_a_new_address(): void
    {
        $this->member->giveRole(Role::Reviewer);
        $mine = Submission::factory()->create(['user_id' => null, 'email' => 'maja@example.test']);
        DB::table('submissions')->where('id', $mine->id)->update(['email' => 'Maja@example.test', 'updated_at' => '2026-01-01 00:00:00']);
        $other = Submission::factory()->create(['user_id' => null, 'email' => 'somebody@example.test']);

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
        // Asking alone links nothing. One more arrives while the link is on its way.
        $this->assertNull($mine->fresh()->user_id);
        $late = Submission::factory()->create(['user_id' => null, 'email' => 'maja@example.test']);
        $this->actingAs($this->member->fresh())->get($this->confirmLinkFromMail())->assertSessionHasNoErrors();

        $member = $this->member->fresh();
        $this->assertSame('new@example.test', $member->email);
        foreach ([$mine, $late] as $submission) {
            $this->assertSame($member->id, $submission->fresh()->user_id);
            $this->assertTrue(SubmissionConflicts::isOwn($member, $submission->fresh()));
        }
        $this->assertSame('2026-01-01 00:00:00', DB::table('submissions')->where('id', $mine->id)->value('updated_at'));
        $this->assertNull($other->fresh()->user_id);
    }

    public function test_a_linked_draft_without_a_name_gets_the_members_name(): void
    {
        $this->member->giveRole(Role::Reviewer);
        $nameless = Submission::factory()->draft()->create(['user_id' => null, 'email' => 'maja@example.test', 'author_name' => null]);
        $named = Submission::factory()->draft()->create(['user_id' => null, 'email' => 'maja@example.test', 'author_name' => 'M. Lindqvist']);

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
        $this->actingAs($this->member->fresh())->get($this->confirmLinkFromMail())->assertSessionHasNoErrors();

        $this->assertSame([$this->member->id, 'Maja Lindqvist'], [$nameless->fresh()->user_id, $nameless->fresh()->author_name]);
        $this->assertSame([$this->member->id, 'M. Lindqvist'], [$named->fresh()->user_id, $named->fresh()->author_name]);
    }

    public function test_an_address_taken_meanwhile_links_nothing(): void
    {
        $this->member->giveRole(Role::Reviewer);
        $submission = Submission::factory()->create(['user_id' => null, 'email' => 'maja@example.test']);
        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
        User::factory()->create(['email' => 'new@example.test']);

        $this->actingAs($this->member->fresh())->get($this->confirmLinkFromMail())->assertRedirect('/members/profile');

        $this->assertSame('maja@example.test', $this->member->fresh()->email);
        $this->assertNull($submission->fresh()->user_id);
    }

    public function test_a_member_without_a_review_role_changes_the_address_and_nothing_is_linked(): void
    {
        $submission = Submission::factory()->create(['user_id' => null, 'email' => 'maja@example.test']);

        $this->actingAs($this->member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => 'password'])->assertSessionHasNoErrors();
        $this->actingAs($this->member->fresh())->get($this->confirmLinkFromMail())->assertSessionHasNoErrors();

        $this->assertSame('new@example.test', $this->member->fresh()->email);
        $this->assertNull($submission->fresh()->user_id);
    }

    public function test_a_reviewer_keeps_the_address_that_another_accounts_abstract_carries(): void
    {
        $this->member->giveRole(Role::Reviewer);
        $new = ['new_email' => 'new@example.test', 'current_password' => 'password'];
        $owner = User::factory()->create();
        $foreign = Submission::factory()->create(['user_id' => $owner->id, 'email' => 'maja@example.test']);

        $this->actingAs($this->member)->post('/members/profile/email', $new)->assertSessionHasErrors(['new_email' => ProfileController::OWN_SUBMISSION]);
        $this->assertNull($this->member->fresh()->pending_email);
        Mail::assertNothingSent();

        // It got the address while the link was on its way: refused at the link, and nothing else is linked either.
        $foreign->forceFill(['email' => 'somebody@example.test'])->save();
        $this->actingAs($this->member->fresh())->post('/members/profile/email', $new)->assertSessionHasNoErrors();
        $link = $this->confirmLinkFromMail();
        $foreign->forceFill(['email' => 'maja@example.test'])->save();
        $guest = Submission::factory()->create(['user_id' => null, 'email' => 'maja@example.test']);
        $this->actingAs($this->member->fresh())->get($link)->assertRedirect('/members/profile')->assertSessionHasErrors(['new_email' => ProfileController::OWN_SUBMISSION]);
        $this->assertSame('maja@example.test', $this->member->fresh()->email);
        $this->assertSame([$owner->id, null], [$foreign->fresh()->user_id, $guest->fresh()->user_id]);
    }

    public function test_the_download_holds_the_about_us_entries_the_team_sign_ins_and_the_role_history(): void
    {
        $other = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Admin']);
        $entry = TeamMember::create(['group' => 'board', 'name' => 'Maja Lindqvist', 'role_title' => 'Treasurer (example)', 'term_from' => '2025-01-01']);
        $entry->forceFill(['user_id' => $this->member->id])->save();
        TeamMember::create(['group' => 'board', 'name' => 'Somebody Else', 'role_title' => 'Chair (example)'])->forceFill(['user_id' => $other->id])->save();
        $this->travelTo('2026-12-20 10:00:00');
        TeamSignIn::write($this->member->id, str_repeat('a', 64));
        TeamSignIn::write($other->id, str_repeat('b', 64));
        MemberAdminLog::write(MemberAdminLog::ROLE_GIVEN, $other->id, $this->member->id, Role::Editor->value);
        MemberAdminLog::write(MemberAdminLog::ROLE_REMOVED, $other->id, $this->member->id, Role::Editor->value);
        MemberAdminLog::write(MemberAdminLog::ROLE_GIVEN, $this->member->id, $other->id, Role::Reviewer->value);

        $response = $this->actingAs($this->member)->get(route('members.profile.data'))->assertOk();
        $data = $response->json();

        $this->assertSame([['group' => 'Board Members', 'name' => 'Maja Lindqvist', 'affiliation' => null, 'role' => 'Treasurer (example)', 'in_office_from' => '2025-01-01', 'in_office_until' => null]], $data['about_us_entries']);
        $this->assertSame(['2026-12-20T10:00:00+00:00'], $data['sign_ins_with_a_team_role']);
        $this->assertSame([[Role::Editor->label(), 'given'], [Role::Editor->label(), 'removed']], array_map(fn ($row) => [$row['role'], $row['change']], $data['role_history']));
        foreach ([str_repeat('a', 64), 'Somebody Else', 'Ann', $other->email] as $never) {
            $this->assertStringNotContainsString($never, $response->getContent());
        }
    }

    /** R1-47: on until the member switches it off, so nothing changes for anybody by itself. */
    public function test_a_member_switches_messages_off_and_on(): void
    {
        $this->assertTrue($this->member->fresh()->members_may_write);
        $page = fn () => $this->actingAs($this->member->fresh())->get('/members/profile')->assertOk();
        $page()->assertSee('Members may write to me')->assertSee('Switch this off to stay listed without getting messages.');
        $box = '/id="f-members_may_write"[^>]*\schecked/';
        $this->assertMatchesRegularExpression($box, $page()->getContent());

        $this->actingAs($this->member)->put('/members/profile', $this->details(['listed_in_directory' => '1', 'open_to_collaboration' => '1']))->assertSessionHasNoErrors();
        $this->assertFalse($this->member->fresh()->members_may_write);
        $this->assertTrue($this->member->fresh()->isInDirectory());
        $this->assertDoesNotMatchRegularExpression($box, $page()->getContent());
        $this->assertFalse($this->actingAs($this->member->fresh())->get('/members/profile/data')->assertOk()->json('members_may_write_to_me'));

        $this->actingAs($this->member)->put('/members/profile', $this->details(['members_may_write' => '1']))->assertSessionHasNoErrors();
        $this->assertTrue($this->member->fresh()->members_may_write);
    }

    public function test_the_switch_of_another_member_cannot_be_changed_and_a_guest_is_sent_to_sign_in(): void
    {
        $other = User::factory()->create();
        $this->actingAs($this->member)->put('/members/profile', $this->details(['id' => $other->id, 'user_id' => $other->id, 'member' => $other->id]))->assertSessionHasNoErrors();
        $this->assertTrue($other->fresh()->members_may_write);
        $this->assertFalse($this->member->fresh()->members_may_write);

        $this->app['auth']->forgetGuards();
        $this->put('/members/profile', $this->details(['members_may_write' => '1']))->assertRedirect('/members/sign-in');
        $this->assertFalse($this->member->fresh()->members_may_write);
    }

    public function test_the_switch_stays_as_typed_after_a_refused_save(): void
    {
        $this->actingAs($this->member)->from('/members/profile')->put('/members/profile', $this->details(['first_name' => '']))->assertSessionHasErrors('first_name');

        $this->assertDoesNotMatchRegularExpression('/id="f-members_may_write"[^>]*\schecked/', $this->actingAs($this->member)->get('/members/profile')->getContent());
        $this->assertTrue($this->member->fresh()->members_may_write);
    }
}
