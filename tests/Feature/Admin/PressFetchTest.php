<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CollectsPress;
use Tests\TestCase;

/** R6-03: "Collect now" on the list of press sources. */
class PressFetchTest extends TestCase
{
    use CollectsPress;
    use RefreshDatabase;

    private const HOST = 'press-a.example.org';

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPress();
        $this->editor = User::factory()->withRoles(Role::Editor)->create();
    }

    protected function tearDown(): void
    {
        $this->tearDownPress();
        parent::tearDown();
    }

    private function collect(PressSource $source, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->editor)->post(route('admin.content.press.sources.fetch', $source));
    }

    public function test_collect_now_redirects_with_the_count(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        $this->collect($source)->assertRedirect(route('admin.content.press.sources.index'))->assertSessionHas('status', 'Collected: 3 new headlines.');

        $this->assertSame(3, PressItem::query()->count());
        $this->assertSame(0, ContentLog::query()->count());
        // The page shows the sentence.
        $this->followingRedirects()->actingAs($this->editor)->post(route('admin.content.press.sources.fetch', $source))->assertSee('Collected: 0 new headlines.');
    }

    public function test_one_new_headline_is_singular(): void
    {
        $source = $this->sourceOn(self::HOST);
        $feed = '<rss version="2.0"><channel><item><title>One</title><link>https://press-a.example.org/one</link><guid>1</guid></item></channel></rss>';
        $this->feedAnswers(self::HOST, $feed);

        $this->collect($source)->assertSessionHas('status', 'Collected: 1 new headline.');
    }

    /** @return array<string, array{int, string, string}> */
    public static function problems(): array
    {
        return [
            'timeout' => [0, 'timeout', 'The feed could not be reached in time.'],
            'too large' => [200, 'too-large', 'The feed is larger than 2 MB.'],
            'moved' => [301, 'moved', 'The feed has moved. Check its address.'],
            'error' => [503, 'answer-503', 'The feed answered with an error (503).'],
            'not a feed' => [200, 'not-a-feed', 'This is not an RSS or Atom feed.'],
        ];
    }

    #[DataProvider('problems')]
    public function test_each_problem_shows_its_sentence(int $status, string $word, string $sentence): void
    {
        $source = $this->sourceOn(self::HOST);
        match ($word) {
            'timeout' => $this->answers[self::HOST] = Http::failedConnection('cURL error 28: Operation timed out'),
            'too-large' => $this->feedAnswers(self::HOST, str_repeat('a', 3 * 1024 * 1024)),
            'not-a-feed' => $this->feedAnswers(self::HOST, '<html></html>'),
            default => $this->feedAnswers(self::HOST, '', $status),
        };

        $this->collect($source)->assertRedirect(route('admin.content.press.sources.index'))->assertSessionHas('status', $sentence);

        $this->assertSame($word, $source->fresh()->last_problem);
    }

    public function test_the_other_problems_show_their_sentence(): void
    {
        $refused = $this->sourceOn(self::HOST);
        $this->resolver->set(self::HOST, ['10.0.0.5']);
        $this->collect($refused)->assertSessionHas('status', 'This address is not allowed.');

        $empty = $this->sourceOn('press-b.example.org');
        $this->feedAnswers('press-b.example.org', $this->fixture('empty-channel.xml', 'press-b.example.org'));
        $this->collect($empty)->assertSessionHas('status', 'The feed had no headlines.');

        $links = $this->sourceOn('press-c.example.org');
        $this->feedAnswers('press-c.example.org', '<rss version="2.0"><channel><item><title>x</title><link>https://elsewhere.example.net/x</link></item></channel></rss>');
        $this->collect($links)->assertSessionHas('status', 'The headlines link to another site. Check the website address.');

        $broken = $this->sourceOn('press-d.example.org');
        $this->answers['press-d.example.org'] = Http::failedConnection('cURL error 7: Failed to connect');
        $this->collect($broken)->assertSessionHas('status', 'The last collection did not work.');
    }

    public function test_a_paused_source_is_refused_without_a_request(): void
    {
        $source = $this->sourceOn(self::HOST, ['status' => PressSource::PAUSED]);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        $this->collect($source)->assertRedirect(route('admin.content.press.sources.index'))->assertSessionHas('status', 'This source is paused. Resume it first.');

        Http::assertNothingSent();
        $this->assertSame([], $this->resolver->calls);
        $this->assertNull($source->fresh()->last_fetched_at);
    }

    public function test_a_busy_source_is_refused_without_a_request(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));
        $lock = Cache::lock('press-fetch:'.$source->id, 60);
        $this->assertTrue($lock->get());

        $this->collect($source)->assertSessionHas('status', 'This source is being collected right now. Please try again in a minute.');

        Http::assertNothingSent();
        $this->assertNull($source->fresh()->last_fetched_at);
    }

    public function test_the_seventh_collection_in_an_hour_is_refused_and_another_editor_is_not(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        foreach (range(1, 6) as $_) {
            $this->collect($source)->assertSessionHas('status');
        }
        $this->assertCount(6, $this->resolver->calls);

        $this->collect($source)->assertRedirect(route('admin.content.press.sources.index'))
            ->assertSessionHas('status', 'You collected six times in the last hour. Please try again later.');
        $this->assertCount(6, $this->resolver->calls);

        // Another account has its own count; an hour later the first one may collect again.
        $other = User::factory()->withRoles(Role::Admin)->create();
        $this->collect($source, $other)->assertSessionHas('status', 'Collected: 0 new headlines.');
        $this->assertCount(7, $this->resolver->calls);
        $this->travel(61)->minutes();
        $this->collect($source)->assertSessionHas('status', 'Collected: 0 new headlines.');
    }

    public function test_the_button_shows_on_active_rows_only(): void
    {
        $active = $this->sourceOn(self::HOST, ['name' => 'Active one (example)']);
        $paused = $this->sourceOn('press-b.example.org', ['name' => 'Paused one (example)', 'status' => PressSource::PAUSED]);

        $html = $this->actingAs($this->editor)->get(route('admin.content.press.sources.index'))->assertOk()->getContent();

        $this->assertStringContainsString(route('admin.content.press.sources.fetch', $active), $html);
        $this->assertStringNotContainsString(route('admin.content.press.sources.fetch', $paused), $html);
        $this->assertSame(1, substr_count($html, 'Collect now'));
    }

    public function test_a_problem_of_the_last_collection_shows_in_the_list(): void
    {
        $source = $this->sourceOn(self::HOST);
        $source->forceFill(['last_problem' => 'links-refused'])->save();

        $this->actingAs($this->editor)->get(route('admin.content.press.sources.index'))
            ->assertSee('The headlines link to another site. Check the website address.');
    }

    public function test_get_on_the_fetch_address_answers_405(): void
    {
        $source = $this->sourceOn(self::HOST);

        $this->actingAs($this->editor)->get(route('admin.content.press.sources.fetch', $source))->assertStatus(405);
        Http::assertNothingSent();
    }

    public function test_the_csrf_check_stays_on(): void
    {
        $source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));

        // The framework skips the CSRF check while tests run, unless the environment is not "testing".
        $this->app->instance('env', 'staging');
        $address = route('admin.content.press.sources.fetch', $source);

        $this->actingAs($this->editor)->post($address)->assertStatus(419);
        Http::assertNothingSent();
        $this->actingAs($this->editor)->withSession(['_token' => 'token'])->post($address, ['_token' => 'token'])->assertRedirect(route('admin.content.press.sources.index'));
        Http::assertSentCount(1);
    }
}
