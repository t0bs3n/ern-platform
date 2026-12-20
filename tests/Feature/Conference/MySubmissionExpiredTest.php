<?php

namespace Tests\Feature\Conference;

use App\Members\AnonymizeMember;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesMemberSubmissions;
use Tests\TestCase;

/**
 * R5-16: a long text on the member's page meets an expired page (419) or the request limit (429). The text is view data of that one
 * answer, read from the post alone. The clock stands at 1 March 2027, 12:00 UTC. Invented data only.
 */
class MySubmissionExpiredTest extends TestCase
{
    use MakesMemberSubmissions;
    use RefreshDatabase;

    private const TYPED = 'A very distinct invented title for the expired page';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        Mail::fake();
    }

    private function expiredPost(Submission $row, ?User $as, array $headers = [], string $do = 'submit'): TestResponse
    {
        $this->app->instance('env', 'staging');
        $caller = $as !== null ? $this->actingAs($as) : $this;

        return $caller->withSession(['_token' => 'token'])
            ->post('/submissions/mine/'.$row->id, ['do' => $do, '_token' => 'old-token'] + $this->draftFields(['sub_title' => self::TYPED]), $headers);
    }

    public function test_a_419_with_the_owner_still_signed_in_gives_the_form_with_the_text_and_a_fresh_token(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'Stored invented title'], $member);
        $before = $row->fresh()->getAttributes();

        $page = $this->expiredPost($row, $member)->assertStatus(419)
            ->assertSee('The page was open for a long time. Your text is still here: please send it again.')
            ->assertSee(self::TYPED)->assertSee('name="_token"', false)->assertSee('Preview and submit');
        $this->assertStringNotContainsString('old-token', $page->getContent());
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();
    }

    public function test_a_419_signed_out_gives_the_posted_text_read_only_and_no_stored_data(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'Stored invented title', 'coauthors' => 'Stored Coauthor, Elsewhere (example)'], $member);
        $before = $row->fresh()->getAttributes();

        $page = $this->expiredPost($row, null)->assertStatus(419)
            ->assertSee('My submission')->assertSee('You were signed out because the page was open for a long time.')
            ->assertSee('Your text is still here, so that you can copy it. Nothing was stored.')
            ->assertSee(self::TYPED)->assertSee('Sign in')->assertSee(route('login'), false)
            ->assertDontSee('Stored invented title')->assertDontSee('Stored Coauthor')->assertDontSee($member->email)
            ->assertDontSee('<textarea', false)->assertDontSee('name="do"', false);
        $this->assertStringNotContainsString('old-token', $page->getContent());
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
        $this->assertSame($before, $row->fresh()->getAttributes());
        Mail::assertNothingSent();

        // The same answer for an id that does not exist: nothing is looked up by the id.
        $gone = clone $row;
        $gone->id = 999999;
        $this->expiredPost($gone, null)->assertStatus(419)->assertSee(self::TYPED);
    }

    public function test_a_419_for_an_account_the_gate_refuses_gets_the_signed_out_page_and_no_stored_data(): void
    {
        $owner = $this->member();
        [$row] = $this->makeDraft(['title' => 'Stored invented title', 'coauthors' => 'Stored Coauthor, Elsewhere (example)'], $owner);
        $owner->roles()->delete();
        $ended = $this->member();
        [$endedRow] = $this->makeDraft(['title' => 'Stored ended title'], $ended);
        app(AnonymizeMember::class)($ended, now());
        $endedRow->forceFill(['user_id' => $ended->id])->save();

        foreach ([[$row, $owner->fresh()], [$row, null], [$endedRow, $ended->fresh()]] as [$target, $as]) {
            $this->expiredPost($target, $as)->assertStatus(419)
                ->assertSee('You were signed out because the page was open for a long time.')->assertSee(self::TYPED)
                ->assertDontSee('Stored invented title')->assertDontSee('Stored ended title')->assertDontSee('Stored Coauthor')
                ->assertDontSee($target->email)->assertDontSee('<textarea', false);
        }
    }

    public function test_a_419_without_text_signed_out_shows_the_notice_and_no_text_card(): void
    {
        $this->app->instance('env', 'staging');

        $this->withSession(['_token' => 'token'])->post('/submissions/mine/1', ['do' => 'submit', '_token' => 'old-token'])->assertStatus(419)
            ->assertSee('You were signed out because the page was open for a long time.')->assertDontSee('Your text is still here');
    }

    public function test_a_419_from_another_site_is_plain(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft([], $member);

        $this->expiredPost($row, $member, ['Origin' => 'https://elsewhere.example.test'])->assertStatus(419)
            ->assertDontSee(self::TYPED)->assertDontSee('Your text is still here')->assertDontSee('You were signed out');
        $this->expiredPost($row, null, ['Origin' => 'https://elsewhere.example.test'])->assertStatus(419)
            ->assertDontSee(self::TYPED)->assertDontSee('You were signed out');
    }

    public function test_a_429_keeps_the_text_and_never_stores_it(): void
    {
        $member = $this->member();
        [$row] = $this->makeDraft(['title' => 'Stored invented title'], $member);
        $before = $row->fresh()->getAttributes();
        for ($i = 0; $i < 60; $i++) {
            $this->actingAs($member)->get('/submissions/mine/'.$row->id)->assertOk();
        }

        $this->postMine($member, $row, $this->draftFields(['sub_title' => self::TYPED]), 'draft')->assertStatus(429)
            ->assertSee(self::TYPED)->assertSee('Your text is still here.')->assertSee('Too many tries');
        $this->assertSame($before, $row->fresh()->getAttributes());
    }

    public function test_nothing_typed_is_in_the_session_the_cache_a_log_or_the_tables(): void
    {
        config(['session.driver' => 'database']);
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logged) {
            $logged[] = $e->message.json_encode($e->context);
        });
        $member = $this->member();
        [$row] = $this->makeDraft([], $member);

        $this->expiredPost($row, $member)->assertStatus(419)->assertSee(self::TYPED);
        $this->expiredPost($row, null)->assertStatus(419)->assertSee(self::TYPED);

        // The control: a session row exists, so a leak into it could be seen.
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        $decoded = DB::table('sessions')->get()->map(fn ($row) => base64_decode((string) $row->payload))->all();
        $all = json_encode([$decoded, DB::table('sessions')->get(), DB::table('submissions')->get(), DB::table('content_log')->get(), DB::table('jobs')->get(), $logged]);
        $this->assertStringNotContainsString('very distinct invented title', (string) $all);
        $this->assertStringNotContainsString('very distinct invented title', implode('', $decoded));
    }
}
