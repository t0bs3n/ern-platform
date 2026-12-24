<?php

namespace Tests\Feature\Members;

use App\Mail\ApplicationDeclined;
use App\Mail\WelcomeMember;
use App\Members\ActivationLink;
use App\Models\MembershipApplication;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ApprovalHelpersTest extends TestCase
{
    use RefreshDatabase;

    public function test_slugs_come_from_the_name_and_avoid_reserved_and_taken_ones(): void
    {
        $this->assertMatchesRegularExpression('/^tomas-herrera-[a-z0-9]{6}$/', User::uniqueSlug('Tomás', 'Herrera'));
        $this->assertMatchesRegularExpression('/^sign-in-[a-z0-9]{6}$/', User::uniqueSlug('Sign', 'In'));
        $this->assertMatchesRegularExpression('/^member-[a-z0-9]{6}$/', User::uniqueSlug('李', '华'));
        $this->assertLessThanOrEqual(157, strlen(User::uniqueSlug(str_repeat('a', 100), str_repeat('b', 100))));

        $endings = ['aaaaaa', 'bbbbbb'];
        User::factory()->create(['slug' => 'ada-example-aaaaaa']);
        Str::createRandomStringsUsing(function () use (&$endings): string {
            return array_shift($endings);
        });
        try {
            $this->assertSame('ada-example-bbbbbb', User::uniqueSlug('Ada', 'Example'));
        } finally {
            Str::createRandomStringsNormally();
        }
    }

    /** R1-77: whoever takes the name of a hidden member learns nothing from the new address. */
    public function test_the_address_does_not_tell_that_a_hidden_member_has_the_same_name(): void
    {
        User::factory()->create(['first_name' => 'Zora', 'last_name' => 'Quill', 'slug' => User::uniqueSlug('Zora', 'Quill'), 'listed_in_directory' => false]);

        $this->assertMatchesRegularExpression('/^zora-quill-[a-z0-9]{6}$/', User::uniqueSlug('Zora', 'Quill'));
        $this->assertMatchesRegularExpression('/^nora-nobody-[a-z0-9]{6}$/', User::uniqueSlug('Nora', 'Nobody'));
    }

    public function test_the_activation_link_works_expires_and_cannot_be_changed(): void
    {
        $member = User::factory()->withoutPassword()->create();
        $other = User::factory()->withoutPassword()->create();
        $link = ActivationLink::for($member);

        // Since R1-11 the refusals are friendly pages: 403 for a broken link, 410 for an expired one.
        $this->get($link)->assertOk()->assertSee('Welcome to ERN');
        $this->get(str_replace('/activate/'.$member->id, '/activate/'.$other->id, $link))->assertForbidden();
        $this->get($link.'x')->assertForbidden();

        $this->travel(7)->days();
        $this->travel(1)->minutes();
        $this->get($link)->assertStatus(410)->assertSee('This link has expired');
    }

    public function test_the_deletion_job_deletes_declined_applications_after_30_days_only(): void
    {
        $old = MembershipApplication::factory()->create(['status' => MembershipApplication::DECLINED, 'decided_at' => now()->subDays(30)->subMinute()]);
        $recent = MembershipApplication::factory()->create(['status' => MembershipApplication::DECLINED, 'decided_at' => now()->subDays(29)]);
        $open = MembershipApplication::factory()->create(['created_at' => now()->subYear()]);

        $this->artisan('ern:delete-declined-applications')->expectsOutput('Deleted 1 declined application(s).')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($open);
    }

    public function test_the_deletion_job_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:delete-declined-applications'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    public function test_the_welcome_e_mail_has_both_versions_and_no_details(): void
    {
        $member = User::factory()->withoutPassword()->create(['first_name' => 'Noor', 'institution' => 'Secret University (example)']);
        $mail = new WelcomeMember($member);

        $mail->assertHasSubject('Welcome to the Esports Research Network');
        $this->assertSame('mail.welcome-member-text', $mail->content()->text);
        $mail->assertSeeInHtml('Welcome to ERN');
        $mail->assertSeeInHtml('The board has confirmed your membership. Choose a password to open the member area.');
        $mail->assertSeeInHtml('Set your password');
        $mail->assertSeeInText('/members/activate/'.$member->id);
        $mail->assertSeeInText('7 days');
        $mail->assertDontSeeInHtml('Secret University');
        $mail->assertDontSeeInText('Secret University');
    }

    public function test_the_declined_e_mail_names_no_decider_and_no_reason(): void
    {
        $mail = new ApplicationDeclined(MembershipApplication::factory()->create(['first_name' => '<b>Linh</b>']));

        $mail->assertHasSubject('Your application to the Esports Research Network');
        $mail->assertSeeInHtml('&lt;b&gt;Linh&lt;/b&gt;', false);
        $mail->assertSeeInHtml('The board has decided not to confirm your application.');
        $mail->assertSeeInText('30 days from now');
        $mail->assertDontSeeInHtml('reason');
        $mail->assertDontSeeInHtml('Admin');
    }
}
