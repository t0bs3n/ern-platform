<?php

namespace Tests\Feature\Members;

use App\Enums\Role;
use App\Mail\MembershipEndRequested;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R1-53: "End my membership" follows the statutes (§ 6): leaving is a declaration, the board does not decide. */
class LeavingWordingTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutDefer();
        Mail::fake();
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
        $this->member = User::factory()->create([
            'first_name' => 'Maja', 'last_name' => 'Lindqvist', 'slug' => 'maja-lindqvist',
            'email' => 'maja@example.test', 'institution' => 'Nordic University (example)',
        ]);
    }

    private function fresh(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
    }

    public function test_the_profile_card_says_sending_ends_the_membership(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('End my membership')
            ->assertSee('Sending this ends your ERN membership. The board does not have to agree and there is no notice period (§ 6 of the statutes). The board confirms by e-mail. Within one month your account is anonymized: your name and contact details are removed from the platform. Your name stays where it belongs to a record: attendance and candidates of a General Assembly, submissions and lectures.')
            ->assertSee('<button class="btn btn-outline" type="submit">End my membership</button>', false)
            ->assertSee('I want to end my ERN membership')
            ->assertDontSee('Nothing is deleted until the board has spoken with you.')
            ->assertDontSee('Send the request');
    }

    public function test_sending_still_needs_the_confirmation_box(): void
    {
        $this->actingAs($this->member)->post('/members/profile/end-membership')
            ->assertSessionHasErrors(['confirm' => 'Please check the box to confirm.']);

        Mail::assertNothingSent();
        $this->assertNull($this->member->fresh()->membership_end_requested_at);
    }

    public function test_after_sending_the_profile_shows_the_date_instead_of_the_form_and_the_form_returns_when_handled(): void
    {
        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1'])->assertRedirect('/members/profile');

        $this->actingAs($this->member)->get('/members/profile')->assertOk()
            ->assertSee('You left ERN on '.now()->setTimezone(config('ern.event_timezone'))->format('j F Y').'.')
            ->assertSee('Your account is anonymized within one month.')
            ->assertDontSee('I want to end my ERN membership')
            ->assertDontSee('<button class="btn btn-outline" type="submit">End my membership</button>', false)
            ->assertDontSee('action="'.route('members.profile.end').'"', false);

        $this->actingAs($this->admin)->delete('/admin/members/'.$this->member->id.'/end-request')->assertRedirect();

        $this->actingAs($this->member->fresh())->get('/members/profile')->assertOk()
            ->assertSee('I want to end my ERN membership')
            ->assertSee('<button class="btn btn-outline" type="submit">End my membership</button>', false)
            ->assertDontSee('You left ERN on');
    }

    public function test_the_e_mail_says_the_member_has_left_and_names_the_one_month_limit(): void
    {
        $this->member->update(['interests' => 'Secret interests', 'discord_name' => 'secret.discord', 'orcid' => '0000-0002-1825-0097']);
        $mail = new MembershipEndRequested($this->member->fresh());

        $mail->assertHasSubject('A member has left ERN');
        $mail->assertHasReplyTo('maja@example.test');

        $must = [
            'A member has left ERN with',
            'Maja Lindqvist',
            'maja@example.test',
            'Leaving needs no agreement and has no notice period (§ 6 of the statutes).',
            'within one month',
            'The platform has not deleted anything yet.',
        ];
        $mustNot = ['confirm before you end the membership', 'Secret interests', 'secret.discord', '0000-0002-1825-0097', 'Nordic University'];

        // The HTML version and the mailable's own text version.
        foreach ($must as $sentence) {
            $mail->assertSeeInHtml($sentence, false);
            $mail->assertSeeInText($sentence);
        }
        foreach ($mustNot as $sentence) {
            $mail->assertDontSeeInHtml($sentence, false);
            $mail->assertDontSeeInText($sentence);
        }
    }

    public function test_the_admin_pages_say_left_on_and_not_asked_to_end(): void
    {
        $this->member->forceFill(['membership_end_requested_at' => '2026-11-20 10:00:00'])->save();

        foreach (['/admin/members', '/admin/members/'.$this->member->id] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk()
                ->assertSee('Left on 20 November 2026')
                ->assertDontSee('Asked to end the membership on');
        }
        $this->fresh()->actingAs($this->admin)->get('/admin/members/'.$this->member->id.'/end')->assertOk()
            ->assertSee('Left on 20 November 2026')
            ->assertDontSee('Asked to end the membership on');
    }

    public function test_left_on_shows_only_for_a_member_with_an_open_request(): void
    {
        $handled = User::factory()->create(['first_name' => 'Hanna', 'last_name' => 'Handled', 'membership_end_requested_at' => now()->subDays(2)]);
        $this->actingAs($this->admin)->delete('/admin/members/'.$handled->id.'/end-request')->assertRedirect();
        $this->assertNull($handled->fresh()->membership_end_requested_at);

        foreach (['/admin/members', '/admin/members/'.$this->member->id, '/admin/members/'.$handled->id] as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk()->assertDontSee('Left on');
        }
        $this->fresh()->actingAs($this->admin)->get('/admin/members/'.$handled->id.'/end')->assertOk()->assertDontSee('Left on');
    }

    public function test_the_old_sentences_are_gone_from_the_code(): void
    {
        $old = [
            'Nothing is deleted until the board has spoken with you',
            'The board will contact you. Nothing is deleted until then.',
            'confirm before you end the membership',
            'Only after the board has agreed.',
            'the board said no',
            'Asked to end the membership on',
            'The board decides outside the platform',
        ];

        foreach ([app_path(), resource_path('views')] as $dir) {
            foreach (File::allFiles($dir) as $file) {
                $content = $file->getContents();
                foreach ($old as $sentence) {
                    $this->assertStringNotContainsString($sentence, $content, $file->getPathname().' still holds: '.$sentence);
                }
            }
        }
    }

    public function test_a_member_cannot_end_another_membership(): void
    {
        $other = User::factory()->create(['first_name' => 'Olaf', 'last_name' => 'Other']);

        $this->fresh()->actingAs($this->member)->get('/admin/members/'.$other->id.'/end')->assertForbidden();
        $this->fresh()->actingAs($this->member)->post('/admin/members/'.$other->id.'/end')->assertForbidden();

        $other = $other->fresh();
        $this->assertSame('Olaf', $other->first_name);
        $this->assertTrue($other->isApproved());
        $this->assertNull($other->membership_ended_at);
        $this->assertSame(0, MemberAdminLog::count());
    }

    public function test_a_guest_cannot_send_the_leaving_request(): void
    {
        $this->post('/members/profile/end-membership', ['confirm' => '1'])->assertRedirect('/members/sign-in');

        Mail::assertNothingSent();
        $this->assertNull($this->member->fresh()->membership_end_requested_at);
    }

    /** R1-83: the step is one query on the table of all members. */
    public function test_leaving_changes_no_other_member(): void
    {
        $other = User::factory()->create();
        $rows = fn (): array => DB::table('users')->where('id', '!=', $this->member->id)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $before = $rows();

        $this->actingAs($this->member)->post('/members/profile/end-membership', ['confirm' => '1'])->assertRedirect('/members/profile');

        $this->assertNotNull($this->member->fresh()->membership_end_requested_at);
        $this->assertNull($other->fresh()->membership_end_requested_at);
        $this->assertSame($before, $rows());
    }
}
