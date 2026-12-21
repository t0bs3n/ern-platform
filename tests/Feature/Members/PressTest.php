<?php

namespace Tests\Feature\Members;

use App\Enums\Role;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

class PressTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-10 12:00');
    }

    /** @param array<string, mixed> $attributes */
    private function shown(PressSource $source, string $title, array $attributes = []): PressItem
    {
        return $this->makeItem($source, $attributes + ['title' => $title, 'status' => PressItem::SHOWN]);
    }

    private function member(): User
    {
        return User::factory()->create();
    }

    public function test_only_shown_headlines_appear_never_waiting_left_out_or_taken_down(): void
    {
        $source = $this->makeSource();
        $this->shown($source, 'Shown headline');
        $this->makeItem($source, ['title' => 'Waiting headline', 'status' => PressItem::WAITING]);
        $this->makeItem($source, ['title' => 'Left out headline', 'status' => PressItem::LEFT_OUT]);
        $this->makeItem($source, ['title' => 'Taken down headline', 'status' => PressItem::LEFT_OUT, 'decided_at' => now()]);

        $response = $this->actingAs($this->member())->get('/members/press')->assertOk()->assertSee('Shown headline');
        foreach (['Waiting headline', 'Left out headline', 'Taken down headline'] as $absent) {
            $response->assertDontSee($absent);
        }
        $response->assertSee('Press <small>1</small>', false);
    }

    public function test_order_lead_line_chips_and_the_row_shape(): void
    {
        $one = $this->makeSource(['name' => 'Radar (example)', 'last_success_at' => '2027-03-01 05:30:00']);
        $two = $this->makeSource(['name' => 'Advocate (example)', 'last_success_at' => '2027-03-08 05:30:00']);
        $this->makeSource(['name' => 'Silent (example)']);
        $this->shown($one, 'Middle', ['published_at' => '2027-03-05 10:00:00', 'category' => 'Business']);
        $this->shown($two, 'Newest', ['published_at' => '2027-03-09 10:00:00']);
        $this->shown($one, 'Oldest', ['published_at' => '2027-03-01 10:00:00']);

        $this->actingAs($this->member())->get('/members/press')->assertOk()
            ->assertSeeInOrder(['Newest', 'Middle', 'Oldest'])
            ->assertSee('Collected automatically from the sources below, last on 8 March 2027. Each headline opens the original article at its source.')
            ->assertSee('Radar (example) · 5 March 2027')
            ->assertSee('Business')
            ->assertSee('(opens in a new tab)')
            ->assertSee('All sources')
            ->assertSee('Advocate (example)')
            ->assertDontSee('Silent (example)');
    }

    public function test_the_source_filter_and_forged_values(): void
    {
        $one = $this->makeSource(['name' => 'Radar (example)']);
        $two = $this->makeSource(['name' => 'Advocate (example)']);
        $empty = $this->makeSource(['name' => 'Silent (example)']);
        $this->shown($one, 'From radar');
        $this->shown($two, 'From advocate');
        $me = $this->actingAs($this->member());

        $me->get('/members/press?source='.$one->id)->assertSee('From radar')->assertDontSee('From advocate')
            ->assertSee('href="'.route('members.press', ['source' => $one->id]).'" aria-current="page"', false);
        foreach (['abc', '999999', '-1', '1.5', '0', (string) $empty->id, '1 OR 1=1', '99999999999999999999999'] as $forged) {
            $me->get('/members/press?source='.rawurlencode($forged))->assertOk()->assertSee('From radar')->assertSee('From advocate');
        }
        $me->get('/members/press?source[]=1')->assertOk()->assertSee('From radar')->assertSee('From advocate');
    }

    public function test_every_outside_link_is_https_noopener_and_an_unsafe_link_shows_as_plain_text(): void
    {
        $source = $this->makeSource();
        $good = $this->shown($source, 'Good link');
        $other = $this->shown($source, 'Other host', ['url' => 'https://elsewhere.example.net/a']);
        $http = $this->shown($source, 'Plain http', ['url' => 'http://'.$source->siteHost().'/a']);
        $user = $this->shown($source, 'With user', ['url' => 'https://bob@'.$source->siteHost().'/a']);

        $html = $this->actingAs($this->member())->get('/members/press')->assertOk()
            ->assertSee('Other host')->assertSee('Plain http')->assertSee('With user')->getContent();

        $this->assertStringContainsString('href="'.$good->url.'" target="_blank" rel="noopener noreferrer"', $html);
        foreach ([$other->url, $http->url, $user->url] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
        preg_match_all('/<li class="x-item">.*?<\/li>/s', $html, $rows);
        $list = implode('', $rows[0]);
        $this->assertCount(4, $rows[0]);
        preg_match_all('/<a [^>]*href="([^"]+)"[^>]*target="_blank"[^>]*>/', $list, $m);
        $this->assertCount(1, $m[1]);
        $this->assertStringStartsWith('https://', $m[1][0]);
        $this->assertStringContainsString('rel="noopener noreferrer"', $m[0][0]);
        $this->assertSame(1, substr_count($html, '(opens in a new tab)'));
    }

    public function test_outside_text_is_escaped_and_the_page_holds_no_outside_image_or_script(): void
    {
        $source = $this->makeSource(['name' => '<b>Src</b> (example)']);
        $this->shown($source, '<script>alert(1)</script> & more', ['category' => '<i>Cat</i>']);

        $html = $this->actingAs($this->member())->get('/members/press')->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &amp; more', $html);
        $this->assertStringNotContainsString('<b>Src</b>', $html);
        $this->assertStringNotContainsString('<i>Cat</i>', $html);
        $this->assertDoesNotMatchRegularExpression('/<img[^>]+src="https?:\/\/(?!'.preg_quote(parse_url(url('/'), PHP_URL_HOST), '/').')/', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_empty_text_one_h1_and_the_tab_row(): void
    {
        $html = $this->actingAs($this->member())->get('/members/press')->assertOk()
            ->assertSee('No headlines yet.')
            ->assertDontSee('last on')
            ->assertSee('Press <small>0</small>', false)
            ->assertSee('href="'.route('members.press').'" aria-current="page"', false)
            ->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        $tabs = substr($html, (int) strpos($html, 'class="x-tabs'), 900);
        $this->assertSame(1, substr_count($tabs, 'aria-current="page"'));
        $this->assertLessThan(strpos($html, 'Directory'), strpos($html, 'Press <small>'));
        $this->assertGreaterThan(strpos($html, 'New articles <small>'), strpos($html, 'Press <small>'));

        // The tab shows on the other pages with the same count.
        $this->shown($this->makeSource(), 'One');
        $this->get('/members')->assertSee('Press <small>1</small>', false);
        $this->get('/members/articles')->assertSee('Press <small>1</small>', false);
    }

    public function test_the_older_link_keeps_the_source_filter(): void
    {
        $source = $this->makeSource();
        foreach (range(1, 51) as $n) {
            $this->shown($source, 'Paged '.$n, ['published_at' => now()->subMinutes($n)]);
        }
        $html = $this->actingAs($this->member())->get('/members/press?source='.$source->id)->getContent();

        $this->assertMatchesRegularExpression('#href="[^"]*/members/press\?[^"]*source='.$source->id.'[^"]*page=2[^"]*"|href="[^"]*/members/press\?[^"]*page=2[^"]*source='.$source->id.'[^"]*"#', html_entity_decode($html));
    }

    public function test_fifty_a_page_and_the_query_count_does_not_grow(): void
    {
        $source = $this->makeSource();
        foreach (range(1, 55) as $n) {
            $this->shown($source, 'Row '.$n, ['published_at' => now()->subMinutes($n)]);
        }
        $me = $this->actingAs($this->member());
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/members/press')->assertOk();

            return count(DB::getQueryLog());
        };
        $count(); // the first request also loads the member's roles
        $before = $count();

        $me->get('/members/press')->assertSee('Row 50')->assertDontSee('Row 51')->assertSee('Older headlines');
        $me->get('/members/press?page=2')->assertSee('Row 51')->assertSee('Newer headlines');

        foreach (range(56, 80) as $n) {
            $this->shown($this->makeSource(), 'Row '.$n);
        }
        $this->assertSame($before, $count());
    }

    public function test_guests_unapproved_and_ended_members_are_refused(): void
    {
        $this->shown($this->makeSource(), 'A secret headline');

        $this->get('/members/press')->assertRedirect('/members/sign-in');
        $this->actingAs(User::factory()->unapproved()->create())->get('/members/press')->assertForbidden()->assertDontSee('A secret headline');
        $this->actingAs(User::factory()->create(['membership_ended_at' => now()]))->get('/members/press')
            ->assertForbidden()->assertDontSee('A secret headline');
    }

    /** @return array<string, array{Role}> */
    public static function otherRoles(): array
    {
        return ['editor' => [Role::Editor], 'admin' => [Role::Admin], 'reviewer' => [Role::Reviewer]];
    }

    #[DataProvider('otherRoles')]
    public function test_members_with_other_roles_pass_too(Role $role): void
    {
        $this->shown($this->makeSource(), 'Seen by all members');
        $this->actingAs(User::factory()->withRoles($role)->create())->get('/members/press')->assertOk()->assertSee('Seen by all members');
    }
}
