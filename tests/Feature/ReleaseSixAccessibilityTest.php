<?php

namespace Tests\Feature;

use App\Database\DigestStopLink;
use App\Mail\SavedSearchDigest;
use App\Models\Event;
use App\Models\PressItem;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/**
 * R6-18: the accessibility and phone pass of release 6, as R1-20, R3-28 and R5-23. A file of its own and not `PublicPagesTest`,
 * because the stop page needs an invented member with an e-mail sent and the calendar file needs an entry at a pinned clock.
 * Every member, source, headline and event is invented.
 */
class ReleaseSixAccessibilityTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    /** The views and mails of release 6 (R6-01 to R6-13). */
    private const VIEWS = [
        'members/articles.blade.php', 'members/press.blade.php', 'members/_tabs.blade.php', 'members/index.blade.php',
        'saved/index.blade.php', 'saved/_searches.blade.php', 'saved/stop.blade.php', 'saved/stopped.blade.php', 'saved/stop-invalid.blade.php',
        'admin/content/index.blade.php', 'admin/content/press.blade.php', 'admin/content/_press-row.blade.php', 'admin/content/press-sources.blade.php',
        'admin/content/press-source-form.blade.php', 'admin/content/press-source-delete.blade.php',
        'events/index.blade.php', 'news/index.blade.php',
        'mail/saved-search-digest.blade.php', 'mail/saved-search-digest-text.blade.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2027-06-01 12:00:00', 'UTC'));
    }

    private function assertOneHeadingAndTitle(TestResponse $response, string $address): void
    {
        $html = (string) $response->getContent();

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html), $address.' should have exactly one h1');
        $this->assertSame(1, preg_match('#<title>\s*([^<]*\S)\s*</title>#', $html), $address.' should have a page title');
        $this->assertSame(1, preg_match('#<html[^>]* lang="en"#', $html), $address.' should declare its language');
    }

    /** No frame, and no script, style sheet or image from another host. */
    private function assertNothingFromOutside(TestResponse $response, string $address): void
    {
        $html = (string) $response->getContent();
        $host = preg_quote(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost', '#');

        $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|frameset|embed|object)\b/i', $html, $address.' should have no frame');
        preg_match_all('/<(?:script|img|link)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $matches);
        foreach ($matches[0] as $i => $tag) {
            if (str_starts_with($tag, '<link') && ! str_contains($tag, 'rel="stylesheet"')) {
                continue;
            }
            $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.$host.'[/:])#i', $matches[1][$i], $address.' loads from outside: '.$tag);
        }
    }

    public function test_the_new_public_addresses_have_one_h1_and_a_title_and_the_calendar_file_is_a_calendar(): void
    {
        $member = User::factory()->create();
        $stop = DigestStopLink::url(DigestStopLink::issue($member));
        $path = (string) parse_url($stop, PHP_URL_PATH);

        $this->assertOneHeadingAndTitle($this->get($path)->assertOk(), 'the stop page');
        $this->assertOneHeadingAndTitle($this->get('/saved/stop-emails/'.str_repeat('x', 48))->assertNotFound(), 'the page of a link that does not work (404 on purpose)');
        $this->assertOneHeadingAndTitle($this->post($path)->assertOk(), 'the page after stopping');

        $event = Event::create(['title' => 'A meeting (example)', 'kind' => 'Association', 'date' => '2027-09-16', 'all_day' => true, 'timezone' => 'Europe/Oslo']);
        $file = $this->get('/events/event-'.$event->id.'.ics')->assertOk();
        $this->assertSame('text/calendar; charset=UTF-8', $file->headers->get('Content-Type'));
        $timed = Event::create(['title' => 'A timed meeting (example)', 'kind' => 'Association', 'date' => '2027-09-17', 'all_day' => false,
            'starts_at' => CarbonImmutable::parse('2027-09-17 14:00', 'Europe/Oslo')->utc(), 'timezone' => 'Europe/Oslo']);
        $this->assertSame('text/calendar; charset=UTF-8', $this->get('/events/event-'.$timed->id.'.ics')->assertOk()->headers->get('Content-Type'));
        $this->get('/events')->assertSee('<li class="x-item" data-conference-zone="Europe/Oslo">', false);
        $this->assertOneHeadingAndTitle($this->get('/events')->assertOk(), '/events');
    }

    public function test_the_member_tabs_the_stop_page_and_events_load_nothing_from_outside(): void
    {
        $member = User::factory()->create();
        $source = $this->makeSource();
        $this->makeItem($source, ['status' => PressItem::SHOWN, 'decided_at' => now()]);
        Event::create(['title' => 'A meeting (example)', 'kind' => 'Association', 'date' => '2027-09-16', 'all_day' => true, 'timezone' => 'Europe/Oslo']);
        $stop = (string) parse_url(DigestStopLink::url(DigestStopLink::issue($member)), PHP_URL_PATH);

        $this->assertNothingFromOutside($this->get($stop)->assertOk(), 'the stop page');
        $this->assertNothingFromOutside($this->get('/events')->assertOk(), '/events');
        foreach (['/members/articles', '/members/press'] as $address) {
            $response = $this->actingAs($member)->get($address)->assertOk();
            $this->assertOneHeadingAndTitle($response, $address);
            $this->assertNothingFromOutside($response, $address);
        }
        // The headline itself leaves the site only when clicked, in a new tab that is announced.
        $this->actingAs($member)->get('/members/press')
            ->assertSee('target="_blank" rel="noopener noreferrer"', false)
            ->assertSee('(opens in a new tab)');
    }

    public function test_no_view_or_mail_of_release_six_prints_unescaped_text(): void
    {
        foreach (self::VIEWS as $view) {
            $path = resource_path('views/'.$view);
            $this->assertFileExists($path);
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($path), $view.' prints unescaped text');
        }
    }

    public function test_the_saved_search_email_wraps_long_words_on_a_phone(): void
    {
        // A search word or the 48-character stop link would otherwise run off a phone screen (found in R6-18).
        $mail = new SavedSearchDigest(1, [[
            'label' => str_repeat('Averylongsearchword', 5), 'searchUrl' => url('/database?q=x'), 'more' => 0,
            'entries' => [['title' => 'An invented study (example)', 'url' => url('/database/invented'), 'authors' => 'Example, A.', 'year' => 2026, 'type' => 'Journal article']],
        ]], url('/saved/stop-emails/'.str_repeat('a', 48)), url('/saved'));

        $this->assertMatchesRegularExpression('/<body style="[^"]*overflow-wrap: anywhere;[^"]*word-break: break-word;/', $mail->render());
    }
}
