<?php

namespace Tests\Feature;

use App\Atlas\Topics;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-29: the accessibility and phone pass of release 9, as R6-18. Everybody here is invented. */
class ReleaseNineAccessibilityTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    /** The views that release 9 made. */
    private const VIEWS = [
        'admin/database/_people.blade.php', 'admin/database/_person-tag.blade.php', 'admin/database/_review-work.blade.php', 'admin/database/_similar.blade.php',
        'admin/database/people.blade.php', 'admin/database/person.blade.php', 'admin/database/person-delete.blade.php', 'admin/database/person-objection.blade.php',
        'admin/database/reports.blade.php', 'admin/database/review.blade.php', 'members/_atlas.blade.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function check(TestResponse $response, string $address): void
    {
        $html = (string) $response->getContent();
        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html), $address.' should have exactly one h1');
        $this->assertSame(1, preg_match('#<title>\s*([^<]*\S)\s*</title>#', $html), $address.' should have a page title');
        $this->assertSame(1, preg_match('#<html[^>]* lang="en"#', $html), $address.' should declare its language');
        $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|frameset|embed|object)\b/i', $html, $address.' should have no frame');
        $host = preg_quote(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost', '#');
        preg_match_all('/<(?:script|img|link)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $found);
        foreach ($found[0] as $i => $tag) {
            if (! str_starts_with($tag, '<link') || preg_match('/rel="(?:stylesheet|preload|preconnect|icon)"/', $tag)) {
                $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.$host.'[/:])#i', $found[1][$i], $address.' loads from outside: '.$tag);
            }
        }
    }

    public function test_every_public_address_has_one_h1_a_title_and_nothing_from_outside(): void
    {
        $person = $this->person('Ada Example');
        $this->publication(['title' => 'A work in Germany'])->setCountries(['DE']);
        $this->built();
        $theme = Topics::themesOf('is-it-a-sport')[0];
        $work = $this->publication();
        $work->setTopics(['is-it-a-sport']);
        $work->setThemes([$theme]);

        foreach (['/atlas', '/atlas/topics/is-it-a-sport', '/atlas/themes/'.$theme, '/atlas/countries/de', '/atlas/gaps', '/atlas/people', '/atlas/people?q=nobody',
            '/atlas/people/'.$person->slug, '/atlas/report', '/atlas/report?person='.$person->slug.'&about=objection', '/database?topic=is-it-a-sport'] as $address) {
            $this->check($this->get($address)->assertOk(), $address);
        }
        $member = User::factory()->create(['listed_in_directory' => true]);
        $this->check($this->actingAs($member)->get('/atlas/people/'.$person->slug.'/this-is-me')->assertOk(), 'This is me');
        $this->check($this->get('/atlas/people/nobody-at-all')->assertNotFound(), 'an unknown person');
    }

    public function test_the_atlas_without_scripts_is_a_list_with_links(): void
    {
        $this->publication()->setCountries(['DE']);
        $this->built();
        $html = (string) $this->get('/atlas')->assertOk()->getContent();
        // The drawing is hidden until the script has it ready.
        $this->assertMatchesRegularExpression('/<section class="x-atlas" id="atlas"[^>]* hidden/', $html);
        $this->assertSame(1, preg_match('#<section id="atlas-list">.*?</section>#s', $html, $list));
        $this->assertSame(20, substr_count($list[0], url('/atlas/topics').'/'));
        foreach (['/atlas/people', '/atlas/gaps', '/atlas/countries/de'] as $address) {
            $this->assertStringContainsString('href="'.url($address).'"', $list[0]);
        }
    }

    public function test_no_new_view_prints_unescaped_text(): void
    {
        $views = [...array_map(fn (string $view) => resource_path('views/'.$view), self::VIEWS), ...glob(resource_path('views/atlas/*.blade.php'))];
        $this->assertGreaterThan(19, count($views));
        foreach ($views as $view) {
            $this->assertFileExists($view);
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($view), $view.' prints unescaped text');
        }
    }

    public function test_the_drawings_are_one_stop_for_the_tab_key_and_say_what_changed_once(): void
    {
        $script = (string) file_get_contents(public_path('js/atlas.js'));
        // Only manyDots() and the table of the gaps give a circle or a cell the 0. The browser checks are in docs/briefs/R9-29.md.
        $this->assertStringNotContainsString("attr('tabindex', 0)", $script);
        $this->assertSame(5, substr_count($script, 'manyDots('));
        $this->assertStringContainsString('else if (!playing && ', $script);
        $this->assertMatchesRegularExpression('/if \(played\) \{\s+announce\(\);/', $script);
        $this->get('/atlas')->assertOk();
        $this->built();
        $this->get('/atlas')->assertSee('id="atlas-said" role="status"', false)->assertSee('aria-describedby="atlas-keys"', false);
    }

    public function test_a_gap_has_a_sign_and_the_menu_follows_the_text_size(): void
    {
        $css = (string) file_get_contents(public_path('css/ern.css'));
        $this->assertStringContainsString('.x-atlas-gaps .x-gap::before, .x-atlas-sheet .x-gap::before { content: "▽ "', $css);
        $this->assertStringContainsString('@media (min-width: 68.75em) {', $css);
        $this->assertStringContainsString('@media (max-width: 68.74em) {', $css);
        $this->assertStringNotContainsString('1100px', $css);
        $this->assertStringNotContainsString('1099px', $css);
    }
}
