<?php

namespace Tests\Feature\Conference;

use App\Conference\AbstractRecording;
use App\Enums\Role;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R4-10: the recording and the transcript on the abstract page. Invented talks, invented video ids. */
class ConferenceAbstractRecordingPageTest extends TestCase
{
    use RefreshDatabase;

    private const TRANSCRIPT = "0:05 Welcome to this invented talk.\n9:30 The café study looked at players.\n20:00 Another passage about teams and cafés.";

    private const WITHHELD = ['Being an Esports Fan Across Borders', 'Equality Work in Esports', "Equality Work in Esports: A Subtitle \u{2122}"];

    private Conference $conference;

    private int $position = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->conference = Conference::factory()->create(['slug' => 'rec-conf', 'name' => 'RECCONF', 'status' => Conference::PAST, 'start_date' => '2026-11-03', 'end_date' => '2026-11-05']);
    }

    /** A published abstract; recording fields are written with a raw query, as an import could. @param array<string, mixed> $raw */
    private function talk(string $title, array $raw = [], ?Conference $conference = null): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->make(['title' => $title, 'position' => ++$this->position]);
        $abstract->conference_id = ($conference ?? $this->conference)->id;
        $abstract->status = ConferenceAbstract::PUBLISHED;
        $abstract->save();
        if ($raw !== []) {
            DB::table('conference_abstracts')->where('id', $abstract->id)->update($raw);
        }

        return $abstract;
    }

    /** @param array<string, mixed> $more @return array<string, mixed> */
    private function shown(array $more = []): array
    {
        return $more + ['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01', 'recording_minutes' => 33, 'transcript' => self::TRANSCRIPT];
    }

    private function url(ConferenceAbstract $a, string $tail = ''): string
    {
        return '/conferences/'.$a->conference->slug.'/abstracts/'.$a->id.$tail;
    }

    private function page(ConferenceAbstract $a, string $tail = ''): string
    {
        return $this->get($this->url($a, $tail))->assertOk()->getContent();
    }

    public function test_a_shown_recording_has_the_player_box_with_play_here_hidden_and_the_watch_link(): void
    {
        $html = $this->page($this->talk('Shown talk', $this->shown()));

        $this->assertStringContainsString('<button type="button" class="btn btn-primary x-btn-sm" data-unit-play hidden>Play here</button>', $html);
        $this->assertStringContainsString('data-embed="https://www.youtube-nocookie.com/embed/abcdefghijk?start=0"', $html);
        $this->assertStringContainsString('data-title="Recording: Shown talk"', $html);
        $this->assertStringContainsString('The player comes from YouTube. It loads only when you start it, and YouTube then sets its own cookies.', $html);
        $this->assertStringContainsString('href="https://www.youtube.com/watch?v=abcdefghijk" target="_blank" rel="noopener noreferrer"', $html);
        $this->assertStringContainsString('Watch on YouTube<span class="x-vh"> (opens in a new tab)</span>', $html);
        $this->assertStringNotContainsString('No recording is available', $html);
    }

    public function test_the_first_response_loads_nothing_from_youtube_or_twitch(): void
    {
        foreach (['youtube' => 'abcdefghijk', 'twitch' => '123456789'] as $provider => $id) {
            $html = $this->page($this->talk('Talk '.$provider, $this->shown(['recording_provider' => $provider, 'recording_id' => $id])));
            $host = preg_quote((string) parse_url(url('/'), PHP_URL_HOST), '#');

            $this->assertStringNotContainsString('<iframe', $html);
            $this->assertDoesNotMatchRegularExpression('#<script[^>]*\ssrc=["\']https?://(?!'.$host.')#i', $html);
            $this->assertDoesNotMatchRegularExpression('#<link[^>]*(preconnect|dns-prefetch)#i', $html);
            preg_match_all('#\s(?:src|srcset)=["\']([^"\']+)["\']#i', $html, $m);
            foreach ($m[1] as $src) {
                $this->assertDoesNotMatchRegularExpression('#^(https?:)?//(?!'.$host.')#', $src, $src);
            }
            $this->assertStringNotContainsString('ytimg.com', $html);
            $this->assertStringNotContainsString('img.youtube.com', $html);
        }
    }

    public function test_the_twitch_embed_uses_the_host_of_app_url_not_the_request(): void
    {
        config(['app.url' => 'https://example.test']);
        $a = $this->talk('Twitch talk', $this->shown(['recording_provider' => 'twitch', 'recording_id' => '123456789']));

        $html = $this->get('http://evil.invalid'.$this->url($a))->getContent();

        $this->assertStringContainsString('data-embed="https://player.twitch.tv/?video=v123456789&amp;parent=example.test&amp;time=0s&amp;autoplay=false"', $html);
        $this->assertStringNotContainsString('parent=evil.invalid', $html);
    }

    public function test_the_page_sends_the_site_policy_with_only_the_two_player_frames(): void
    {
        $policy = $this->get($this->url($this->talk('Policy talk', $this->shown())))->headers->get('Content-Security-Policy');

        $this->assertSame(SecurityHeaders::CSP, $policy);
        $this->assertStringContainsString('frame-src https://player.twitch.tv https://www.youtube-nocookie.com;', $policy);
    }

    public function test_in_preparation_shows_only_with_the_agreement(): void
    {
        $a = $this->talk('Soon talk', ['recording_soon' => true, 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01']);

        $html = $this->page($a);

        $this->assertStringContainsString('<strong>The recording of this talk is in preparation</strong>', $html);
        $this->assertStringContainsString('It appears here as soon as it is on the ERN YouTube channel.', $html);
        $this->assertStringNotContainsString('data-embed', $html);
        $this->assertStringNotContainsString('Play here', $html);
        $this->assertStringNotContainsString('No recording is available', $html);
        $this->assertStringNotContainsString('id="tr-form"', $html);
    }

    public function test_in_preparation_without_the_agreement_says_nothing_about_a_video(): void
    {
        $html = $this->page($this->talk('Quiet talk', ['recording_soon' => true, 'recording_agreed' => false]));

        $this->assertStringNotContainsString('in preparation', $html);
        $this->assertStringNotContainsString('ERN YouTube channel', $html);
        $this->assertStringContainsString('No recording is available for this talk', $html);
    }

    public function test_no_recording_shows_the_no_recording_card(): void
    {
        $html = $this->page($this->talk('Plain talk'));

        $this->assertStringContainsString('<div class="x-card x-norec">', $html);
        $this->assertStringContainsString('<strong>No recording is available for this talk</strong>', $html);
        $this->assertStringContainsString('The abstract, its references and related talks are on this page.', $html);
        $this->assertStringNotContainsString('data-embed', $html);
        $this->assertStringNotContainsString('youtube', strtolower(substr($html, (int) strpos($html, '<main'), (int) strpos($html, '</main>') - (int) strpos($html, '<main'))));
    }

    public function test_an_upcoming_conference_has_no_video_area_without_a_recording(): void
    {
        $upcoming = Conference::factory()->upcoming()->create(['slug' => 'up-conf', 'name' => 'UPCONF']);
        $plain = $this->talk('Plain upcoming talk', [], $upcoming);
        $soon = $this->talk('Soon upcoming talk', ['recording_soon' => true, 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01'], $upcoming);
        $shown = $this->talk('Shown upcoming talk', $this->shown(), $upcoming);

        $html = $this->page($plain);
        $this->assertStringNotContainsString('x-norec', $html);
        $this->assertStringNotContainsString('No recording is available', $html);
        $this->assertStringNotContainsString('x-video', $html);

        $this->assertStringContainsString('The recording of this talk is in preparation', $this->page($soon));
        $this->assertStringContainsString('data-embed=', $this->page($shown));
        // A withheld title on an upcoming conference shows no video area either.
        $withheld = $this->talk(self::WITHHELD[0], $this->shown(['recording_soon' => true]), $upcoming);
        $html = $this->page($withheld);
        $this->assertStringNotContainsString('x-video', $html);
        $this->assertStringNotContainsString('abcdefghijk', $html);
        $this->assertStringNotContainsString('in preparation', $html);
    }

    public function test_an_agreed_row_with_a_malformed_stored_id_shows_no_player(): void
    {
        $html = $this->page($this->talk('Bad id talk', $this->shown(['recording_id' => 'abcdefghij', 'recording_soon' => false])));

        $this->assertStringNotContainsString('abcdefghij', $html);
        $this->assertStringNotContainsString('data-embed', $html);
        $this->assertStringNotContainsString('Play here', $html);
        $this->assertStringNotContainsString('invented talk', $html);
        $this->assertStringContainsString('No recording is available for this talk', $html);
    }

    public function test_a_withheld_row_written_with_a_raw_query_shows_only_the_abstract(): void
    {
        foreach (self::WITHHELD as $title) {
            $a = $this->talk($title, $this->shown(['recording_soon' => true, 'transcript' => "0:01 Secretword passage.\n0:09 Another secretword line."]));

            $html = $this->page($a);

            $this->assertStringContainsString('No recording is available for this talk', $html);
            $this->assertStringContainsString('invented sentence', $html);
            foreach (['Play here', 'data-embed', 'abcdefghijk', 'watch?v=', 'player.twitch.tv', 'twitch.tv/videos', 'youtube-nocookie', 'secretword', 'in preparation', 'id="tr-form"', 'Transcript status'] as $never) {
                $this->assertStringNotContainsString($never, $html, $title.' / '.$never);
            }
        }
    }

    public function test_the_transcript_is_read_only_when_the_recording_is_shown(): void
    {
        $withheld = $this->talk(self::WITHHELD[1], $this->shown());
        $unagreed = $this->talk('Unagreed talk', $this->shown(['recording_agreed' => false]));
        $soon = $this->talk('Soon talk', ['recording_soon' => true, 'recording_agreed' => true, 'transcript' => self::TRANSCRIPT]);
        $shown = $this->talk('Shown talk', $this->shown());
        $reads = function (ConferenceAbstract $a): bool {
            $found = false;
            DB::listen(function ($q) use (&$found) {
                if (preg_match('/[`"]transcript[`"]/', $q->sql) === 1) {
                    $found = true;
                }
            });
            $this->get($this->url($a))->assertOk();

            return $found;
        };

        foreach ([$withheld, $unagreed, $soon] as $a) {
            $this->assertFalse($reads($a), $a->title);
        }
        $this->assertTrue($reads($shown));
    }

    public function test_transcript_passages_link_to_that_moment_in_a_new_tab(): void
    {
        config(['app.url' => 'https://example.test']);
        $yt = $this->page($this->talk('Yt talk', $this->shown()));
        $this->assertStringContainsString('<a class="x-tr-seg" href="https://www.youtube.com/watch?v=abcdefghijk&amp;t=570s" target="_blank" rel="noopener noreferrer" data-t="570">', $yt);
        $this->assertStringContainsString('<time>9:30</time>', $yt);

        $tw = $this->page($this->talk('Tw talk', $this->shown(['recording_provider' => 'twitch', 'recording_id' => '123456789'])));
        $this->assertStringContainsString('href="https://www.twitch.tv/videos/123456789?t=9m30s" target="_blank" rel="noopener noreferrer" data-t="570"', $tw);
        $this->assertStringContainsString('Transcript</h2>', $tw);
        $this->assertStringContainsString('id="transcript"', $tw);
        $this->assertStringContainsString('name="tq"', $tw);
        $this->assertStringContainsString('Search in what was said', $tw);
        $this->assertStringContainsString('3 passages. Choose one to jump to that moment.', $tw);
    }

    public function test_transcript_search_with_tq_filters_and_marks(): void
    {
        $a = $this->talk('Search talk', $this->shown());

        $html = $this->page($a, '?tq=caf%C3%A9');

        $this->assertStringContainsString('2 of 3 passages', $html);
        $this->assertStringContainsString('<li hidden>', $html);
        $this->assertSame(1, substr_count($html, '<li hidden>'));
        $this->assertStringContainsString('<mark>study</mark>', $this->page($a, '?tq=study'));
        $this->assertStringContainsString('value="café"', $html);
        $this->assertStringContainsString('action="'.url($this->url($a)).'#transcript"', $html);
        $this->assertStringContainsString('hidden>Not said in this talk.', $html);
    }

    public function test_not_said_in_this_talk(): void
    {
        $html = $this->page($this->talk('Nothing talk', $this->shown()), '?tq=zzzqqq');

        $this->assertStringContainsString('0 of 3 passages', $html);
        $this->assertStringContainsString('id="tr-empty" style="padding:1.25rem">Not said in this talk.</div>', $html);
    }

    public function test_transcript_search_escapes_script_ignores_a_forged_list_and_cuts_long_queries(): void
    {
        $a = $this->talk('Escape talk', $this->shown(['transcript' => "0:05 A <script>alert(9)</script> passage.\n0:10 Plain words."]));

        $html = $this->page($a, '?tq='.rawurlencode('<script>alert(1)</script>'));
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);

        $html = $this->page($a, '?tq[]=plain');
        $this->assertStringContainsString('name="tq" value=""', $html);
        $this->assertStringContainsString('<span>2 passages. Choose one to jump to that moment.</span>', $html);

        $html = $this->page($a, '?tq='.str_repeat('a', 500));
        $this->assertStringContainsString('value="'.str_repeat('a', 100).'"', $html);
        $this->assertStringNotContainsString(str_repeat('a', 101), $html);
        $this->assertStringContainsString('&lt;script&gt;alert(9)&lt;/script&gt;', $this->page($a));
    }

    public function test_the_transcript_status_lines_and_no_report_an_error(): void
    {
        $auto = $this->page($this->talk('Auto talk', $this->shown()));
        $this->assertStringContainsString('Transcript status: made automatically, not yet checked by a person.', $auto);

        $checked = $this->page($this->talk('Checked talk', $this->shown(['transcript_checked' => true])));
        $this->assertStringContainsString('Transcript status: checked by a person.', $checked);
        foreach ([$auto, $checked] as $html) {
            $this->assertStringNotContainsStringIgnoringCase('report an error', $html);
        }
    }

    public function test_no_transcript_section_without_passages(): void
    {
        foreach (['', "no time here\nnot a line"] as $i => $transcript) {
            $html = $this->page($this->talk('Empty transcript '.$i, $this->shown(['transcript' => $transcript])));

            $this->assertStringContainsString('data-embed=', $html);
            $this->assertStringNotContainsString('id="tr-form"', $html);
            $this->assertStringNotContainsString('Transcript status', $html);
        }
    }

    public function test_unticking_the_agreement_hides_the_recording_on_the_abstract_page_at_once(): void
    {
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();
        $shown = $this->talk('Untick shown', $this->shown());
        $soon = $this->talk('Untick soon', ['recording_soon' => true, 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01']);
        $this->assertStringContainsString('data-embed=', $this->page($shown));
        $this->assertStringContainsString('in preparation', $this->page($soon));

        foreach ([$shown, $soon] as $a) {
            $stamp = AbstractRecording::fingerprint($a->fresh());
            $body = ['recording_form' => '1', 'recording_stamp' => $stamp, 'recording_soon' => '1', 'recording_url' => $a === $shown ? 'https://youtu.be/abcdefghijk' : '', 'recording_minutes' => '33', 'transcript' => self::TRANSCRIPT];
            $this->actingAs($team)->put('/admin/conference/rec-conf/abstracts/'.$a->id.'/recording', $body)->assertSessionHasNoErrors();
        }
        auth()->logout();

        $html = $this->page($shown);
        foreach (['data-embed', 'Play here', 'abcdefghijk', 'id="tr-form"', 'invented talk'] as $never) {
            $this->assertStringNotContainsString($never, $html, $never);
        }
        $this->assertStringContainsString('No recording is available for this talk', $html);
        $html = $this->page($soon);
        $this->assertStringNotContainsString('in preparation', $html);
        $this->assertStringContainsString('No recording is available for this talk', $html);
    }

    public function test_the_page_state_and_the_list_tag_agree_for_every_state(): void
    {
        $cases = [
            'shown' => [$this->shown(), 'Video', 'data-embed='],
            'soon' => [['recording_soon' => true, 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01'], 'Video in preparation', 'in preparation'],
            'soon unagreed' => [['recording_soon' => true], null, 'No recording is available'],
            'withheld' => [$this->shown(['recording_soon' => true]), null, 'No recording is available'],
            'agreed no link' => [['recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01'], null, 'No recording is available'],
        ];
        $this->talk('Base talk without video');
        $list = $this->get('/conferences/rec-conf/abstracts')->assertOk()->getContent();
        $this->assertStringNotContainsString('Video in preparation', $list);

        foreach ($cases as $name => [$raw, $tag, $marker]) {
            $a = $this->talk($name === 'withheld' ? self::WITHHELD[0] : 'Case '.$name, $raw);
            $page = $this->page($a);
            $this->assertStringContainsString($marker, $page, $name);
            $row = $this->get('/conferences/rec-conf/abstracts')->getContent();
            $block = substr($row, (int) strpos($row, $a->title), 1500);
            $block = substr($block, 0, (int) (strpos($block, '</li>') ?: 1500));
            if ($tag === null) {
                $this->assertStringNotContainsString('x-tag"><svg', $block, $name);
                $this->assertStringNotContainsString('Video in preparation', $block, $name);
            } else {
                $this->assertStringContainsString($tag, $block, $name);
            }
        }
        $this->get('/conferences/rec-conf/abstracts')->assertSee('With video (1)');
    }

    public function test_guest_member_and_conference_team_see_the_same_page_without_agreement_details(): void
    {
        $a = $this->talk('Same talk', $this->shown(['recording_agreed_source' => 'registration']));
        $guest = $this->page($a);

        foreach ([User::factory()->create(), User::factory()->withRoles(Role::ConferenceTeam)->create()] as $user) {
            $this->actingAs($user);
            $other = $this->page($a);
            $this->assertSame(1, preg_match_all('/id="unit-player"/', $other));
            $this->assertStringContainsString('data-embed=', $other);
            $this->assertStringNotContainsString('At registration', $other);
        }
        foreach (['At registration', 'In writing', '2026-12-01', '1 December', 'recording_agreed', '33 minutes', 'Recorded earlier'] as $never) {
            $this->assertStringNotContainsString($never, $guest, $never);
        }
    }

    public function test_a_draft_hidden_or_foreign_abstract_with_a_recording_answers_404_without_the_id(): void
    {
        $draft = Conference::factory()->create(['slug' => 'draft-conf', 'status' => Conference::DRAFT]);
        $other = Conference::factory()->create(['slug' => 'other-conf', 'status' => Conference::PAST]);
        $hidden = $this->talk('Hidden talk', $this->shown(['status' => ConferenceAbstract::HIDDEN]));
        $inDraft = $this->talk('In a draft', $this->shown(), $draft);
        $foreign = $this->talk('Foreign talk', $this->shown(), $other);

        foreach ([$this->url($hidden), $this->url($inDraft), '/conferences/rec-conf/abstracts/'.$foreign->id, '/conferences/rec-conf/abstracts/abc'] as $address) {
            $content = $this->get($address)->assertNotFound()->getContent();
            $this->assertStringNotContainsString('abcdefghijk', $content);
        }
    }

    public function test_one_h1_and_no_raw_output_in_the_abstract_view_and_the_transcript_partial(): void
    {
        $html = $this->page($this->talk('One heading talk', $this->shown()));

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html));
        foreach (['conferences/abstract', 'teaching/partials/transcript', 'teaching/partials/watch'] as $view) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents(resource_path('views/'.$view.'.blade.php')), $view);
        }
    }

    public function test_the_canonical_link_carries_no_search_words(): void
    {
        $a = $this->talk('Canonical talk', $this->shown());

        $html = $this->page($a, '?tq=cafe');

        $this->assertStringContainsString('<link rel="canonical" href="'.url($this->url($a)).'">', $html);
        $this->assertDoesNotMatchRegularExpression('#rel="canonical" href="[^"]*tq=#', $html);
    }
}
