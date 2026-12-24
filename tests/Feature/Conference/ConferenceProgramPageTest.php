<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesProgram;
use Tests\TestCase;

/** R4-13: the Program tab by day and session, the session line and the note before publication. Invented data only. */
class ConferenceProgramPageTest extends TestCase
{
    use MakesProgram;
    use RefreshDatabase;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        // The invented conference has fixed days. Its agenda goes some months after it, so the clock stands still before it.
        $this->travelTo(now()->setDateTime(2026, 6, 1, 12, 0));
        $this->conference = Conference::factory()->create([
            'slug' => 'exconf-prog', 'name' => 'EXCONFPROG', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'start_date' => '2026-11-09', 'end_date' => '2026-11-11', 'program_published_at' => now(),
        ]);
    }

    private function url(string $query = '', string $slug = 'exconf-prog'): string
    {
        return '/conferences/'.$slug.'/program'.$query;
    }

    /** @param array<string, mixed> $attributes */
    private function abstract(string $title, string $status = ConferenceAbstract::PUBLISHED, array $attributes = [], ?Conference $conference = null): ConferenceAbstract
    {
        $abstract = ConferenceAbstract::factory()->make(['title' => $title] + $attributes);
        $abstract->conference_id = ($conference ?? $this->conference)->id;
        $abstract->status = $status;
        $abstract->save();

        return $abstract;
    }

    /** One public talk on 9 November 2026 at 13:25 New York time (UTC-5) in a hall. */
    private function simpleProgram(): array
    {
        $hall = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $session = $this->makeSession($this->conference, 'Parallel session 1', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $abstract = $this->abstract('Invented talk one');
        $slot = $this->makeSlot($session, $hall, $abstract, '2026-11-09 18:25:00', '2026-11-09 18:45:00');

        return [$hall, $session, $abstract, $slot];
    }

    public function test_days_sessions_rooms_and_order_in_the_conference_zone(): void
    {
        $hallA = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $hallB = $this->makeRoom($this->conference, 'Hall B (example)', 2);
        $second = $this->makeSession($this->conference, 'Session two (example)', '2026-11-09 20:00:00', '2026-11-09 21:00:00');
        $first = $this->makeSession($this->conference, 'Parallel session 1', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $nextDay = $this->makeSession($this->conference, 'Day two session', '2026-11-10 15:00:00', '2026-11-10 16:00:00');
        $this->makeSlot($first, $hallB, $this->abstract('Invented talk in B'), '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->makeSlot($first, $hallA, $this->abstract('Invented later talk in A'), '2026-11-09 18:50:00', '2026-11-09 19:10:00');
        $this->makeSlot($first, $hallA, $this->abstract('Invented earlier talk in A'), '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->makeSlot($second, null, null, '2026-11-09 20:00:00', '2026-11-09 20:30:00', 'Invented keynote (example)')->forceFill(['speaker_line' => 'Ada Example'])->save();
        $this->makeSlot($nextDay, $hallA, $this->abstract('Invented talk on day two'), '2026-11-10 15:00:00', '2026-11-10 15:20:00');

        $html = $this->get($this->url())->assertOk()
            ->assertSee('All times are Raleigh time.')
            ->assertSee('Parallel session 1')
            ->assertSee('Invented keynote (example)')->assertSee('Ada Example')
            ->assertDontSee('Invented talk on day two')
            ->getContent();
        // The first day is the default; sessions in the order of their start, the rooms side by side, the talks by time.
        $this->assertLessThan(strpos($html, 'Session two (example)'), strpos($html, 'Parallel session 1'));
        $this->assertLessThan(strpos($html, 'Hall B (example)'), strpos($html, 'Hall A (example)'));
        $this->assertLessThan(strpos($html, 'Invented later talk in A'), strpos($html, 'Invented earlier talk in A'));
        // 13:25 in New York, with the exact moment in UTC for the browser (R4-33).
        $this->assertStringContainsString('<time datetime="2026-11-09T18:25:00Z">13:25</time>', $html);
        $this->assertStringContainsString('<time datetime="2026-11-09T19:40:00Z">14:40</time>', $html);
        $this->assertStringContainsString('class="x-halls"', $html);
        $this->assertStringContainsString('?day=2026-11-10', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertSame(1, substr_count($html, 'All times are'));
        $this->assertStringNotContainsString('<iframe', $html);

        $this->get($this->url('?day=2026-11-10'))->assertOk()->assertSee('Invented talk on day two')->assertDontSee('Parallel session 1');
    }

    public function test_an_unknown_day_falls_back_to_the_first_day_and_an_empty_program_says_so(): void
    {
        [, , $abstract] = $this->simpleProgram();
        foreach (['?day=1999-01-01', '?day=x', '?day[]=1', '?day='] as $query) {
            $this->get($this->url($query))->assertOk()->assertSee($abstract->title);
        }
        // A published program without any session: the day text and no chips.
        $empty = Conference::factory()->upcoming()->create(['slug' => 'exconf-empty', 'program_published_at' => now()]);
        $this->get($this->url('', 'exconf-empty'))->assertOk()->assertSee('No sessions on this day.');
    }

    public function test_a_talk_links_to_a_public_abstract_and_others_are_left_out(): void
    {
        $hall = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $session = $this->makeSession($this->conference, 'Parallel session 1', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $public = $this->abstract('Invented public talk', ConferenceAbstract::PUBLISHED, ['format' => 'panel']);
        $draft = $this->abstract('Invented draft talk', ConferenceAbstract::DRAFT);
        $hidden = $this->abstract('Invented hidden talk', ConferenceAbstract::HIDDEN);
        $this->makeSlot($session, $hall, $public, '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->makeSlot($session, $hall, $draft, '2026-11-09 18:50:00', '2026-11-09 19:10:00');
        $this->makeSlot($session, $hall, $hidden, '2026-11-09 19:10:00', '2026-11-09 19:30:00');

        $html = $this->get($this->url())->assertOk()
            ->assertSee('Invented public talk')->assertSee('· Panel')
            ->assertDontSee('Invented draft talk')->assertDontSee('Invented hidden talk')
            ->getContent();
        $this->assertStringContainsString('href="'.url('conferences/exconf-prog/abstracts/'.$public->id).'"', $html);
        $this->assertStringNotContainsString('abstracts/'.$draft->id.'"', $html);
        $this->assertStringNotContainsString('abstracts/'.$hidden->id.'"', $html);
    }

    public function test_a_session_whose_talks_are_all_not_public_is_left_out_but_an_empty_session_stays(): void
    {
        $hall = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $hidden = $this->makeSession($this->conference, 'Only drafts session', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $this->makeSlot($hidden, $hall, $this->abstract('Invented draft talk', ConferenceAbstract::DRAFT), '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->makeSession($this->conference, 'Lunch (example)', '2026-11-09 17:00:00', '2026-11-09 18:00:00');
        $shown = $this->makeSession($this->conference, 'Shown session', '2026-11-09 20:00:00', '2026-11-09 21:00:00');
        $this->makeSlot($shown, $hall, $this->abstract('Invented shown talk'), '2026-11-09 20:00:00', '2026-11-09 20:20:00');

        $this->get($this->url())->assertOk()->assertSee('Lunch (example)')->assertDontSee('Only drafts session');
    }

    public function test_an_item_without_an_abstract_shows_title_and_speaker_line_without_a_link(): void
    {
        $session = $this->makeSession($this->conference, 'Keynote 1', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $this->makeSlot($session, null, null, '2026-11-09 18:25:00', '2026-11-09 19:00:00', 'Invented keynote title')->forceFill(['speaker_line' => 'Chair: Bo Sample'])->save();

        $html = $this->get($this->url())->assertOk()->assertSee('Invented keynote title')->assertSee('Chair: Bo Sample')->getContent();
        $this->assertStringNotContainsString('/abstracts/', $html);
    }

    public function test_watch_online_comes_from_the_stored_stream_address_only(): void
    {
        [, $session] = $this->simpleProgram();
        $session->forceFill(['stream_url' => 'https://www.youtube.com/watch?v=abcdefghijk'])->save();
        $html = $this->get($this->url())->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<a class="x-link" href="https://www\.youtube\.com/watch\?v=abcdefghijk" target="_blank" rel="noopener noreferrer">Watch online~', $html);

        // A meeting link written straight into the table is never shown; a session without an address shows nothing.
        $session->forceFill(['stream_url' => 'https://us02web.zoom.us/j/123456'])->save();
        $this->get($this->url())->assertOk()->assertDontSee('Watch online')->assertDontSee('zoom.us');
        $session->forceFill(['stream_url' => null])->save();
        $this->get($this->url())->assertOk()->assertDontSee('Watch online');
    }

    public function test_text_from_people_is_escaped(): void
    {
        $hall = $this->makeRoom($this->conference, '<b>Hall</b> (example)', 1);
        $session = $this->makeSession($this->conference, 'Session <script>alert(1)</script>', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $this->makeSlot($session, $hall, $this->abstract('Invented <i>talk</i> & more', ConferenceAbstract::PUBLISHED, ['byline' => 'Ada <u>Example</u>']), '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->makeSlot($session, null, null, '2026-11-09 18:00:00', '2026-11-09 18:20:00', 'Item <img src=x onerror=1>');

        $html = $this->get($this->url())->assertOk()->getContent();
        foreach (['<script>alert(1)', '<b>Hall', '<i>talk', '<u>Example', '<img src=x'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
        $this->assertStringContainsString('Invented &lt;i&gt;talk&lt;/i&gt; &amp; more', $html);
    }

    public function test_a_withheld_talk_gets_no_video_hint(): void
    {
        $hall = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $session = $this->makeSession($this->conference, 'Parallel session 1', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $withheld = $this->abstract('Equality Work in Esports');
        // A raw query puts a recording, an agreement and "in preparation" on a withheld title, past the model's own guard.
        DB::table('conference_abstracts')->where('id', $withheld->id)->update(['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true, 'recording_soon' => true]);
        $this->assertTrue(WithheldTalks::isWithheld('Equality Work in Esports'));
        $this->makeSlot($session, $hall, $withheld, '2026-11-09 18:25:00', '2026-11-09 18:45:00');

        $html = $this->get($this->url())->assertOk()->assertSee('Equality Work in Esports')->getContent();
        foreach (['Video', 'video', 'abcdefghijk', 'in preparation', '<iframe'] as $word) {
            $this->assertStringNotContainsString($word, $html);
        }
    }

    public function test_the_program_is_hidden_until_it_is_published(): void
    {
        [, , $abstract] = $this->simpleProgram();
        $this->conference->forceFill(['program_published_at' => null, 'status' => Conference::PAST])->save();
        // A past conference without a published program has no tab and no page.
        $this->get($this->url())->assertNotFound();
        $this->get('/conferences/exconf-prog/summary')->assertOk()->assertDontSee('>Program<', false);
        // Taking the program offline leaves the abstract's page, which may be public before the program.
        $this->get('/conferences/exconf-prog/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Session Parallel')->assertDontSee('Hall A (example)');
    }

    public function test_a_past_conference_with_a_program_gets_the_tab_and_a_published_empty_program_does_not(): void
    {
        $this->simpleProgram();
        $this->get('/conferences/exconf-prog/summary')->assertOk()->assertSee('>Program</a>', false);
        $bare = Conference::factory()->create(['slug' => 'exconf-bare', 'program_published_at' => now()]);
        $this->get('/conferences/exconf-bare/summary')->assertOk()->assertDontSee('>Program</a>', false);
        $this->get($this->url('', 'exconf-bare'))->assertNotFound();
    }

    public function test_an_upcoming_conference_shows_the_note_and_the_example_before_publication(): void
    {
        $this->simpleProgram();
        $upcoming = Conference::factory()->upcoming()->create([
            'slug' => 'exconf-next', 'name' => 'EXCONFNEXT', 'program_note' => "The **keynotes** are set.\n\n<script>alert(1)</script>",
        ]);
        $upSession = $this->makeSession($upcoming, 'Hidden before publication', '2027-11-09 18:25:00', '2027-11-09 19:40:00');
        $this->makeSlot($upSession, null, null, '2027-11-09 18:25:00', '2027-11-09 18:45:00', 'Hidden item');

        $html = $this->get($this->url('', 'exconf-next'))->assertOk()
            ->assertSee('The program is published here after the review.')
            ->assertSee('How the program will look')
            ->assertSee('By day and session, with every talk linked to its abstract, and a personal agenda.')
            ->assertSee('See the EXCONFPROG program')
            ->assertDontSee('All times are')->assertDontSee('Hidden before publication')->assertDontSee('Hidden item')
            ->getContent();
        $this->assertStringContainsString('<strong>keynotes</strong>', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertSame(1, substr_count($html, '<h1'));
        $this->assertStringContainsString('>Program</a>', $html);

        // After publication the same address shows the program of the upcoming conference.
        $upcoming->forceFill(['program_published_at' => now()])->save();
        $this->get($this->url('', 'exconf-next'))->assertOk()->assertSee('Hidden item')->assertDontSee('The program is published here after the review.');
    }

    public function test_the_example_link_is_left_out_when_no_past_program_exists(): void
    {
        Conference::factory()->upcoming()->create(['slug' => 'exconf-next2']);
        $this->get($this->url('', 'exconf-next2'))->assertOk()->assertSee('How the program will look')->assertDontSee('See the');
    }

    public function test_a_draft_or_unknown_conference_answers_404(): void
    {
        $draft = Conference::factory()->draft()->create(['slug' => 'exconf-draft', 'program_published_at' => now()]);
        $session = $this->makeSession($draft, 'Draft session');
        $this->makeSlot($session, null, null);
        $this->get($this->url('', 'exconf-draft'))->assertNotFound();
        $this->get($this->url('', 'nothing-here'))->assertNotFound();
        $this->get($this->url('', 'exconf-draft').'?day=2026-11-09')->assertNotFound();
    }

    public function test_the_session_line_comes_from_the_slot_on_the_list_and_the_abstract_page(): void
    {
        [, , $abstract] = $this->simpleProgram();
        $line = 'Session Parallel session 1';
        $expected = 'Parallel session 1 · Monday, 9 November 2026 · <time datetime="2026-11-09T18:25:00Z">13:25</time> (Raleigh time) · Hall A (example)';
        $short = 'Parallel session 1 · Mon 9 Nov · <time datetime="2026-11-09T18:25:00Z">13:25</time> (Raleigh time) · Hall A (example)';

        $list = $this->get('/conferences/exconf-prog/abstracts')->assertOk()->getContent();
        $this->assertStringContainsString($short, $list);
        $this->assertStringNotContainsString('Monday, 9 November', $list);
        $this->assertStringNotContainsString($line, $list);
        $page = $this->get('/conferences/exconf-prog/abstracts/'.$abstract->id)->assertOk()->getContent();
        $this->assertStringContainsString($expected.' · Presentation · Conference abstract', $page);
        $this->assertSame(2, substr_count($page, $expected));
        $this->assertStringNotContainsString('Mon 9 Nov', $page);
    }

    public function test_the_word_session_is_matched_as_a_whole_word(): void
    {
        $session = $this->makeSession($this->conference, 'Possession and play', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $abstract = $this->abstract('Invented whole word talk');
        $this->makeSlot($session, null, $abstract, '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->get('/conferences/exconf-prog/abstracts/'.$abstract->id)->assertOk()->assertSee('Session Possession and play · Monday', false);
    }

    public function test_times_follow_daylight_saving_time_in_the_conference_zone(): void
    {
        $before = $this->makeSession($this->conference, 'Before the change', '2026-10-31 17:25:00', '2026-10-31 18:25:00');
        $after = $this->makeSession($this->conference, 'After the change', '2026-11-02 18:25:00', '2026-11-02 19:25:00');
        $this->makeSlot($before, null, null, '2026-10-31 17:25:00', '2026-10-31 17:45:00', 'Invented early item');
        $this->makeSlot($after, null, null, '2026-11-02 18:25:00', '2026-11-02 18:45:00', 'Invented late item');
        // 13:25 New York is UTC-4 on 31 October and UTC-5 on 2 November (clocks went back on 1 November).
        $this->get($this->url('?day=2026-10-31'))->assertOk()->assertSee('<time datetime="2026-10-31T17:25:00Z">13:25</time>', false);
        $this->get($this->url('?day=2026-11-02'))->assertOk()->assertSee('<time datetime="2026-11-02T18:25:00Z">13:25</time>', false);
    }

    public function test_a_title_without_the_word_session_gets_it_in_front(): void
    {
        $session = $this->makeSession($this->conference, '3', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $abstract = $this->abstract('Invented numbered talk');
        $this->makeSlot($session, null, $abstract, '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->get('/conferences/exconf-prog/abstracts/'.$abstract->id)->assertOk()->assertSee('Session 3 · Monday, 9 November 2026', false);
    }

    public function test_an_online_talk_without_a_slot_reads_pre_recorded_and_other_talks_keep_the_format(): void
    {
        $online = $this->abstract('Invented online talk', ConferenceAbstract::PUBLISHED, ['format' => 'online']);
        $plain = $this->abstract('Invented plain talk');
        $this->get('/conferences/exconf-prog/abstracts/'.$online->id)->assertOk()->assertSee('Pre-recorded talk · Conference abstract', false);
        $this->get('/conferences/exconf-prog/abstracts/'.$plain->id)->assertOk()->assertSee('Presentation · Conference abstract', false);
    }

    public function test_the_session_line_needs_a_published_program_and_a_slot_of_this_conference(): void
    {
        [, , $abstract] = $this->simpleProgram();
        $this->conference->forceFill(['program_published_at' => null])->save();
        $this->get('/conferences/exconf-prog/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Hall A (example)')->assertSee('Presentation · Conference abstract', false);

        // A slot of another conference on the same abstract id (a raw insert past the unique key of this one) shows no line.
        $this->conference->forceFill(['program_published_at' => now()])->save();
        $other = Conference::factory()->create(['slug' => 'exconf-other', 'program_published_at' => now()]);
        $session = $this->makeSession($other, 'Foreign session', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        DB::table('conference_slots')->where('conference_abstract_id', $abstract->id)->delete();
        DB::table('conference_slots')->insert([
            'conference_session_id' => $session->id, 'conference_abstract_id' => $abstract->id,
            'starts_at' => '2026-11-09 18:25:00', 'ends_at' => '2026-11-09 18:45:00', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->get('/conferences/exconf-prog/abstracts/'.$abstract->id)->assertOk()->assertDontSee('Foreign session')->assertSee('Presentation · Conference abstract', false);
    }

    public function test_the_day_filter_on_the_list_uses_the_days_of_the_program(): void
    {
        $hall = $this->makeRoom($this->conference, 'Hall A (example)', 1);
        $one = $this->makeSession($this->conference, 'Day one session', '2026-11-09 18:25:00', '2026-11-09 19:40:00');
        $two = $this->makeSession($this->conference, 'Day two session', '2026-11-10 15:00:00', '2026-11-10 16:00:00');
        $a = $this->abstract('Invented talk A', ConferenceAbstract::PUBLISHED, ['position' => 1]);
        $b = $this->abstract('Invented talk B', ConferenceAbstract::PUBLISHED, ['position' => 2]);
        $c = $this->abstract('Invented talk C', ConferenceAbstract::PUBLISHED, ['position' => 3]);
        $this->makeSlot($one, $hall, $a, '2026-11-09 19:00:00', '2026-11-09 19:20:00');
        $this->makeSlot($one, $hall, $c, '2026-11-09 18:25:00', '2026-11-09 18:45:00');
        $this->makeSlot($two, $hall, $b, '2026-11-10 15:00:00', '2026-11-10 15:20:00');

        $html = $this->get('/conferences/exconf-prog/abstracts')->assertOk()->assertSee('Mon 9 Nov (2)')->assertSee('Tue 10 Nov (1)')->getContent();
        $this->assertStringContainsString('name="day" value="2026-11-09"', $html);

        $day = $this->get('/conferences/exconf-prog/abstracts?day=2026-11-09')->assertOk()->assertSee('2 of 3 entries')->assertDontSee('Invented talk B')->getContent();
        // In the order of the day: C at 13:25 before A at 14:00.
        $this->assertLessThan(strpos($day, 'Invented talk A'), strpos($day, 'Invented talk C'));
        $this->get('/conferences/exconf-prog/abstracts?day=2026-11-10')->assertOk()->assertSee('1 of 3 entries')->assertSee('Invented talk B');
        // A day without talks is ignored like any unknown value.
        $this->get('/conferences/exconf-prog/abstracts?day=2026-11-11')->assertOk()->assertSee('All 3 entries');
    }

    public function test_a_guest_sees_no_agenda_form(): void
    {
        $this->simpleProgram();
        // The guest's plus is a link and a hidden button (R4-15), never a form. The one form is the hidden calendar form (R4-16), with no ids.
        $html = $this->get($this->url())->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<form'));
        $this->assertStringContainsString('data-agenda-ics', $html);
        $this->assertStringNotContainsString('data-agenda-form', $html);
    }
}
