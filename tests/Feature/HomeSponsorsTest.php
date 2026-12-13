<?php

namespace Tests\Feature;

use App\Models\Conference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesSponsors;
use Tests\TestCase;

/** R4-34: the band "Thank you to our sponsors" on the start page. Invented sponsors only. */
class HomeSponsorsTest extends TestCase
{
    use MakesSponsors;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2026-12-13 10:00:00');
    }

    private function upcoming(): Conference
    {
        return Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11']);
    }

    public function test_only_the_level_main_sponsor_shows_with_links_and_alt_texts(): void
    {
        $c = $this->upcoming();
        $this->makeSponsor($c, ['name' => 'Main One (example)', 'level' => 'main', 'link' => 'https://example.org/main'], true);
        $this->makeSponsor($c, ['name' => 'Main Two (example)', 'level' => 'main'], false);
        $this->makeSponsor($c, ['name' => 'Host One (example)', 'level' => 'host'], true);
        $this->makeSponsor($c, ['name' => 'Partner One (example)', 'level' => 'partner'], true);
        $this->makeSponsor($c, ['name' => 'Sponsor One (example)', 'level' => 'sponsor'], true);
        $this->makeSponsor($c, ['name' => 'Supporter One (example)', 'level' => 'supporter'], true);
        $this->makeSponsor($c, ['name' => 'Hidden Main (example)', 'level' => 'main', 'shown' => false], true);

        $html = $this->get('/')->assertOk()
            ->assertSee('Thank you to our sponsors')
            ->assertSee('Main One (example)')
            ->assertSee('Main Two (example)')
            ->assertDontSee('Host One')->assertDontSee('Partner One')->assertDontSee('Sponsor One')
            ->assertDontSee('Supporter One')->assertDontSee('Hidden Main')
            ->getContent();

        $this->assertStringContainsString('alt="Main One (example)"', $html);
        $this->assertSame(1, substr_count($html, '<img src="'.url('/conferences/ernc27/sponsors/')), 'One logo: the sponsor without a logo shows its name.');
        $this->assertMatchesRegularExpression('#<a [^>]*href="https://example.org/main"[^>]*target="_blank"[^>]*rel="noopener noreferrer sponsored"#', $html);
        $this->assertStringContainsString('href="'.route('conferences.show', [$c, 'sponsors']).'"', $html);
        $this->assertStringContainsString('>All sponsors', $html);
    }

    public function test_no_address_outside_the_site_loads(): void
    {
        $c = $this->upcoming();
        $this->makeSponsor($c, ['name' => 'Main One (example)', 'level' => 'main', 'link' => 'https://example.org/main'], true);

        $html = $this->get('/')->getContent();
        $band = substr($html, strpos($html, 'main-sponsors-h'));
        $band = substr($band, 0, strpos($band, '</section>'));
        preg_match_all('#<img[^>]+src="([^"]+)"#', $band, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $src) {
            $this->assertStringStartsWith(url('/'), html_entity_decode($src));
        }
        $this->assertStringNotContainsString('<link', $band);
        $this->assertStringNotContainsString('<script', $band);
    }

    public function test_no_band_without_main_sponsors_or_without_a_logo(): void
    {
        $c = $this->upcoming();
        $this->makeSponsor($c, ['level' => 'host', 'name' => 'Host One (example)'], true);
        $this->get('/')->assertOk()->assertDontSee('Thank you to our sponsors')->assertDontSee('main-sponsors-h');

        $this->makeSponsor($c, ['level' => 'main', 'name' => 'No Logo (example)']);
        $this->get('/')->assertDontSee('Thank you to our sponsors')->assertDontSee('No Logo');
    }

    public function test_no_band_for_a_missing_logo_file(): void
    {
        $c = $this->upcoming();
        $this->makeSponsor($c, ['level' => 'main', 'name' => 'Lost One (example)', 'logo_path' => 'sponsors/'.$c->id.'/'.str_repeat('a', 40).'.png']);
        $this->get('/')->assertOk()->assertDontSee('Thank you to our sponsors');
    }

    public function test_nothing_for_a_draft_conference(): void
    {
        $c = Conference::factory()->draft()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);
        $this->makeSponsor($c, ['level' => 'main', 'name' => 'Draft Main (example)'], true);
        $this->get('/')->assertOk()->assertDontSee('Thank you to our sponsors')->assertDontSee('Draft Main');
    }

    public function test_nothing_for_a_past_conference_and_the_next_one_is_used(): void
    {
        $past = Conference::factory()->create(['slug' => 'ernc26', 'name' => 'ERNC26', 'status' => Conference::PAST, 'start_date' => '2026-03-01', 'end_date' => '2026-03-03']);
        $this->makeSponsor($past, ['level' => 'main', 'name' => 'Past Main (example)'], true);
        $this->get('/')->assertOk()->assertDontSee('Thank you to our sponsors')->assertDontSee('Past Main');

        $next = $this->upcoming();
        $this->makeSponsor($next, ['level' => 'main', 'name' => 'Next Main (example)'], true);
        $this->get('/')->assertSee('Next Main (example)')->assertDontSee('Past Main');
    }

    public function test_names_are_escaped(): void
    {
        $c = $this->upcoming();
        $this->makeSponsor($c, ['level' => 'main', 'name' => '<script>alert(1)</script> (example)', 'link' => 'https://example.org/x'], true);
        $html = $this->get('/')->getContent();
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; (example)', $html);
    }
}
