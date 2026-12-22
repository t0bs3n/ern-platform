<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\LectureProposal;
use App\Models\User;
use App\Teaching\ProposalLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Signed-in pages are not stored by the browser (R1-27, SEC-24).
 */
class NoStoreTest extends TestCase
{
    use RefreshDatabase;

    private function assertNoStore(TestResponse $response, string $what): void
    {
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $what);
    }

    /** @return array<string, array{0: Role}> */
    public static function signedInRoles(): array
    {
        return ['member' => [Role::Member], 'admin' => [Role::Admin]];
    }

    #[DataProvider('signedInRoles')]
    public function test_member_pages_are_not_stored(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create(['listed_in_directory' => true]);
        $other = User::factory()->create(['listed_in_directory' => true]);

        foreach (['/members', '/members/profile', '/members/directory', '/members/'.$other->slug, '/saved', '/members/no-such-person'] as $address) {
            $this->assertNoStore($this->actingAs($user)->get($address), $address);
        }
    }

    public function test_the_concern_form_is_not_stored(): void
    {
        config(['ern.concern.address' => 'ombudsperson@example.test']);

        $this->assertNoStore($this->get('/report-a-concern'), 'concern form, guest');
        $this->assertNoStore($this->actingAs(User::factory()->create())->get('/report-a-concern'), 'concern form, member');
        $this->assertNoStore($this->post('/report-a-concern', []), 'concern form, refused');
    }

    public function test_the_submit_tab_is_not_stored(): void
    {
        $this->travelTo('2027-03-01 12:00:00');
        Conference::factory()->upcoming()->create([
            'slug' => 'exnext', 'submissions_on_platform' => true, 'submission_deadline_at' => '2027-03-10 04:59:00', 'submission_strands' => ['Technology'],
        ]);

        $this->assertNoStore($this->get('/conferences/exnext/submit'), 'submit tab, guest');
        $this->assertNoStore($this->actingAs(User::factory()->create())->get('/conferences/exnext/submit'), 'submit tab, member');
        $this->assertNoStore($this->post('/conferences/exnext/submit', ['do' => 'submit']), 'submit tab, refused');
        $this->assertNoStore($this->post('/conferences/exnext/submit', ['do' => 'preview']), 'submit tab, preview refused');
    }

    public function test_every_admin_tab_is_not_stored(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $addresses = ['/admin', '/admin/members', '/admin/conference', '/admin/system', '/admin/teaching', '/admin/teaching/library', '/admin/teaching/proposals', '/admin/content', '/admin/database', '/admin/database/entries', '/admin/nothing-here'];
        foreach ($addresses as $address) {
            $this->assertNoStore($this->actingAs($admin)->get($address), $address);
        }
    }

    public function test_refusals_and_redirects_in_the_private_areas_are_not_stored(): void
    {
        $member = User::factory()->create();

        $this->assertNoStore($this->actingAs($member)->get('/admin'), 'forbidden');
        auth()->logout();
        $this->assertNoStore($this->get('/members'), 'guest redirected to sign-in');
        $this->assertNoStore($this->get('/admin/members'), 'guest redirected from admin');
    }

    public function test_the_sign_in_page_and_saved_page_are_not_stored_for_guests(): void
    {
        $this->assertNoStore($this->get('/members/sign-in'), 'sign-in');
        $this->assertNoStore($this->get('/saved'), 'saved, guest');
    }

    public function test_a_signed_in_visitor_on_a_public_page_and_a_signed_in_404(): void
    {
        $member = User::factory()->create();

        $this->assertNoStore($this->actingAs($member)->get('/'), 'home');
        $this->assertNoStore($this->actingAs($member)->get('/database'), 'database');
        $this->assertNoStore($this->actingAs($member)->get('/database/no-such-entry'), 'public 404');
    }

    public function test_downloads_and_streams_get_the_header_too(): void
    {
        $member = User::factory()->create();
        $file = tempnam(sys_get_temp_dir(), 'ern');
        file_put_contents($file, 'x');

        Route::middleware('web')->get('/members/profile/test-download', fn () => response()->download($file));
        Route::middleware('web')->get('/members/profile/test-stream', fn () => response()->streamDownload(fn () => print ('x'), 'x.txt'));

        $this->assertNoStore($this->actingAs($member)->get('/members/profile/test-download'), 'download');
        $this->assertNoStore($this->actingAs($member)->get('/members/profile/test-stream'), 'stream');
        unlink($file);
    }

    public function test_the_feeds_keep_their_own_caching_also_for_a_signed_in_visitor(): void
    {
        $member = User::factory()->create();

        // Guest answers first, before anyone is signed in.
        $guestNews = $this->get('/feed/news.xml')->headers->get('Cache-Control');
        $this->app['auth']->forgetGuards();

        $news = $this->actingAs($member)->get('/feed/news.xml')->headers->get('Cache-Control');
        $this->assertSame($guestNews, $news);
        $this->assertStringNotContainsString('no-store', (string) $news);

        $header = (string) $this->actingAs($member)->get('/feed/database.xml')->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $header);
        $this->assertStringContainsString('max-age=900', $header);
        $this->assertStringNotContainsString('no-store', $header);
    }

    public function test_public_pages_for_a_guest_are_unchanged(): void
    {
        foreach (['/', '/database', '/news', '/imprint'] as $address) {
            $header = (string) $this->get($address)->headers->get('Cache-Control');
            $this->assertStringNotContainsString('no-store', $header, $address);
        }
    }

    /** R1-69: on a shared computer the Back button must not show what somebody typed into the membership form. */
    public function test_the_membership_form_is_not_kept_by_the_browser(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->get('/join')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->from('/join')->post('/join', ['first_name' => 'Invented'])->headers->get('Cache-Control'));
    }

    public function test_a_deliberate_max_age_is_kept_and_a_plain_no_cache_is_replaced(): void
    {
        $member = User::factory()->create();

        Route::middleware('web')->get('/members/profile/test-cached', fn () => response('x')->header('Cache-Control', 'private, max-age=600'));
        Route::middleware('web')->get('/members/profile/test-no-cache', fn () => response('x')->header('Cache-Control', 'no-cache'));

        $this->assertSame('max-age=600, private', $this->actingAs($member)->get('/members/profile/test-cached')->headers->get('Cache-Control'));
        $this->assertNoStore($this->actingAs($member)->get('/members/profile/test-no-cache'), 'plain no-cache');
    }

    public function test_my_lectures_is_never_stored_for_a_guest_either(): void
    {
        // The guest page and the private link carry no sign-in, but they can show a speaker's own proposal (R3-15).
        $token = ProposalLink::issue(LectureProposal::factory()->create());

        foreach (['/teaching/my-lectures', '/teaching/my-lectures/'.$token, '/teaching/my-lectures/'.str_repeat('x', 48)] as $address) {
            $this->assertStringContainsString('no-store', (string) $this->get($address)->headers->get('Cache-Control'), 'private');
        }
        $this->assertStringNotContainsString('no-store', (string) $this->get('/teaching')->headers->get('Cache-Control'));
        // "Send me my link again" (R3-16): the answer to the form is never stored either.
        $this->assertStringContainsString('no-store', (string) $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test'])->headers->get('Cache-Control'));
    }

    public function test_the_submission_pages_are_never_stored_for_a_guest_either(): void
    {
        // The page behind an author's private link can show a draft or a submission (R5-04).
        foreach (['/submissions/'.str_repeat('x', 48), '/submissions/short'] as $address) {
            $this->assertStringContainsString('no-store', (string) $this->get($address)->headers->get('Cache-Control'), $address);
        }
        $this->assertStringContainsString('no-store', (string) $this->post('/submissions/'.str_repeat('x', 48), ['do' => 'draft'])->headers->get('Cache-Control'));
        // "Send me my link again" (R5-06): the page and the answer.
        $this->assertStringContainsString('no-store', (string) $this->get('/submissions/link')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->post('/submissions/link', ['email' => 'author@example.test'])->headers->get('Cache-Control'));
    }
}
