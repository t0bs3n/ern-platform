<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/**
 * R5-40: the sign-in ran out while a long text was typed. A current browser sends `Sec-Fetch-Site: same-origin`, which the framework's
 * request check lets through without a token; `auth` then refuses the guest. For the member's page, the review and the decision the
 * posted text is shown read-only, built from the post alone. The request check runs for real here (environment "staging", no skip).
 * Everything is invented.
 */
class SignInRanOutTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    private const TYPED = 'A very distinct invented Quokka text <b>with markup</b>';

    /** @var list<string> */
    private array $logged = [];

    /** @var array{Submission, SubmissionReview, Submission}|null */
    private ?array $built = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        Mail::fake();
        Event::listen(MessageLogged::class, function (MessageLogged $event): void {
            $this->logged[] = $event->message.json_encode($event->context);
        });
        // As on a server: the token is checked. No session, no token: only the browser's header lets a post through.
        $this->app->instance('env', 'staging');
    }

    /** @return array{Submission, SubmissionReview, Submission} the member's draft, an open review and its submission */
    private function rows(): array
    {
        if ($this->built !== null) {
            return $this->built;
        }
        $member = $this->member();
        [$draft] = $this->makeDraft(['title' => 'Stored invented title'], $member);
        $conference = Conference::factory()->upcoming()->create(['slug' => 'ernc28', 'name' => 'ERNC28', 'submissions_on_platform' => true]);
        $submission = Submission::factory()->create(['conference_id' => $conference->id, 'title' => 'Stored Zebrafish title']);
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create();
        $review = SubmissionReview::factory()->create(['submission_id' => $submission->id, 'reviewer_id' => $reviewer->id]);

        return $this->built = [$draft, $review, $submission];
    }

    /** @return array<string, array{string}> */
    public static function forms(): array
    {
        return ['member page' => ['mine'], 'review' => ['review'], 'decision' => ['decision']];
    }

    private function save(string $form, array $headers): TestResponse
    {
        [$draft, $review, $submission] = $this->rows();
        $headers += ['Sec-Fetch-Site' => 'same-origin'];

        return match ($form) {
            'mine' => $this->withHeaders($headers)->post('/submissions/mine/'.$draft->id, ['do' => 'submit'] + $this->draftFields(['sub_title' => self::TYPED])),
            'review' => $this->withHeaders($headers)->put('/admin/conference/reviews/'.$review->id, ['recommendation' => 'accept', 'comments' => self::TYPED]),
            'decision' => $this->withHeaders($headers)->put('/admin/conference/'.$submission->conference->slug.'/submissions/'.$submission->id.'/decision', ['do' => 'save', 'result' => 'accept', 'feedback' => self::TYPED]),
        };
    }

    private function counts(): array
    {
        return [DB::table('submissions')->count(), DB::table('submission_reviews')->count(), SubmissionDecision::count(), ContentLog::count(), DB::table('sessions')->count()];
    }

    #[DataProvider('forms')]
    public function test_a_same_site_post_without_sign_in_shows_the_escaped_text_and_stores_nothing(string $form): void
    {
        $this->beforeDeadline();
        $this->rows();
        $before = $this->counts();
        $stored = Submission::orderBy('id')->get()->map->getAttributes()->all();
        $reviews = SubmissionReview::orderBy('id')->get()->map->getAttributes()->all();
        $decisions = SubmissionDecision::orderBy('id')->get()->map->getAttributes()->all();

        $page = $this->save($form, []);

        $page->assertStatus(419)->assertSee('Sign in')->assertSee(route('login'), false)
            ->assertSee('A very distinct invented Quokka text &lt;b&gt;with markup&lt;/b&gt;', false)
            ->assertDontSee('<b>with markup</b>', false)
            ->assertDontSee('Stored invented title')->assertDontSee('Stored Zebrafish')->assertDontSee('ERNC28-')
            ->assertDontSee('Mira');
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $page->headers->get('Cache-Control'));
        $this->assertNotNull($page->headers->get('X-Frame-Options'));
        if ($form !== 'mine') {
            $page->assertSee('Your sign-in ran out');
        } else {
            $page->assertSee('You were signed out because the page was open for a long time.')->assertSee('Nothing was stored.');
        }
        $this->assertSame(Submission::orderBy('id')->get()->map->getAttributes()->all(), $stored);
        $this->assertSame(SubmissionReview::orderBy('id')->get()->map->getAttributes()->all(), $reviews);
        $this->assertSame(SubmissionDecision::orderBy('id')->get()->map->getAttributes()->all(), $decisions);
        $this->assertSame($before[0], $this->counts()[0]);
        $this->assertSame(array_slice($before, 0, 4), array_slice($this->counts(), 0, 4));
        Mail::assertNothingSent();
        foreach ($this->logged as $line) {
            $this->assertStringNotContainsString('Quokka', $line);
        }
    }

    #[DataProvider('forms')]
    public function test_a_post_from_another_site_gets_the_normal_sign_in_redirect(string $form): void
    {
        $this->beforeDeadline();

        $this->save($form, ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(419)->assertDontSee('Quokka')->assertDontSee('sign-in ran out');
        // Without the browser's header the request check wants a token: a post with a valid token from a foreign origin.
        $this->save($form, ['Sec-Fetch-Site' => 'same-site', 'Origin' => 'https://evil.example.test'])->assertDontSee('Quokka');
        // A foreign Origin together with a "same-origin" claim is still not the site itself.
        $this->save($form, ['Origin' => 'https://evil.example.test'])->assertDontSee('Quokka')->assertDontSee('sign-in ran out');
    }

    #[DataProvider('forms')]
    public function test_the_normal_redirect_is_kept_when_the_request_check_is_not_the_blocker(string $form): void
    {
        $this->beforeDeadline();
        [$draft, $review, $submission] = $this->rows();
        // The test run switches the token check off again: only `auth` answers, and the redirect is the normal one for a post
        // that is not from the site itself.
        $this->app->instance('env', 'testing');
        $url = ['mine' => '/submissions/mine/'.$draft->id, 'review' => '/admin/conference/reviews/'.$review->id,
            'decision' => '/admin/conference/ernc28/submissions/'.$submission->id.'/decision'][$form];
        $call = $form === 'mine' ? 'post' : 'put';

        $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->{$call}($url, ['comments' => 'Quokka', 'feedback' => 'Quokka'])->assertRedirect(route('login'));
        $this->withHeaders(['Origin' => 'https://evil.example.test'])->{$call}($url, ['comments' => 'Quokka'])->assertRedirect(route('login'));
        // No header at all: not guessed to be from the site.
        $this->{$call}($url, ['comments' => 'Quokka'])->assertRedirect(route('login'));
    }

    public function test_a_get_and_every_other_guest_request_keep_the_sign_in_redirect(): void
    {
        $this->beforeDeadline();
        [$draft, $review, $submission] = $this->rows();

        foreach (['/submissions/mine/'.$draft->id, '/admin/conference/reviews/'.$review->id, '/admin/conference/reviews', '/admin/conference/ernc28/submissions/'.$submission->id, '/members'] as $url) {
            $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->get($url)->assertRedirect(route('login'));
        }
        // A same-site post to another member-only action is not one of the three.
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->put('/members/profile', ['comments' => 'Quokka'])->assertRedirect(route('login'));
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->post('/members/profile/end-membership', ['comments' => 'Quokka'])->assertRedirect(route('login'));
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->post('/admin/conference/reviews/'.$review->id.'/conflict', ['comments' => 'Quokka'])
            ->assertRedirect(route('login'));
    }

    public function test_a_signed_in_save_is_unchanged(): void
    {
        $this->beforeDeadline();
        [$draft, $review] = $this->rows();

        $this->actingAs($review->reviewer)->withHeaders(['Sec-Fetch-Site' => 'same-origin'])
            ->put('/admin/conference/reviews/'.$review->id, ['recommendation' => 'accept', 'comments' => self::TYPED])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame('open', $review->fresh()->status);
        $this->assertSame(self::TYPED, $review->fresh()->comments);

        $member = $draft->user;
        $this->actingAs($member)->withHeaders(['Sec-Fetch-Site' => 'same-origin'])
            ->post('/submissions/mine/'.$draft->id, ['do' => 'draft'] + $this->draftFields(['sub_title' => 'Saved invented title']))
            ->assertOk()->assertDontSee('sign-in ran out')->assertDontSee('signed out');
        $this->assertSame('Saved invented title', $draft->fresh()->title);
    }

    public function test_a_post_without_text_shows_the_notice_and_a_text_box_only_for_what_was_typed(): void
    {
        $this->beforeDeadline();
        [$draft, $review] = $this->rows();

        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->put('/admin/conference/reviews/'.$review->id, [])
            ->assertStatus(419)->assertSee('Your sign-in ran out')->assertSee('Sign in');
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->post('/submissions/mine/'.$draft->id, ['do' => 'submit'])
            ->assertStatus(419)->assertDontSee('Your text is still here');
    }

    #[DataProvider('forms')]
    public function test_a_json_request_keeps_the_framework_401(string $form): void
    {
        $this->beforeDeadline();

        $this->save($form, ['Accept' => 'application/json'])->assertStatus(401)->assertDontSee('Quokka');
    }
}
