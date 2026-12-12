<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesBooks;
use Tests\Support\MakesProgram;
use Tests\Support\MakesSponsors;
use Tests\TestCase;

/** R4-20: the Sponsors tab and the sponsor band. Invented sponsors only; every name ends in "(example)". */
class SponsorsTabTest extends TestCase
{
    use MakesBooks;
    use MakesProgram;
    use MakesSponsors;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'ernc27', 'name' => 'ERNC27', 'registration_host' => 'Invented Host University (example)',
            'timezone' => 'America/New_York', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11',
        ]);
    }

    private function sponsor(string $name, string $level, array $more = [], bool $file = false): void
    {
        $this->makeSponsor($this->conference, ['name' => $name.' (example)', 'level' => $level] + $more, $file);
    }

    /** True when the page carries a band, as the foot of a tab or as the full-width section. */
    private function hasBand(string $html): bool
    {
        return str_contains($html, 'x-sponsorband') || str_contains($html, 'x-sponsorfoot');
    }

    private function main(string $html): string
    {
        return substr($html, strpos($html, '<main'), strpos($html, '</main>') - strpos($html, '<main'));
    }

    /** Every image address on the page starts with this site's own address: nothing loads from another server. */
    private function assertOnlyOwnImages(string $html): void
    {
        preg_match_all('#<img[^>]+src="([^"]+)"#', $html, $m);
        $this->assertNotEmpty($m[1]);
        foreach ($m[1] as $src) {
            $this->assertStringStartsWith(url('/'), html_entity_decode($src));
        }
    }

    private function lineup(): void
    {
        $this->sponsor('Supporter One', 'supporter');
        $this->sponsor('Sponsor One', 'sponsor', ['link' => 'https://example.org/one']);
        $this->sponsor('Main One', 'main', ['link' => 'https://example.org/main'], true);
        $this->sponsor('Partner One', 'partner');
        $this->sponsor('Host One', 'host', ['link' => 'https://example.org/host']);
        $this->sponsor('Hidden One', 'sponsor', ['shown' => false]);
    }

    public function test_only_shown_sponsors_by_level_in_order(): void
    {
        $this->lineup();
        $other = Conference::factory()->create(['slug' => 'ernc26']);
        $this->makeSponsor($other, ['name' => 'Elsewhere (example)']);

        $html = $this->get('/conferences/ernc27/sponsors')->assertOk()->assertDontSee('Hidden One')->assertDontSee('Elsewhere')->getContent();

        $positions = array_map(fn ($t) => strpos($html, '>'.$t.'</h2>'), ['Host', 'Partner', 'Main sponsor', 'Sponsors', 'Supporters']);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'The levels come in the order Host, Partner, Main sponsor, Sponsors, Supporters.');
        $this->assertSame(1, substr_count($html, '<h1'));
    }

    public function test_a_level_without_shown_sponsors_has_no_heading(): void
    {
        $this->sponsor('Only One', 'sponsor');
        $this->sponsor('Quiet One', 'host', ['shown' => false]);

        $html = $this->get('/conferences/ernc27/sponsors')->assertOk()->getContent();
        $this->assertStringContainsString('>Sponsors</h2>', $html);
        $this->assertStringNotContainsString('>Host</h2>', $html);
        $this->assertStringNotContainsString('>Supporters</h2>', $html);
    }

    public function test_logo_has_the_name_as_alt_and_its_size_and_comes_from_this_site(): void
    {
        $this->sponsor('Main One', 'main', ['link' => 'https://example.org/main'], true);

        $html = $this->get('/conferences/ernc27/sponsors')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<img src="[^"]*/conferences/ernc27/sponsors/\d+/logo\?v=[0-9a-f]{8}" alt="Main One \(example\)" width="300" height="100"#', $html);
        $this->assertOnlyOwnImages($html);
    }

    public function test_the_logo_address_of_the_page_answers(): void
    {
        $this->sponsor('Main One', 'main', [], true);
        preg_match('#src="([^"]*/logo\?v=[0-9a-f]{8})"#', $this->get('/conferences/ernc27/sponsors')->getContent(), $m);

        $this->get(html_entity_decode($m[1]))->assertOk();
    }

    public function test_no_logo_and_a_missing_logo_file_show_the_name(): void
    {
        $this->sponsor('Plain One', 'sponsor');
        $this->sponsor('Lost One', 'sponsor', [], true);
        $lost = $this->conference->sponsors()->where('name', 'Lost One (example)')->first();
        Storage::disk('local')->delete($lost->logo_path);

        $html = $this->get('/conferences/ernc27/sponsors')->assertOk()->assertSee('Plain One (example)')->assertSee('Lost One (example)')->getContent();
        $this->assertStringNotContainsString('<img', $this->main($html));
    }

    public function test_links_open_in_a_new_tab_with_the_rel_values(): void
    {
        $this->sponsor('Linked One', 'sponsor', ['link' => 'https://example.org/one']);
        $this->sponsor('Unlinked One', 'sponsor');

        $html = $this->get('/conferences/ernc27/sponsors')->assertOk()->getContent();
        $this->assertStringContainsString('href="https://example.org/one" target="_blank" rel="noopener noreferrer sponsored"', $html);
        $this->assertStringContainsString('Linked One (example)<span class="x-vh"> (opens in a new tab)</span></a>', $html);
        $this->assertSame(1, substr_count($html, 'rel="noopener noreferrer sponsored"'));
        $this->assertStringContainsString('Unlinked One (example)</span>', $html);
    }

    public function test_the_aside_cards_and_the_contact(): void
    {
        $this->sponsor('One', 'sponsor');

        $this->get('/conferences/ernc27/sponsors')->assertOk()
            ->assertSee('Where the logos appear')->assertSee('On this page, by level')->assertSee('In the band on the conference pages')
            ->assertSee('In the program')->assertSee('On ERN Live during the conference')->assertSee('Each logo links to the website of the sponsor.')
            ->assertSee('Become a sponsor')->assertSee('Support the conference and reach esports researchers from around the world.')
            ->assertSee('ernc@esportsresearch.net');
    }

    public function test_the_tab_exists_only_with_a_shown_sponsor(): void
    {
        $this->sponsor('Hidden', 'sponsor', ['shown' => false]);
        $this->get('/conferences/ernc27/sponsors')->assertNotFound();
        $this->get('/conferences/ernc27/call')->assertOk()->assertDontSee('>Sponsors</a>', false);

        $this->sponsor('Shown', 'sponsor');
        $this->get('/conferences/ernc27/call')->assertOk()->assertSee('>Sponsors</a>', false);
    }

    public function test_a_draft_conference_shows_nothing(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'exdraft']);
        $this->makeSponsor($draft, [], true);

        $this->get('/conferences/exdraft/sponsors')->assertNotFound();
    }

    public function test_the_band_on_every_upcoming_tab_but_not_on_sponsors(): void
    {
        $this->lineup();

        foreach (['call', 'program', 'registration'] as $tab) {
            $html = $this->get('/conferences/ernc27/'.$tab)->assertOk()->getContent();
            $this->assertStringContainsString('class="x-sponsorfoot"', $html, $tab);
            $this->assertStringNotContainsString('class="x-sponsorband"', $html, $tab);
            $this->assertStringContainsString('ERNC27 is hosted by', $html, $tab);
            $this->assertStringContainsString('href="'.route('conferences.show', [$this->conference, 'sponsors']).'"', $html, $tab);
            $this->assertStringNotContainsString('Supporter One', $html, 'Supporters are not in the band.');
            $this->assertStringNotContainsString('Hidden One', $html);
        }
        $this->assertFalse($this->hasBand($this->get('/conferences/ernc27/sponsors')->assertOk()->getContent()));
    }

    public function test_the_band_names_host_partners_then_the_logos(): void
    {
        $this->lineup();

        $html = $this->get('/conferences/ernc27/call')->getContent();
        $band = substr($html, strpos($html, 'class="x-sponsorfoot"'));
        $order = array_map(fn ($t) => strpos($band, $t), ['is hosted by', 'Host One', '>with<', 'Partner One', 'alt="Main One', 'Sponsor One', 'All sponsors']);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
        $this->assertStringContainsString('rel="noopener noreferrer sponsored"', $band);
        $this->assertOnlyOwnImages($html);
    }

    public function test_no_band_without_shown_sponsors_or_with_only_supporters(): void
    {
        $this->sponsor('Hidden', 'host', ['shown' => false]);
        $this->assertFalse($this->hasBand($this->get('/conferences/ernc27/call')->getContent()));
        $this->assertFalse($this->hasBand($this->get('/conferences')->getContent()));

        $this->sponsor('Only Supporter', 'supporter');
        $this->assertFalse($this->hasBand($this->get('/conferences/ernc27/call')->getContent()));
        $this->get('/conferences/ernc27/sponsors')->assertOk()->assertSee('Only Supporter (example)');
    }

    public function test_the_band_on_the_overview_under_the_intro(): void
    {
        $this->lineup();

        $html = $this->get('/conferences')->assertOk()->getContent();
        $band = strpos($html, 'ERNC27 is hosted by');
        $this->assertNotFalse($band);
        $this->assertGreaterThan(strpos($html, 'Read the Call for Abstracts'), $band);
        $this->assertLessThan(strpos($html, 'Past ERN Conferences'), $band);
    }

    public function test_past_conferences_keep_their_sponsors_on_their_own_pages_only(): void
    {
        $past = Conference::factory()->create(['slug' => 'ernc26', 'name' => 'ERNC26']);
        $this->makeSponsor($past, ['name' => 'Old Host (example)', 'level' => 'host']);
        $this->lineup();
        ConferenceAbstract::factory()->published()->create(['conference_id' => $past->id]);
        $this->makeBook($past, 40);

        foreach (['', '/summary', '/abstracts', '/book'] as $tab) {
            $html = $this->get('/conferences/ernc26'.$tab)->assertOk()->getContent();
            $this->assertStringContainsString('ERNC26 is hosted by', $html, $tab);
            $this->assertStringContainsString('Old Host (example)', $html, $tab);
            $this->assertStringNotContainsString('Host One', $html, $tab);
        }
        $this->assertFalse($this->hasBand($this->get('/conferences/ernc26/sponsors')->assertOk()->assertSee('Old Host (example)')->getContent()));
        $this->get('/conferences/ernc27/call')->assertDontSee('Old Host');
        $this->get('/conferences')->assertDontSee('Old Host');
    }

    public function test_a_past_conference_without_shown_sponsors_has_neither_tab_nor_band(): void
    {
        Conference::factory()->create(['slug' => 'ernc26']);

        $this->get('/conferences/ernc26/sponsors')->assertNotFound();
        $this->assertFalse($this->hasBand($this->get('/conferences/ernc26')->assertOk()->getContent()));
    }

    public function test_the_band_on_ern_live_only_during_the_conference_in_its_zone(): void
    {
        $this->lineup();
        // 2027-11-09 starts at 05:00 UTC in Raleigh (UTC-5).
        $cases = [
            ['2027-11-09 03:00:00', false],
            ['2027-11-09 06:00:00', true],
            ['2027-11-11 20:00:00', true],
            ['2027-11-12 03:00:00', true],
            ['2027-11-12 06:00:00', false],
        ];
        foreach ($cases as [$at, $expected]) {
            $this->travelTo(Carbon::parse($at, 'UTC'));
            $html = $this->get('/live')->assertOk()->getContent();
            $this->assertSame($expected, str_contains($html, 'ERNC27 is hosted by'), $at);
        }
    }

    public function test_no_band_on_ern_live_without_sponsors_or_conference(): void
    {
        $this->travelTo(Carbon::parse('2027-11-10 15:00:00', 'UTC'));
        $this->get('/live')->assertOk()->assertDontSee('x-sponsorband', false)->assertDontSee('x-sponsorfoot', false);

        $this->conference->delete();
        $this->get('/live')->assertOk()->assertDontSee('x-sponsorband', false)->assertDontSee('x-sponsorfoot', false);
    }

    public function test_the_band_on_the_program_tab_of_a_past_conference(): void
    {
        $past = Conference::factory()->create(['slug' => 'ernc26', 'name' => 'ERNC26', 'start_date' => '2026-11-09', 'end_date' => '2026-11-11', 'program_published_at' => now()]);
        $this->makeSponsor($past, ['name' => 'Old Host (example)', 'level' => 'host']);
        $hall = $this->makeRoom($past, 'Hall A (example)', 1);
        $session = $this->makeSession($past, 'Parallel session 1', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $abstract = ConferenceAbstract::factory()->published()->create(['conference_id' => $past->id, 'title' => 'Invented talk one']);
        $this->makeSlot($session, $hall, $abstract, '2026-11-09 18:25:00', '2026-11-09 18:45:00');

        $html = $this->get('/conferences/ernc26/program')->assertOk()->assertSee('Invented talk one')->getContent();
        $this->assertStringContainsString('class="x-sponsorfoot"', $html);
        $this->assertStringContainsString('ERNC26 is hosted by', $html);
        $this->assertStringContainsString('Old Host (example)', $html);
    }

    public function test_the_shown_sponsors_of_a_draft_conference_stay_off_the_overview_and_ern_live(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'exdraft', 'name' => 'EXDRAFT', 'timezone' => 'America/New_York', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11']);
        $this->makeSponsor($draft, ['name' => 'Secret Host (example)', 'level' => 'host']);
        $this->conference->delete();
        $this->travelTo(Carbon::parse('2027-11-10 15:00:00', 'UTC'));

        foreach (['/conferences', '/live'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('Secret Host', $html, $path);
            $this->assertFalse($this->hasBand($html), $path);
        }
    }

    public function test_markup_in_names_is_escaped_in_the_band_the_alt_text_and_the_label(): void
    {
        $this->conference->forceFill(['name' => 'ERNC27 <i>x</i>'])->save();
        $this->makeSponsor($this->conference, ['name' => 'Bold <b>x</b> (example)', 'level' => 'host'], true);
        $this->makeSponsor($this->conference, ['name' => 'Plain <u>y</u> (example)', 'level' => 'sponsor']);

        foreach (['/conferences/ernc27/call', '/conferences', '/conferences/ernc27/sponsors'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('<b>x</b>', $html, $path);
            $this->assertStringNotContainsString('<u>y</u>', $html, $path);
            $this->assertStringNotContainsString('<i>x</i>', $html, $path);
        }
        $html = $this->get('/conferences/ernc27/call')->getContent();
        $this->assertStringContainsString('alt="Bold &lt;b&gt;x&lt;/b&gt; (example)"', $html);
        $this->assertStringContainsString('aria-label="Sponsors of ERNC27 &lt;i&gt;x&lt;/i&gt;"', $html);
        $this->assertStringContainsString('Plain &lt;u&gt;y&lt;/u&gt; (example)', $html);
    }

    public function test_each_page_has_exactly_one_h1(): void
    {
        $this->lineup();

        foreach (['/conferences', '/conferences/ernc27/call', '/conferences/ernc27/sponsors', '/live'] as $path) {
            $this->assertSame(1, substr_count($this->get($path)->getContent(), '<h1'), $path);
        }
    }
}
