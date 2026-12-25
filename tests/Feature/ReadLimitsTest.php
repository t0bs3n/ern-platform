<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\LimitKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-45: the search of the Database, and the feeds with the calendar, answer 300 requests a minute from one network. */
class ReadLimitsTest extends TestCase
{
    use RefreshDatabase;

    private const NETWORK = '203.0.113.7';

    /** As if this network had asked so many times in this minute. */
    private function used(string $limiter, int $times): void
    {
        $network = LimitKey::network(Request::create('/', 'GET', server: ['REMOTE_ADDR' => self::NETWORK]));
        RateLimiter::increment(md5($limiter.LimitKey::for($limiter.'-net', $network)), 60, $times);
    }

    private function from_(string $ip): static
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_the_301st_search_in_a_minute_gets_the_plain_page(): void
    {
        $this->used('database-search', 299);
        $this->from_(self::NETWORK)->get('/database?q=esports')->assertOk();

        $this->from_(self::NETWORK)->get('/database?q=esports')->assertStatus(429)->assertHeader('Retry-After')->assertSee('Too many requests. Please try again later.');
        $this->from_('203.0.113.8')->get('/database?q=esports')->assertOk();
        $this->from_(self::NETWORK)->get('/feed/database.xml')->assertOk();
    }

    public function test_a_member_counts_with_the_network(): void
    {
        $this->used('database-search', 300);

        $this->actingAs(User::factory()->create())->from_(self::NETWORK)->get('/database')->assertStatus(429);
    }

    /** @return array<string, array{string}> */
    public static function feeds(): array
    {
        return ['news' => ['/feed/news.xml'], 'database' => ['/feed/database.xml'], 'calendar' => ['/events.ics']];
    }

    #[DataProvider('feeds')]
    public function test_the_feeds_share_one_limit_and_a_refusal_is_not_kept_by_a_cache(string $url): void
    {
        $this->used('public-feeds', 299);
        $this->from_(self::NETWORK)->get('/events.ics')->assertOk();

        $refused = $this->from_(self::NETWORK)->get($url)->assertStatus(429)->assertHeader('Retry-After');
        $this->assertStringNotContainsString('public', (string) $refused->headers->get('Cache-Control'));
        $this->assertSame([], $refused->headers->getCookies());

        $this->from_('203.0.113.8')->get($url)->assertOk();
        $this->from_(self::NETWORK)->get('/database')->assertOk();
    }
}
