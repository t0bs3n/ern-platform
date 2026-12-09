<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Publication;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-07: the unit page for students. All people and texts are invented. */
class TeachingUnitPageTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSCRIPT = "0:05 Welcome to this invented lecture.\n0:40 The café study looked at players.\n1:30 Another passage about teams and cafés.";

    /** @param  array<string, mixed>  $attrs */
    private function unit(array $attrs = [], bool $ready = true): TeachingUnit
    {
        $forced = array_intersect_key($attrs, array_flip(['published_at', 'status', 'permission_recording', 'draft', 'version_minor']));
        $factory = $ready ? TeachingUnit::factory()->ready() : TeachingUnit::factory()->recordingOnly();
        $unit = $factory->create(array_diff_key($attrs, $forced) + ['title' => 'A lecture on invented things', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk']);
        if ($forced !== []) {
            $unit->forceFill($forced)->save();
        }

        return $unit;
    }

    private function page(TeachingUnit $unit, string $query = ''): string
    {
        return $this->get('/teaching/'.$unit->slug.$query)->assertOk()->getContent();
    }

    public function test_a_guest_sees_a_public_ready_unit(): void
    {
        $unit = $this->unit(['speaker_line' => 'Ada Invented, Example (example)']);

        $html = $this->page($unit);
        // Nothing is cached in public: no shared cache keeps a unit after it goes offline.
        $cache = (string) $this->get('/teaching/'.$unit->slug)->headers->get('Cache-Control');
        $this->assertStringNotContainsString('public', $cache);
        $this->assertStringNotContainsString('max-age', $cache);

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html));
        $this->assertStringContainsString('<h1>A lecture on invented things</h1>', $html);
        $this->assertStringContainsString('Ada Invented, Example (example)', $html);
        $this->assertMatchesRegularExpression('#<title>\s*A lecture on invented things#', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/teaching/'.$unit->slug).'">', $html);
        $this->assertStringContainsString('Teaching library</a></li><li aria-current="page">Teaching unit</li>', $html);
        $this->assertStringContainsString('Teaching unit ready', $html);
        $this->assertStringContainsString('Preview the lecture', $html);
        // R3-09: the button now leads to the section "Teaching materials" (decided by Tobi on 8 December 2026).
        $this->assertStringContainsString('<a href="#materials" class="btn btn-primary">Get teaching materials</a>', $html);
        $this->assertStringContainsString('id="materials"', $html);
        $this->assertStringContainsString('aria-label="This unit"', $html);
        $this->assertMatchesRegularExpression('#aria-current="page">Student materials</a>#', $html);
        $this->assertStringContainsString('/teaching/'.$unit->slug.'/teacher-guide">Teacher guide</a>', $html);
    }

    public function test_a_recording_unit_shows_the_in_preparation_tag(): void
    {
        $html = $this->page($this->unit([], false));

        $this->assertStringContainsString('Recording available, unit in preparation', $html);
        $this->assertStringNotContainsString('Teaching unit ready', $html);
    }

    public function test_a_member_and_the_lecture_team_see_the_same_page(): void
    {
        $unit = $this->unit();
        $guest = $this->page($unit);

        $member = User::factory()->create();
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        foreach ([$member, $team] as $user) {
            $response = $this->actingAs($user)->get('/teaching/'.$unit->slug)->assertOk();
            $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('<h1>A lecture on invented things</h1>', (string) $response->getContent());
        }
        $this->assertStringContainsString('Student materials', $guest);
    }

    public function test_a_draft_and_an_offline_unit_answer_404(): void
    {
        $draft = TeachingUnit::factory()->create(['title' => 'A draft unit']);
        $this->get('/teaching/'.$draft->slug)->assertNotFound();

        $offline = $this->unit();
        $offline->forceFill(['status' => TeachingUnit::DRAFT])->save();
        $this->get('/teaching/'.$offline->slug)->assertNotFound()->assertDontSee('A lecture on invented things');
    }

    public function test_a_unit_without_recording_permission_answers_404_also_right_after_a_withdrawal(): void
    {
        $unit = $this->unit();
        $this->get('/teaching/'.$unit->slug)->assertOk();

        $unit->forceFill(['permission_recording' => false, 'permission_withdrawn_at' => now()])->save();

        $this->get('/teaching/'.$unit->slug)->assertNotFound();
        $this->assertNull(TeachingUnit::public()->where('slug', $unit->slug)->first());
    }

    public function test_a_withheld_unit_inserted_with_a_raw_query_answers_404(): void
    {
        foreach (WithheldTalks::TITLES as $i => $title) {
            foreach (['raw-'.$i => $title, 'raw-sub-'.$i => $title.': a subtitle'] as $slug => $t) {
                DB::table('teaching_units')->insert([
                    'slug' => $slug, 'title' => $t, 'speaker_line' => 'Raw Speaker (example)', 'topic' => 'Withheld topic', 'level' => 'Master',
                    'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $response = $this->get('/teaching/'.$slug)->assertNotFound();
                $this->assertStringNotContainsString('Raw Speaker', (string) $response->getContent());
                $this->assertStringNotContainsString($title, (string) $response->getContent());
            }
        }
    }

    public function test_reserved_words_never_reach_the_unit_page(): void
    {
        foreach (['propose', 'my-lectures', 'series'] as $word) {
            DB::table('teaching_units')->insert([
                'slug' => $word, 'title' => 'Raw '.$word, 'speaker_line' => 'Raw (example)', 'topic' => 'T', 'level' => 'Master',
                'prerequisites' => 'None', 'status' => 'ready', 'permission_recording' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $response = $this->get('/teaching/'.$word);
            $this->assertStringNotContainsString('Raw '.$word, (string) $response->getContent());
        }
        $this->get('/teaching/series')->assertNotFound();

        $unit = $this->unit(['title' => 'Guide two']);
        DB::table('teaching_units')->where('id', $unit->id)->update(['slug' => 'guide-2']);
        $this->get('/teaching/guide-2')->assertOk()->assertSee('Guide two');
    }

    public function test_the_course_guide_still_renders_at_teaching_guide(): void
    {
        $this->unit();
        // Even a unit stored with the slug "guide" past the model never takes over the address.
        $row = TeachingUnit::query()->firstOrFail()->getAttributes();
        unset($row['id']);
        DB::table('teaching_units')->insert(array_merge($row, ['slug' => 'guide', 'title' => 'Raw guide']));

        $response = $this->get('/teaching/guide')->assertOk()->assertDontSee('Raw guide');
        $html = (string) $response->getContent();

        $this->assertStringContainsString('<h1>The autumn series as a course</h1>', $html);
    }

    public function test_unknown_upper_case_and_too_long_slugs_answer_404(): void
    {
        $unit = $this->unit();

        $this->get('/teaching/does-not-exist')->assertNotFound();
        $this->get('/teaching/'.strtoupper($unit->slug))->assertNotFound();
        $this->get('/teaching/'.str_repeat('a', 91))->assertNotFound();
    }

    public function test_an_old_unit_stays_online_as_an_archive(): void
    {
        $unit = $this->unit(['published_at' => now()->subYears(6)]);

        $html = $this->page($unit);

        $this->assertStringContainsString('reviewed '.now()->subYears(6)->setTimezone('Europe/Oslo')->format('F Y'), $html);
    }

    public function test_draft_values_never_appear(): void
    {
        $unit = $this->unit(['transcript' => self::TRANSCRIPT]);
        $unit->forceFill(['draft' => [
            'title' => 'Secret draft title', 'transcript' => '0:00 Secret draft passage', 'recording_id' => 'zzzzzzzzzzz', 'outcomes' => 'Secret draft outcome',
        ]])->save();

        $html = $this->page($unit);

        foreach (['Secret draft', 'zzzzzzzzzzz'] as $secret) {
            $this->assertStringNotContainsString($secret, $html);
        }
        $this->assertStringContainsString('Welcome to this invented lecture.', $html);
    }

    public function test_the_first_response_loads_nothing_from_youtube_or_twitch(): void
    {
        foreach (['youtube' => 'abcdefghijk', 'twitch' => '123456789'] as $provider => $id) {
            $unit = $this->unit(['recording_provider' => $provider, 'recording_id' => $id, 'chapters' => [[0, 'Start']], 'title' => 'Unit '.$provider]);
            $html = $this->page($unit);

            $this->assertStringNotContainsString('<iframe', $html);
            $host = preg_quote((string) parse_url(url('/'), PHP_URL_HOST), '#');
            $this->assertDoesNotMatchRegularExpression('#<script[^>]*\ssrc=["\']https?://(?!'.$host.')#i', $html);
            $this->assertDoesNotMatchRegularExpression('#<link[^>]*(preconnect|dns-prefetch)#i', $html);
            preg_match_all('#\s(?:src|srcset)=["\']([^"\']+)["\']#i', $html, $m);
            foreach ($m[1] as $src) {
                $this->assertDoesNotMatchRegularExpression('#^(https?:)?//(?!'.preg_quote((string) parse_url(url('/'), PHP_URL_HOST), '#').')#', $src, $src);
            }
            $this->assertStringNotContainsString('img.youtube.com', $html);
            $this->assertStringNotContainsString('ytimg.com', $html);
        }
    }

    public function test_the_play_button_is_hidden_and_carries_the_nocookie_embed_address(): void
    {
        $unit = $this->unit();

        $html = $this->page($unit);

        $this->assertStringContainsString('<button type="button" class="btn btn-primary x-btn-sm" data-unit-play hidden>Play here</button>', $html);
        $this->assertStringContainsString('data-embed="https://www.youtube-nocookie.com/embed/abcdefghijk?start=0"', $html);
        $this->assertStringContainsString('data-title="Recording: A lecture on invented things"', $html);
    }

    public function test_the_twitch_embed_carries_the_host_of_app_url_not_the_request(): void
    {
        config(['app.url' => 'https://example.test']);
        $unit = $this->unit(['recording_provider' => 'twitch', 'recording_id' => '123456789']);

        $html = $this->get('/teaching/'.$unit->slug, ['Host' => 'evil.invalid'])->getContent();

        $this->assertStringContainsString('data-embed="https://player.twitch.tv/?video=v123456789&amp;parent=example.test&amp;time=0s&amp;autoplay=false"', $html);
        $this->assertStringNotContainsString('evil.invalid', $html);
    }

    public function test_the_watch_link_opens_in_a_new_tab_with_noopener_noreferrer(): void
    {
        $html = $this->page($this->unit());

        $this->assertStringContainsString('<a href="https://www.youtube.com/watch?v=abcdefghijk" target="_blank" rel="noopener noreferrer" class="btn btn-outline x-btn-sm">Watch on YouTube<span class="x-vh"> (opens in a new tab)</span></a>', $html);
    }

    public function test_the_privacy_line_names_the_provider(): void
    {
        $this->assertStringContainsString('The player comes from YouTube. It loads only when you start it, and YouTube then sets its own cookies.', $this->page($this->unit()));

        $twitch = $this->unit(['recording_provider' => 'twitch', 'recording_id' => '123456789', 'title' => 'Twitch unit']);
        $html = $this->page($twitch);
        $this->assertStringContainsString('The player comes from Twitch. It loads only when you start it, and Twitch then sets its own cookies.', $html);
        $this->assertStringContainsString('Watch on Twitch', $html);
    }

    public function test_a_unit_with_a_seeded_ten_character_id_shows_no_player_and_no_links(): void
    {
        $unit = $this->unit(['recording_id' => 'abcdefghij', 'chapters' => [[0, 'Start'], [570, 'Laboratory']], 'transcript' => self::TRANSCRIPT]);

        $html = $this->page($unit);

        $this->assertStringContainsString('The recording of this unit is in preparation.', $html);
        $this->assertStringNotContainsString('Play here', $html);
        $this->assertStringNotContainsString('Watch on YouTube', $html);
        $this->assertStringNotContainsString('data-embed', $html);
        $this->assertStringNotContainsString('youtube-nocookie', $html);
        $this->assertStringNotContainsString('watch?v=', $html);
        $this->assertStringContainsString('Laboratory', $html);
        $this->assertStringContainsString('Welcome to this invented lecture.', $html);
        $this->assertStringNotContainsString('data-t=', $html);
    }

    public function test_chapter_links_carry_the_right_time(): void
    {
        $chapters = [[0, 'Start'], [570, 'Laboratory and field'], [3725, 'Late part']];
        $unit = $this->unit(['chapters' => $chapters, 'recording_minutes' => 90]);

        $html = $this->page($unit);

        $this->assertStringContainsString('<h3 class="x-card-h">Chapters</h3>', $html);
        $this->assertStringContainsString('Jump to a part. The recording is not cut: it plays on from there.', $html);
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=abcdefghijk&amp;t=570s" target="_blank" rel="noopener noreferrer" data-t="570">9:30 Laboratory and field', $html);
        $this->assertStringContainsString('data-t="3725">1:02:05 Late part', $html);

        $twitch = $this->unit(['title' => 'Twitch chapters', 'recording_provider' => 'twitch', 'recording_id' => '123456789', 'chapters' => $chapters, 'recording_minutes' => 90]);
        $this->assertStringContainsString('href="https://www.twitch.tv/videos/123456789?t=9m30s" target="_blank" rel="noopener noreferrer" data-t="570"', $this->page($twitch));
    }

    public function test_invalid_stored_chapters_are_left_out(): void
    {
        $unit = $this->unit(['chapters' => [[0, 'Start'], [5000, 'After the end']], 'recording_minutes' => 40]);

        $html = $this->page($unit);

        $this->assertStringNotContainsString('Chapters</h3>', $html);
        $this->assertStringNotContainsString('After the end', $html);
    }

    public function test_transcript_search_filters_on_the_server(): void
    {
        $unit = $this->unit(['transcript' => self::TRANSCRIPT]);

        $html = $this->page($unit, '?q=caf%C3%A9');

        $this->assertStringContainsString('2 of 3 passages', $html);
        $this->assertMatchesRegularExpression('#<li hidden>\s*<a [^>]*data-t="5"#', $html);
        $this->assertStringContainsString('<mark>players</mark>', $this->page($unit, '?q=players'));
        $this->assertStringContainsString('value="café"', $html);
        $this->assertStringContainsString('>Search</button>', $html);
        $this->assertStringContainsString('3 passages. Choose one to jump to that moment.', $this->page($unit));
        $this->assertStringContainsString('data-t="40"', $html);
    }

    public function test_not_said_in_this_talk(): void
    {
        $unit = $this->unit(['transcript' => self::TRANSCRIPT]);

        $none = $this->page($unit, '?q=zebra');
        $this->assertStringContainsString('0 of 3 passages', $none);
        $this->assertDoesNotMatchRegularExpression('#id="tr-empty"[^>]* hidden#', $none);
        $this->assertMatchesRegularExpression('#id="tr-empty"[^>]*>Not said in this talk\.#', $none);

        $this->assertMatchesRegularExpression('#id="tr-empty"[^>]* hidden>Not said#', $this->page($unit));
    }

    public function test_transcript_search_escapes_script(): void
    {
        $unit = $this->unit(['transcript' => '0:05 A passage with <script>alert(1)</script> inside script words']);

        $html = $this->page($unit, '?q='.urlencode('<script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        $html = $this->page($unit, '?q=script');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('<mark>script</mark>', $html);
    }

    public function test_transcript_search_ignores_a_forged_list_and_cuts_long_queries(): void
    {
        $unit = $this->unit(['transcript' => self::TRANSCRIPT]);

        $this->assertStringContainsString('3 passages. Choose one', $this->page($unit, '?q[]=cafe'));
        $html = $this->page($unit, '?q='.str_repeat('x', 500));
        $this->assertStringContainsString('value="'.str_repeat('x', 100).'"', $html);
        $this->assertStringNotContainsString(str_repeat('x', 101), $html);
    }

    public function test_the_transcript_status_lines_and_no_section_without_passages(): void
    {
        $unit = $this->unit(['transcript' => self::TRANSCRIPT]);
        $this->assertStringContainsString('Transcript status: made automatically, not yet checked by a person.', $this->page($unit));
        $this->assertStringNotContainsString('Report an error', $this->page($unit));

        $unit->forceFill(['transcript_checked' => true])->save();
        $this->assertStringContainsString('Transcript status: checked by a person.', $this->page($unit));

        $empty = $this->unit(['title' => 'No transcript here']);
        $html = $this->page($empty);
        $this->assertStringNotContainsString('Transcript', $html);
        $this->assertStringNotContainsString('Not said in this talk.', $html);
    }

    public function test_readings_show_published_publications_only_in_order(): void
    {
        $unit = $this->unit();
        $first = Publication::factory()->create(['title' => 'First reading', 'authors' => 'Alder, A., & Birch, B.', 'year' => 2021, 'open_access' => true, 'slug' => 'alder-2021']);
        $second = Publication::factory()->create(['title' => 'Second reading', 'authors' => 'Cedar, C.', 'year' => 2019, 'open_access' => false, 'slug' => 'cedar-2019']);
        $hidden = Publication::factory()->hidden()->create(['title' => 'Hidden reading']);
        $merged = Publication::factory()->create(['title' => 'Merged reading']);
        $merged->forceFill(['status' => Publication::MERGED])->save();
        foreach ([$second, $hidden, $first, $merged] as $position => $p) {
            $unit->publications()->attach($p->id, ['position' => $position]);
        }

        $html = $this->page($unit);

        $this->assertStringNotContainsString('Hidden reading', $html);
        $this->assertStringNotContainsString('Merged reading', $html);
        $this->assertLessThan(strpos($html, 'First reading'), strpos($html, 'Second reading'));
        $this->assertStringContainsString('Alder · 2021 · open access', preg_replace('/\s+/', ' ', $html));
        $this->assertStringContainsString('href="'.url('/database/alder-2021').'"', $html);
        $this->assertMatchesRegularExpression('#Cedar · 2019\s*</span>#', $html);

        $this->assertStringContainsString('None set.', $this->page($this->unit(['title' => 'Without readings'])));
    }

    public function test_discuss_and_reflect_sections(): void
    {
        $unit = $this->unit(['questions_before' => "What is a first question?\nWhat is a second one?", 'questions_seminar' => 'A seminar question?']);

        $html = $this->page($unit);

        $this->assertStringContainsString('id="st-discuss"', $html);
        $this->assertStringContainsString('<h3>Before the lecture</h3>', $html);
        $this->assertStringContainsString('To think about while reading. Bring your answers to class.', $html);
        $this->assertStringContainsString('<li>What is a second one?</li>', $html);
        $this->assertStringContainsString('<h3>In the seminar</h3>', $html);
        $this->assertStringContainsString('id="st-reflect"', $html);
        $this->assertStringContainsString('After the lecture, answer one of them in about 200 words. They work for this unit alone.', $html);
        $this->assertStringContainsString('Which claim convinced you least, and what evidence would change your mind?', $html);
        $this->assertStringContainsString('<summary>If you follow the whole autumn series</summary>', $html);
        $this->assertStringContainsString('Which idea could you use in your essay, and what would you need to read for it?', $html);
        $this->assertStringNotContainsString('My reflection note', $html);

        $only = $this->page($this->unit(['title' => 'Only seminar', 'questions_seminar' => 'Just this?']));
        $this->assertStringNotContainsString('<h3>Before the lecture</h3>', $only);
        $this->assertStringContainsString('<h3>In the seminar</h3>', $only);

        $none = $this->page($this->unit(['title' => 'No questions']));
        $this->assertStringNotContainsString('id="st-discuss"', $none);
    }

    public function test_at_a_glance_rows(): void
    {
        $unit = $this->unit([
            'level' => 'Master', 'prerequisites' => 'Some methods course', 'recording_minutes' => 40, 'recorded_on' => '2026-09-08', 'recorded_where' => 'Main Hall',
            'outcomes' => "Explain a thing\nCompare two things", 'version_minor' => 2, 'published_at' => '2026-11-30 23:30:00',
        ]);

        $html = preg_replace('/\s+/', ' ', $this->page($unit));

        foreach (['Level</dt><dd>Master', 'Prerequisites</dt><dd>Some methods course', 'Recording</dt><dd>40 minutes, in full',
            'Watching</dt><dd>Before class for 45 minutes, in class for 60 and 90', 'Class time</dt><dd>45, 60 or 90 minutes',
            'Recorded</dt><dd>8 September 2026, Main Hall', 'Version</dt><dd>1.2, reviewed December 2026',
            'Students will be able to', '<li>Compare two things</li>'] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }

        $short = preg_replace('/\s+/', ' ', $this->page($this->unit(['title' => 'Short unit', 'recording_minutes' => 15])));
        $this->assertStringContainsString('Watching</dt><dd>In class', $short);
        $this->assertStringNotContainsString('Recorded</dt>', $short);
        $this->assertStringNotContainsString('Students will be able to', $short);
    }

    public function test_text_from_people_is_escaped(): void
    {
        $bad = '<script>alert(1)</script>';
        $unit = $this->unit([
            'title' => 'Title '.$bad, 'speaker_line' => 'Speaker '.$bad, 'brief_start' => 'Start '.$bad, 'outcomes' => 'Outcome '.$bad,
            'questions_before' => 'Before '.$bad, 'questions_seminar' => 'Seminar '.$bad, 'chapters' => [[0, 'Chapter '.$bad]], 'prerequisites' => 'Pre '.$bad,
        ]);

        $html = $this->page($unit);

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertGreaterThanOrEqual(8, substr_count($html, '&lt;script&gt;alert(1)&lt;/script&gt;'));
    }

    public function test_the_security_policy_is_the_old_one_plus_youtube_nocookie(): void
    {
        $policy = $this->get('/teaching/'.$this->unit()->slug)->headers->get('Content-Security-Policy');

        $this->assertSame("default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; "
            ."frame-src https://player.twitch.tv https://www.youtube-nocookie.com; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'", $policy);
        $this->assertSame(SecurityHeaders::CSP, $policy);
    }

    public function test_ern_js_checks_the_two_player_prefixes_and_builds_no_html(): void
    {
        $js = (string) file_get_contents(public_path('js/ern.js'));

        $from = (int) strpos($js, 'Teaching unit page (R3-07)');
        $part = substr($js, $from, (int) strpos($js, 'Browser list (R2-11)') - $from);
        $this->assertStringContainsString("'https://player.twitch.tv/?'", $part);
        $this->assertStringContainsString("'https://www.youtube-nocookie.com/embed/'", $part);
        $this->assertStringNotContainsString('innerHTML', $part);
        $this->assertStringNotContainsString('insertAdjacentHTML', $part);
    }

    public function test_the_unit_view_has_no_raw_output(): void
    {
        $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/teaching/unit.blade.php')));
    }
}
