<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-16: who may download the calendar file, which conferences answer 404, and the limits. Invented data only. */
class ConferenceAgendaCalendarAccessTest extends TestCase
{
    use MakesAgenda;
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAgenda();
        $this->member = User::factory()->create();
    }

    private function fileUrl(string $slug = 'exconfag'): string
    {
        return '/conferences/'.$slug.'/agenda.ics';
    }

    /** @param  list<int>  $ids */
    private function postIds(string $slug, array $ids, ?User $user = null)
    {
        $this->app->instance('env', 'staging');
        $test = $user === null ? $this : $this->actingAs($user);

        return $test->withSession(['_token' => 'token'])->post($this->fileUrl($slug), ['ids' => $ids, '_token' => 'token']);
    }

    public function test_a_guest_get_is_sent_to_sign_in(): void
    {
        $this->inAgenda($this->member, $this->talk('Invented talk'));

        $this->get($this->fileUrl())->assertRedirect('/members/sign-in');
    }

    public function test_an_account_without_member_area_gets_403(): void
    {
        $this->inAgenda($this->member, $this->talk('Invented talk'));

        foreach ([$this->noRole(), User::factory()->unapproved()->create()] as $user) {
            $this->actingAs($user)->get($this->fileUrl())->assertForbidden();
        }
    }

    public function test_a_member_passes(): void
    {
        $this->inAgenda($this->member, $this->talk('Invented talk'));

        $this->actingAs($this->member)->get($this->fileUrl())->assertOk();
    }

    public function test_unknown_draft_unpublished_and_closed_answer_404_on_get_and_post(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);
        $draft = $this->makeAgendaConference('exdraft', Conference::DRAFT);
        $unpublished = $this->makeAgendaConference('exunpub');
        $unpublished->forceFill(['program_published_at' => null])->save();

        foreach (['exunknown', 'exdraft', 'exunpub'] as $slug) {
            $this->actingAs($this->member)->get($this->fileUrl($slug))->assertNotFound();
            $this->postIds($slug, [$slot->id])->assertNotFound();
        }
        $this->assertSame(Conference::DRAFT, $draft->status);

        $this->travelTo('2028-02-10 12:00:00');
        $this->actingAs($this->member)->get($this->fileUrl())->assertNotFound();
        $this->postIds('exconfag', [$slot->id])->assertNotFound();
    }

    public function test_post_404_comes_before_the_body(): void
    {
        // A body that would be refused still answers 404 for a conference that does not exist: nothing is read first.
        $this->postIds('exunknown', [])->assertNotFound();
        $this->postIds('exunknown', ['abc'])->assertNotFound();
        $this->assertNull(session('agenda_calendar_status'));
    }

    public function test_put_and_delete_answer_405(): void
    {
        $this->actingAs($this->member)->put($this->fileUrl())->assertStatus(405);
        $this->actingAs($this->member)->delete($this->fileUrl())->assertStatus(405);
        $this->put($this->fileUrl())->assertStatus(405);
        $this->delete($this->fileUrl())->assertStatus(405);
    }

    public function test_the_guest_post_needs_the_csrf_token(): void
    {
        $slot = $this->talk('Invented talk');
        $this->app->instance('env', 'staging');

        $this->post($this->fileUrl(), ['ids' => [$slot->id]])->assertStatus(419);
        $this->withSession(['_token' => 'token'])->post($this->fileUrl(), ['ids' => [$slot->id], '_token' => 'token'])->assertOk();
    }

    public function test_the_member_download_is_limited_to_10_a_minute(): void
    {
        $this->inAgenda($this->member, $this->talk('Invented talk'));
        $other = User::factory()->create();
        $this->inAgenda($other, $this->talk('Invented other talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00'));

        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($this->member)->get($this->fileUrl())->assertOk();
        }
        $this->actingAs($this->member)->get($this->fileUrl())->assertStatus(429);
        $this->actingAs($other)->get($this->fileUrl())->assertOk();
        $this->assertTrue(RateLimiter::tooManyAttempts(md5('conference-agenda-ics'.LimitKey::for('agenda-ics-member', (string) $this->member->id)), 10));
        // Its own limit: the plus button's 60 a minute is not used up.
        $this->assertFalse(RateLimiter::tooManyAttempts(md5('conference-agenda'.LimitKey::for('agenda-member', (string) $this->member->id)), 1));
    }

    public function test_the_guest_post_is_limited_to_10_a_minute_per_network(): void
    {
        $slot = $this->talk('Invented talk');

        for ($i = 0; $i < 10; $i++) {
            $this->postIds('exconfag', [$slot->id])->assertOk();
        }
        // Counted on every post, also a refused one.
        $this->postIds('exconfag', [$slot->id])->assertStatus(429);
        $this->postIds('exconfag', [])->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
        $this->postIds('exconfag', [$slot->id])->assertOk();
    }
}
