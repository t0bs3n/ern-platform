<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-06: the public teaching library page. */
class TeachingLibraryPageTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, mixed>  $attrs */
    private function ready(string $title, array $attrs = []): TeachingUnit
    {
        return $this->make(TeachingUnit::factory()->ready(), $title, $attrs);
    }

    /** @param  array<string, mixed>  $attrs */
    private function recording(string $title, array $attrs = []): TeachingUnit
    {
        return $this->make(TeachingUnit::factory()->recordingOnly(), $title, $attrs);
    }

    /** @param  array<string, mixed>  $attrs */
    private function make($factory, string $title, array $attrs): TeachingUnit
    {
        $forced = array_intersect_key($attrs, array_flip(['published_at', 'recording_minutes', 'status', 'permission_recording', 'draft', 'draft_saved_at']));
        $unit = $factory->create(['title' => $title] + array_diff_key($attrs, $forced));
        if ($forced !== []) {
            $unit->forceFill($forced)->save();
        }

        return $unit;
    }

    private function page(string $query = ''): string
    {
        return $this->get('/teaching'.$query)->assertOk()->getContent();
    }

    /** @return list<string> */
    private function cardTitles(string $html): array
    {
        // The unit cards only: the "Propose a lecture" card (R3-14) is not a unit.
        preg_match_all('#<a href="(?![^"]*/teaching/propose")[^"]*/teaching/[^"]*" class="action-card focus-ring">.*?<h3>(.*?)</h3>#s', $html, $m);

        return array_map(fn ($t) => html_entity_decode($t), $m[1]);
    }

    public function test_guest_gets_200_with_teaching_marked_in_the_navigation(): void
    {
        $this->ready('A unit');

        $html = $this->page();

        $this->assertStringContainsString('aria-current="page">Teaching library</a>', $html);
        $cache = (string) $this->get('/teaching')->headers->get('Cache-Control');
        $this->assertStringNotContainsString('public', $cache);
        $this->assertStringNotContainsString('max-age', $cache);
    }

    public function test_member_and_lecture_team_see_the_same_public_list_and_no_store(): void
    {
        $this->ready('Alpha unit');
        $this->recording('Beta recording');
        $guest = $this->cardTitles($this->page());

        foreach ([User::factory()->create(), User::factory()->withRoles(Role::LectureTeam)->create(), User::factory()->withRoles(Role::Admin)->create()] as $user) {
            $response = $this->actingAs($user)->get('/teaching')->assertOk();
            $this->assertSame($guest, $this->cardTitles($response->getContent()));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
        $this->assertCount(2, $guest);
    }

    public function test_only_public_units_appear(): void
    {
        $this->ready('Shown ready');
        $this->recording('Shown recording');
        $this->make(TeachingUnit::factory(), 'Never published draft', []);
        $this->ready('Offline unit', ['status' => TeachingUnit::DRAFT]);
        $this->ready('No permission unit', ['permission_recording' => false]);

        $titles = $this->cardTitles($this->page());

        $this->assertEqualsCanonicalizing(['Shown ready', 'Shown recording'], $titles);
    }

    public function test_a_withheld_unit_written_with_a_raw_query_never_appears(): void
    {
        foreach (WithheldTalks::TITLES as $i => $title) {
            DB::table('teaching_units')->insert([
                'slug' => 'raw-'.$i, 'title' => $title, 'speaker_line' => 'Raw Speaker (example)', 'topic' => 'Withheld topic '.$i, 'level' => 'Master',
                'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('teaching_units')->insert([
                'slug' => 'raw-sub-'.$i, 'title' => $title.': a subtitle', 'speaker_line' => 'Raw Speaker (example)', 'topic' => 'Withheld topic '.$i, 'level' => 'Master',
                'prerequisites' => 'None', 'status' => 'recording', 'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->ready('Normal unit');

        $html = $this->page();

        foreach (WithheldTalks::TITLES as $i => $title) {
            $this->assertStringNotContainsString($title, $html);
            $this->assertStringNotContainsString('Withheld topic '.$i, $html);
        }
        $this->assertStringNotContainsString('Raw Speaker', $html);
        $this->assertSame(['Normal unit'], $this->cardTitles($html));
    }

    public function test_the_page_never_selects_draft_transcript_permission_or_slides_columns(): void
    {
        $this->ready('A unit');
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });

        $this->page();

        $listing = array_values(array_filter($queries, fn ($sql) => preg_match('/^select .* from [`"]teaching_units[`"]/i', $sql)));
        $this->assertNotEmpty($listing);
        foreach ($listing as $sql) {
            $this->assertStringNotContainsString('select *', $sql);
            foreach (['draft', 'transcript', 'slides'] as $word) {
                $this->assertStringNotContainsString($word, $sql);
            }
            $this->assertDoesNotMatchRegularExpression('/select [^()]*permission_/i', $sql);
        }
    }

    public function test_draft_values_never_appear(): void
    {
        $this->ready('Published title', ['speaker_line' => 'Real Speaker (example)', 'topic' => 'Published topic', 'draft' => ['title' => 'Draft title secret', 'speaker_line' => 'Draft Speaker secret', 'topic' => 'Draft topic secret'], 'draft_saved_at' => now()]);

        $html = $this->page();

        $this->assertStringContainsString('Published title', $html);
        $this->assertStringContainsString('Real Speaker (example)', $html);
        $this->assertStringNotContainsString('secret', $html);
    }

    public function test_topic_options_are_the_topics_of_public_units_sorted(): void
    {
        $this->ready('One', ['topic' => 'Zebra topic']);
        $this->recording('Two', ['topic' => 'Alpha topic']);
        $this->ready('Three', ['topic' => 'Alpha topic']);
        $this->ready('Hidden', ['topic' => 'Hidden topic', 'status' => TeachingUnit::DRAFT]);

        $html = $this->page();

        preg_match('#<select id="tu-topic".*?</select>#s', $html, $m);
        preg_match_all('#<option value="([^"]*)"#', $m[0], $o);
        $this->assertSame(['', 'Alpha topic', 'Zebra topic'], $o[1]);
        $this->assertStringContainsString('All topics', $m[0]);
    }

    public function test_cards_show_status_tag_title_speaker_tags_and_link(): void
    {
        $r = $this->ready('Ready lecture', ['speaker_line' => 'Ready Speaker (example)', 'topic' => 'Research methods', 'level' => 'Master', 'recording_minutes' => 45]);
        $c = $this->recording('Recording lecture', ['speaker_line' => 'Rec Speaker (example)']);

        $html = $this->page();

        $this->assertStringContainsString('href="'.url('teaching/'.$r->slug).'"', $html);
        $this->assertStringContainsString('href="'.url('teaching/'.$c->slug).'"', $html);
        $this->assertStringContainsString('Teaching unit ready', $html);
        $this->assertStringContainsString('Recording available, unit in preparation', $html);
        $this->assertStringContainsString('Ready Speaker (example)', $html);
        $this->assertStringContainsString('Research methods', $html);
        $this->assertStringContainsString('45-minute recording', $html);
        $this->assertStringContainsString('Plans for 45, 60 and 90 minutes', $html);
        $this->assertStringContainsString('Open the teaching unit', $html);
        $this->assertStringContainsString('Open the recording', $html);
    }

    public function test_the_recording_tag_is_left_out_without_minutes(): void
    {
        $this->ready('No minutes', ['recording_minutes' => null]);

        $this->assertStringNotContainsString('-minute recording', $this->page());
    }

    public function test_cards_are_ordered_newest_published_first_then_by_title(): void
    {
        $this->ready('Old', ['published_at' => now()->subDays(10)]);
        $t = now()->subDay()->startOfSecond();
        $this->ready('Beta same day', ['published_at' => $t]);
        $this->ready('Alpha same day', ['published_at' => $t]);
        $this->ready('Newest', ['published_at' => now()->subHour()]);

        $this->assertSame(['Newest', 'Alpha same day', 'Beta same day', 'Old'], $this->cardTitles($this->page()));
    }

    private function filterFixture(): void
    {
        $this->ready('R-bachelor', ['topic' => 'Research methods', 'level' => 'Bachelor']);
        $this->recording('R-both', ['topic' => 'Research methods', 'level' => 'Bachelor and Master']);
        $this->ready('C-master', ['topic' => 'Community', 'level' => 'Master']);
        $this->ready('C-doctoral', ['topic' => 'Community', 'level' => 'Doctoral']);
    }

    public function test_topic_filter(): void
    {
        $this->filterFixture();

        $titles = $this->cardTitles($this->page('?topic=Community'));

        $this->assertEqualsCanonicalizing(['C-master', 'C-doctoral'], $titles);
        $this->assertMatchesRegularExpression('#<option value="Community" selected>#', $this->page('?topic=Community'));
    }

    public function test_level_filter_bachelor_includes_bachelor_and_master(): void
    {
        $this->filterFixture();

        $this->assertEqualsCanonicalizing(['R-bachelor', 'R-both'], $this->cardTitles($this->page('?level=Bachelor')));
    }

    public function test_level_filter_master(): void
    {
        $this->filterFixture();

        $this->assertEqualsCanonicalizing(['R-both', 'C-master'], $this->cardTitles($this->page('?level=Master')));
    }

    public function test_ready_filter(): void
    {
        $this->filterFixture();

        $html = $this->page('?ready=1');

        $this->assertEqualsCanonicalizing(['R-bachelor', 'C-master', 'C-doctoral'], $this->cardTitles($html));
        $this->assertMatchesRegularExpression('#id="tu-ready" name="ready" value="1" checked#', $html);
    }

    public function test_filters_combined(): void
    {
        $this->filterFixture();

        $this->assertSame(['R-bachelor'], $this->cardTitles($this->page('?topic=Research+methods&level=Bachelor&ready=1')));
        $this->assertSame(['R-both'], $this->cardTitles($this->page('?topic=Research+methods&level=Master')));
    }

    public function test_unknown_filter_values_are_ignored(): void
    {
        $this->filterFixture();

        foreach (['?topic=Nonsense', '?level=Doctoral', '?level=bachelor', '?ready=yes', '?topic[]=Community&level[]=Master&ready[]=1', '?topic[x]=1'] as $query) {
            $html = $this->page($query);
            $this->assertCount(4, $this->cardTitles($html), $query);
            $this->assertDoesNotMatchRegularExpression('#<option value="[^"]+" selected#', $html, $query);
            $this->assertStringNotContainsString(' checked', $html, $query);
        }
    }

    public function test_no_unit_fits_these_filters(): void
    {
        $this->ready('Only one', ['level' => 'Bachelor']);

        $html = $this->page('?level=Master');

        $this->assertStringContainsString('No unit fits these filters.', $html);
        $this->assertStringContainsString('id="tu-topic"', $html);
        $this->assertSame([], $this->cardTitles($html));
    }

    public function test_no_public_unit_shows_the_preparing_line_only(): void
    {
        $this->ready('Not public', ['status' => TeachingUnit::DRAFT]);

        $html = $this->page();

        $this->assertStringContainsString('The first teaching units are being prepared.', $html);
        $this->assertStringNotContainsString('<form', preg_replace('#<header.*?</header>#s', '', $html) ?? $html);
        $this->assertStringNotContainsString('id="tu-topic"', $html);
        $this->assertStringNotContainsString('A recording can be online before', $html);
        $this->assertStringNotContainsString('No unit fits these filters.', $html);
        $this->assertStringContainsString('How a live lecture becomes a unit', $html);
    }

    public function test_the_two_ways_cards_and_the_autumn_places_exist_only_when_a_series_is_shown(): void
    {
        // R3-12: without a published series the hero button, the "Two ways" section and the autumn section are gone.
        $html = $this->page();
        $this->assertStringContainsString('Browse teaching units', $html);
        $this->assertStringNotContainsString('Two ways to use it', $html);
        $this->assertStringNotContainsString('Follow the autumn series', $html);
        $this->assertStringNotContainsString('sec-autumn', $html);
        $this->assertStringNotContainsString('Autumn series 2027', $html);

        $series = LectureSeries::factory()->published()->create(['year' => 2027]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'starts_at' => now()->addMonth()->format('Y-m-d H:i:s')]);
        $html = $this->page();

        $this->assertStringContainsString('Two ways to use it', $html);
        $this->assertStringContainsString('Pick a single teaching unit', $html);
        $this->assertStringContainsString('Follow the autumn series', $html);
        $this->assertStringContainsString('href="#sec-autumn"', $html);
        $this->assertStringContainsString('id="sec-autumn"', $html);
        $this->assertStringContainsString('Autumn series 2027', $html);
        $this->assertStringContainsString('Browse teaching units', $html);
    }

    public function test_text_from_units_is_escaped(): void
    {
        $this->ready('<script>alert(1)</script>', ['speaker_line' => '<b>bold</b> (example)', 'topic' => '<i>topic</i>']);

        $html = $this->page();

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<b>bold</b>', $html);
        $this->assertStringNotContainsString('<i>topic</i>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;i&gt;topic&lt;/i&gt;', $html);
    }

    public function test_exactly_one_h1_and_the_page_title(): void
    {
        $this->ready('A unit');

        $html = $this->page();

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html));
        $this->assertMatchesRegularExpression('#<title>[^<]*Teaching library[^<]*</title>#', $html);
    }

    public function test_no_external_script_frame_or_image_and_csp_unchanged(): void
    {
        $this->ready('A unit');

        $response = $this->get('/teaching')->assertOk();
        $html = $response->getContent();

        $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|object|embed)[\s>]/i', $html);
        $host = parse_url(url('/'), PHP_URL_HOST);
        preg_match_all('/<(?:script|img)[^>]*\ssrc="([^"]+)"/i', $html, $m);
        foreach ($m[1] as $src) {
            $srcHost = parse_url($src, PHP_URL_HOST);
            $this->assertTrue($srcHost === null || $srcHost === $host, 'outside source '.$src);
        }
        $this->assertSame(SecurityHeaders::CSP, $response->headers->get('Content-Security-Policy'));
    }

    public function test_markup_for_phone_and_desktop(): void
    {
        $this->ready('A unit');

        $html = $this->page();

        $this->assertStringContainsString('name="viewport"', $html);
        $this->assertStringContainsString('id="sec-units"', $html);
        $this->assertMatchesRegularExpression('#<form method="GET" action="[^"]*/teaching\#sec-units"#', $html);
        foreach (['tu-topic', 'tu-level', 'tu-ready'] as $id) {
            $this->assertStringContainsString('for="'.$id.'"', $html);
            $this->assertStringContainsString('id="'.$id.'"', $html);
        }
    }

    public function test_the_filter_does_not_submit_on_change(): void
    {
        $this->ready('A unit');

        $html = $this->page();

        $this->assertMatchesRegularExpression('#<button class="btn btn-outline x-btn-sm" type="submit">Show</button>#', $html);
        $this->assertStringNotContainsString('data-autosubmit', $html);
        $this->assertStringNotContainsString('autosubmit', (string) file_get_contents(public_path('js/ern.js')));
    }

    public function test_lectures_redirects_once_to_teaching(): void
    {
        $this->get('/lectures')->assertStatus(301)->assertRedirect(url('/teaching'));
        $this->get('/lectures/')->assertStatus(301)->assertRedirect(url('/teaching'));
        $this->get('/teaching')->assertOk();
    }

    public function test_no_unescaped_output_in_the_teaching_views(): void
    {
        foreach (glob(resource_path('views/teaching/*.blade.php')) ?: [] as $file) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($file), $file);
        }
    }
}
