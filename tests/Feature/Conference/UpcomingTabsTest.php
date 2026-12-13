<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesSponsors;
use Tests\TestCase;

/** R4-22: the tab row of an upcoming conference and the hero tags on the overview. Invented data only. */
class UpcomingTabsTest extends TestCase
{
    use MakesSponsors;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 12:00:00');
        Storage::fake('local');
        $this->conference = Conference::factory()->upcoming()->create([
            'slug' => 'exnext', 'name' => 'EXNEXT', 'timezone' => 'America/New_York', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11',
            'registration_host' => null,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<string> the labels of the tab row, in order */
    private function tabs(string $html): array
    {
        preg_match('#<nav class="x-tabs[^"]*" aria-label="EXNEXT">(.*?)</nav>#s', $html, $nav);
        preg_match_all('#<a class="x-tab"[^>]*>([^<]+)</a>#', $nav[1] ?? '', $m);

        return $m[1];
    }

    public function test_the_row_without_registration_and_sponsors_has_call_submit_and_program(): void
    {
        $html = $this->get('/conferences/exnext')->assertOk()->getContent();

        $this->assertSame(['Call for Abstracts', 'Submit', 'Program'], $this->tabs($html));
    }

    public function test_registration_and_sponsors_join_the_row_in_the_mockups_order(): void
    {
        $this->conference->forceFill(['registration_host' => 'Invented Host University (example)'])->save();
        $this->makeSponsor($this->conference, ['name' => 'Sponsor (example)']);
        $this->makeSponsor($this->conference, ['name' => 'Hidden (example)', 'shown' => false]);

        $html = $this->get('/conferences/exnext/call')->assertOk()->getContent();

        $this->assertSame(['Call for Abstracts', 'Submit', 'Program', 'Registration', 'Sponsors'], $this->tabs($html));
    }

    public function test_only_hidden_sponsors_leave_the_sponsors_tab_out(): void
    {
        $this->makeSponsor($this->conference, ['name' => 'Hidden (example)', 'shown' => false]);

        $this->assertNotContains('Sponsors', $this->tabs($this->get('/conferences/exnext')->getContent()));
        $this->get('/conferences/exnext/sponsors')->assertNotFound();
    }

    public function test_the_program_tab_stays_with_a_published_program_too(): void
    {
        $this->conference->forceFill(['program_published_at' => now()])->save();

        $this->assertSame(['Call for Abstracts', 'Submit', 'Program'], $this->tabs($this->get('/conferences/exnext')->getContent()));
    }

    public function test_aria_current_marks_the_open_tab_only_and_submit_never(): void
    {
        $this->conference->forceFill(['registration_host' => 'Invented Host University (example)'])->save();
        $this->makeSponsor($this->conference, ['name' => 'Sponsor (example)']);

        foreach (['call' => 'Call for Abstracts', 'program' => 'Program', 'registration' => 'Registration', 'sponsors' => 'Sponsors'] as $tab => $label) {
            $html = $this->get('/conferences/exnext/'.$tab)->assertOk()->getContent();
            $this->assertSame(1, preg_match_all('#<a class="x-tab"[^>]* aria-current="page"#', $html), $tab);
            $this->assertMatchesRegularExpression('#<a class="x-tab"[^>]*aria-current="page"[^>]*>'.$label.'</a>#', $html, $tab);
        }
    }

    public function test_the_submit_tab_leads_to_the_current_site_and_every_other_tab_link_answers_200_with_one_h1(): void
    {
        config(['ern.submission_url' => 'https://old.example.test/submission/']);
        $this->conference->forceFill(['registration_host' => 'Invented Host University (example)'])->save();
        $this->makeSponsor($this->conference, ['name' => 'Sponsor (example)']);

        $html = $this->get('/conferences/exnext')->assertOk()->getContent();
        preg_match('#<nav class="x-tabs[^"]*" aria-label="EXNEXT">(.*?)</nav>#s', $html, $nav);
        preg_match_all('#<a class="x-tab" href="([^"]+)"#', $nav[1], $links);
        $this->assertCount(5, $links[1]);

        foreach ($links[1] as $href) {
            $path = parse_url(html_entity_decode($href), PHP_URL_PATH);
            if (str_ends_with($path, '/submit')) {
                $this->get($path)->assertRedirect('https://old.example.test/submission/');

                continue;
            }
            $page = $this->get($path)->assertOk()->getContent();
            $this->assertSame(1, substr_count($page, '<h1'), $path);
        }
    }

    public function test_the_sponsor_band_is_at_the_foot_of_every_tab_but_sponsors(): void
    {
        $this->conference->forceFill(['registration_host' => 'Invented Host University (example)'])->save();
        $this->makeSponsor($this->conference, ['name' => 'Host (example)', 'level' => 'host']);

        foreach (['call', 'program', 'registration'] as $tab) {
            $this->get('/conferences/exnext/'.$tab)->assertOk()->assertSee('x-sponsorfoot', false);
        }
        $this->get('/conferences/exnext/sponsors')->assertOk()->assertDontSee('x-sponsorfoot', false);
    }

    public function test_the_call_tab_keeps_its_key_dates_in_the_at_a_glance_card(): void
    {
        $this->conference->forceFill(['key_dates' => [['label' => 'Invented deadline', 'date' => '2027-01-04'], ['label' => 'Invented opening', 'date' => '2027-04-03']]])->save();

        $this->get('/conferences/exnext/call')->assertOk()->assertSee('At a glance')->assertSee('Invented deadline')->assertSee('4 January 2027')
            ->assertSee('Invented opening')->assertSee('3 April 2027')->assertSee('9 to 11 November 2027')->assertSee('Submit an abstract');
    }

    public function test_the_overview_tags_follow_the_tabs(): void
    {
        $tags = fn () => $this->tagsOf($this->get('/conferences')->assertOk()->getContent());
        $this->makeSponsor($this->conference, ['name' => 'Hidden sponsor (example)', 'shown' => false]);

        $this->assertSame(['Call for Abstracts', 'Submit an Abstract', 'Program'], $tags());

        $this->makeSponsor($this->conference, ['name' => 'Sponsor (example)']);
        $this->assertSame(['Call for Abstracts', 'Submit an Abstract', 'Program', 'Sponsors'], $tags());
    }

    public function test_the_overview_tag_links_answer(): void
    {
        $this->makeSponsor($this->conference, ['name' => 'Sponsor (example)']);
        $html = $this->get('/conferences')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<h1'));
        preg_match('#<div class="conference-tags".*?</div>#s', $html, $div);
        preg_match_all('#href="([^"]+)"#', $div[0], $links);
        $this->assertCount(4, $links[1]);

        foreach ($links[1] as $href) {
            $path = parse_url($href, PHP_URL_PATH);
            $this->assertContains($this->get($path)->getStatusCode(), str_ends_with($path, '/submit') ? [302] : [200], $path);
        }
    }

    public function test_a_draft_next_conference_has_no_tags_and_no_tabs(): void
    {
        $this->conference->forceFill(['status' => Conference::DRAFT])->save();

        $this->get('/conferences/exnext')->assertNotFound();
        $this->assertStringNotContainsString('conference-tags', $this->get('/conferences')->getContent());
    }

    /** @return list<string> */
    private function tagsOf(string $html): array
    {
        preg_match('#<div class="conference-tags".*?</div>#s', $html, $div);
        preg_match_all('#class="badge-circle">([^<]+)</a>#', $div[0], $m);

        return $m[1];
    }
}
