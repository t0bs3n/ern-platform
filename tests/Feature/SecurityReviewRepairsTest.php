<?php

namespace Tests\Feature;

use App\Admin\Attention;
use App\Conference\SubmissionLimits;
use App\Enums\Role;
use App\Members\MemberImportFile;
use App\Members\MembershipKindsFile;
use App\Models\TeamMember;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Teaching\ProposalLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Tests\TestCase;

/** The repairs of the security and privacy reviews of 24 December 2026 (R1-72) that have no better place. */
class SecurityReviewRepairsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    public function test_the_site_answers_for_its_own_host_name_only(): void
    {
        config(['app.url' => 'https://ern.example']);
        $this->app->instance('env', 'staging');

        $this->get('https://ern.example/')->assertOk();
        $this->get('https://other.ern.example/')->assertBadRequest();
        $this->get('https://ern.example.evil.example/')->assertBadRequest();
    }

    /** @return array<string, array{string, int}> */
    public static function forms(): array
    {
        return [
            'Join ERN' => ['/join', 5],
            'Forgot your password?' => ['/members/forgot-password', 10],
        ];
    }

    /** One connection often owns a whole /56 block of IPv6, so counting single addresses is no limit. */
    #[DataProvider('forms')]
    public function test_the_limits_count_an_ipv6_block_as_one_network(string $url, int $limit): void
    {
        Mail::fake();
        $send = fn (string $address, int $n) => $this->withServerVariables(['REMOTE_ADDR' => $address])
            ->post($url, ['email' => 'person'.$n.'@example.test'])->getStatusCode();
        for ($i = 1; $i <= $limit; $i++) {
            $this->assertNotSame(429, $send('2001:db8:1:1::'.dechex($i), $i));
        }

        $this->assertSame(429, $send('2001:db8:1:1::ffff', 98));
        $this->assertNotSame(429, $send('2001:db8:1:200::1', 99));
    }

    public function test_a_search_uses_the_first_ten_words(): void
    {
        $query = PublicationQuery::fromArray(['q' => implode(' ', range('a', 'z'))]);

        $this->assertSame(range('a', 'j'), $query->words());
    }

    public function test_a_member_list_that_lies_on_the_server_for_a_day_is_named_to_admins_only(): void
    {
        $disk = Storage::fake('local');
        foreach ([MemberImportFile::PATH, MembershipKindsFile::PATH] as $path) {
            $disk->put($path, 'x');
        }
        $lines = function (Role $role): string {
            $this->actingAs(User::factory()->withRoles($role)->create());

            return implode("\n", array_column(app(Attention::class)->forCurrentUser(), 'text'));
        };
        $this->assertStringNotContainsString('still on the server', $lines(Role::Admin));

        touch($disk->path(MemberImportFile::PATH), now()->subHours(25)->getTimestamp());
        $this->assertStringContainsString('The file members.csv with details of members is still on the server.', $lines(Role::Admin));
        $this->assertStringNotContainsString('membership-kinds.csv', $lines(Role::Admin));
        $this->assertStringNotContainsString('still on the server', $lines(Role::Editor));
    }

    public function test_about_us_has_no_link_to_a_member_who_asked_to_leave(): void
    {
        $member = User::factory()->create(['listed_in_directory' => true, 'slug' => 'invented-person']);
        $entry = new TeamMember;
        $entry->forceFill(['user_id' => $member->id, 'group' => 'board', 'name' => 'Invented Person', 'role_title' => 'Board member', 'position' => 1])->save();
        $shown = fn () => TeamMember::query()->withAccount()->find($entry->id);
        $this->assertSame('invented-person', $shown()->researcherSlug());

        $member->forceFill(['membership_end_requested_at' => now()])->save();
        $this->assertNull($shown()->researcherSlug());
    }

    public function test_a_reached_limit_of_the_site_is_logged(): void
    {
        Log::spy();
        for ($i = 0; $i < SubmissionLimits::PER_SITE_PER_DAY; $i++) {
            RateLimiter::hit('submission-site', 86400);
            RateLimiter::hit('proposal-site', 86400);
        }

        $this->assertTrue(SubmissionLimits::siteReached(null));
        $this->assertTrue(ProposalLimits::siteReached(null));

        Log::shouldHaveReceived('warning')->with('The daily limit of the site for abstracts was reached.', ['kind' => 'submissions'])->once();
        Log::shouldHaveReceived('warning')->with('The daily limit of the site for lecture proposals was reached.', [])->once();
    }
}
