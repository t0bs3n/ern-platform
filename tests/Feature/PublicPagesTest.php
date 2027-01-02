<?php

namespace Tests\Feature;

use App\Members\ActivationLink;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ConferenceSponsor;
use App\Models\LectureSeries;
use App\Models\News;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\SeriesLecture;
use App\Models\TeachingUnit;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Database\Seeders\EventSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesBooks;
use Tests\TestCase;

/**
 * R1-20: every public address answers 200, has exactly one h1 and a page title.
 */
class PublicPagesTest extends TestCase
{
    use MakesBooks;
    use RefreshDatabase;

    private const FIXED = [
        '/', '/news', '/about', '/get-involved', '/join', '/conferences', '/events', '/database', '/database/lists',
        '/teaching', '/teaching/guide', '/teaching/propose', '/teaching/my-lectures', '/podcast', '/live', '/code-of-conduct', '/report-a-concern', '/imprint', '/privacy',
        '/members/sign-in', '/members/forgot-password', '/members/reset-password/some-token',
    ];

    /** @return list<string> */
    private function addresses(): array
    {
        $this->seed([ContentSeeder::class, EventSeeder::class]);

        $addresses = self::FIXED;
        foreach (News::published()->pluck('slug') as $slug) {
            $addresses[] = '/news/'.$slug;
        }
        // R2-23: the pages of the database, the reading lists and the saved library.
        $publication = Publication::factory()->create(['title' => 'An invented study for the address list', 'slug' => 'invented-address-list']);
        $list = new ReadingList(['slug' => 'invented-list', 'name' => 'An invented list', 'note' => 'Invented, for the address list.', 'order' => 'newest_first']);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $list->publications()->attach($publication->id);
        array_push($addresses, '/database/'.$publication->slug, '/database/lists/'.$list->slug, '/database?q=invented', '/database?q=nothingmatchesthis', '/saved');

        // R3-28: a unit page and its teacher guide, a lecture page, the library with a filter and the transcript search.
        $unit = TeachingUnit::factory()->ready()->create(['title' => 'An invented unit for the address list', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'chapters' => [[0, 'Start']]]);
        $series = LectureSeries::factory()->published()->create(['year' => 2031]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'topic' => 'An invented lecture topic for the address list', 'teaching_unit_id' => $unit->id]);
        array_push($addresses, '/teaching/'.$unit->slug, '/teaching/'.$unit->slug.'/teacher-guide', '/teaching/series/2031/1', '/teaching?level=Master', '/teaching/'.$unit->slug.'?q=start');
        array_push($addresses, ...$this->conferenceAddresses());
        foreach (Conference::all() as $conference) {
            $addresses[] = '/conferences/'.$conference->slug;
            $addresses[] = '/conferences/'.$conference->slug.'/'.($conference->status === Conference::UPCOMING ? 'call' : 'summary');
        }

        return $addresses;
    }

    /**
     * R4-28: the conference pages of release 4 with invented content: an upcoming and a past conference with abstracts, a recording,
     * a published program, a sponsor and a registration host.
     *
     * @return list<string>
     */
    private function conferenceAddresses(): array
    {
        Storage::fake('local');
        $addresses = [];
        foreach ([[Conference::factory()->upcoming(), 'EXCONFNEW', ['', 'call', 'registration']], [Conference::factory()->state(['status' => Conference::PAST]), 'EXCONFOLD', ['', 'summary', 'abstracts', 'abstracts?q=invented', 'abstracts?q=nothingmatchesthis', 'abstracts?video=1']]] as [$factory, $name, $tabs]) {
            $conference = $factory->create(['name' => $name, 'slug' => strtolower($name)]);
            $conference->forceFill(['registration_host' => 'Invented Host (example)', 'registration_url' => 'https://register.example.org/', 'registration_opens_on' => '2020-01-01', 'program_published_at' => now()])->save();
            (new ConferenceSponsor)->forceFill(['conference_id' => $conference->id, 'name' => 'Invented Sponsor (example)', 'level' => 'main', 'link' => 'https://sponsor.example.org/', 'agreed_on' => '2026-01-01', 'shown' => true, 'position' => 0])->save();
            $starts = $conference->start_date->toDateString().' 09:00:00';
            $ends = $conference->start_date->toDateString().' 10:00:00';
            $session = (new ConferenceSession)->forceFill(['conference_id' => $conference->id, 'title' => 'Invented session', 'kind' => 'parallel', 'starts_at' => $starts, 'ends_at' => $ends]);
            $session->save();
            $room = (new ConferenceRoom)->forceFill(['conference_id' => $conference->id, 'name' => 'Invented room', 'position' => 0]);
            $room->save();
            $abstracts = ConferenceAbstract::factory()->count(2)->create(['conference_id' => $conference->id, 'status' => ConferenceAbstract::PUBLISHED]);
            $abstracts[0]->forceFill(['title' => 'An invented talk with a recording at '.$name, 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true, 'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-01-01'])->save();
            (new ConferenceSlot)->forceFill(['conference_session_id' => $session->id, 'conference_room_id' => $room->id, 'conference_abstract_id' => $abstracts[0]->id, 'starts_at' => $starts, 'ends_at' => $ends])->save();
            if ($conference->status === Conference::PAST) {
                $this->makeBook($conference);
                $tabs[] = 'book';
            }
            foreach ([...$tabs, 'program', 'sponsors', 'abstracts/'.$abstracts[0]->id] as $tab) {
                $addresses[] = rtrim('/conferences/'.$conference->slug.'/'.$tab, '/');
            }
        }

        return $addresses;
    }

    public function test_the_conference_pages_load_nothing_from_outside_and_skip_no_heading_level(): void
    {
        foreach ($this->conferenceAddresses() as $address) {
            $html = (string) $this->get($address)->assertOk()->getContent();

            $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|frameset|embed|object)\b/i', $html, $address.' should have no frame');
            preg_match_all('/<(?:script|img|source|link(?=[^>]*rel="(?:stylesheet|modulepreload|preload)"))\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $found);
            $this->assertNotEmpty($found[1], $address);
            foreach ($found[1] as $source) {
                $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.preg_quote(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost', '#').'[/:])#i', $source, $address);
            }
            preg_match_all('/<h([1-6])[\s>]/i', $html, $levels);
            $last = 0;
            foreach ($levels[1] as $level) {
                $this->assertLessThanOrEqual($last + 1, (int) $level, $address.' skips a heading level (h'.$last.' then h'.$level.')');
                $last = (int) $level;
            }
        }
    }

    public function test_the_rows_of_links_are_not_announced_as_tabs(): void
    {
        foreach (File::allFiles(resource_path('views')) as $file) {
            $this->assertStringNotContainsString('role="tab', (string) file_get_contents($file->getPathname()), $file->getFilename().' names a tab, but the rows above the pages are links');
        }
    }

    public function test_no_conference_view_prints_unescaped_text(): void
    {
        $files = [];
        foreach (['views/conferences', 'views/admin/conference'] as $folder) {
            foreach (File::allFiles(resource_path($folder)) as $file) {
                $files[] = $file->getPathname();
            }
        }
        $this->assertGreaterThan(40, count($files));
        foreach ($files as $file) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($file), basename($file).' prints unescaped text');
        }
    }

    private function assertOneHeadingAndTitle(TestResponse $response, string $address): void
    {
        $html = (string) $response->getContent();

        $this->assertSame(1, preg_match_all('/<h1[\s>]/i', $html), $address.' should have exactly one h1');
        $this->assertSame(1, preg_match('#<title>\s*([^<]*\S)\s*</title>#', $html), $address.' should have a page title');
        $this->assertSame(1, preg_match('#<html[^>]* lang="en"#', $html), $address.' should declare its language');
    }

    public function test_every_public_address_answers_200_with_one_h1_and_a_title(): void
    {
        config(['ern.concern.address' => 'ombudsperson@example.test']); // R1-17: without it the concern page says it cannot send
        $addresses = $this->addresses();
        $this->assertGreaterThan(count(self::FIXED) + 5, count($addresses));

        foreach ($addresses as $address) {
            $response = $this->get($address);
            $this->assertSame(200, $response->status(), $address.' should answer 200');
            $this->assertOneHeadingAndTitle($response, $address);
        }
    }

    public function test_the_database_pages_load_nothing_from_outside(): void
    {
        // R2-23: no script, frame, embed or style sheet from another host on the search page or a publication page.
        $this->seed([ContentSeeder::class]);
        $publication = Publication::factory()->create(['slug' => 'invented-outside-check']);

        foreach (['/database', '/database?q=invented', '/database/'.$publication->slug, '/database/lists', '/saved'] as $address) {
            $html = (string) $this->get($address)->assertOk()->getContent();

            $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|frameset|embed|object)\b/i', $html, $address.' should have no frame');
            preg_match_all('/<(?:script|link)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $matches);
            foreach ($matches[0] as $i => $tag) {
                if (preg_match('/^<link\b(?![^>]*rel="(?:stylesheet|modulepreload|preload)")/i', $tag) || str_contains($tag, 'rel="alternate"') || str_contains($tag, 'rel="canonical"')) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.preg_quote(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost', '#').'[/:])#i', $matches[1][$i], $address.' loads from outside: '.$tag);
            }
        }
    }

    public function test_the_search_page_has_its_label_its_live_line_and_the_publication_page_a_labeled_report_field(): void
    {
        $publication = Publication::factory()->create(['title' => 'Invented study of labels', 'slug' => 'invented-labels']);

        $search = (string) $this->get('/database')->assertOk()->getContent();
        $this->assertStringContainsString('<label class="x-vh" for="db-q">Search the database</label>', $search);
        $this->assertStringContainsString('<p class="x-filterline" aria-live="polite">', $search);
        // The save button of a visitor without an account says whether the entry is saved (the script sets it).
        $this->assertStringContainsString('aria-pressed="false" aria-describedby="browser-note"', $search);
        // MySQL's full-text index does not see rows written inside the test's transaction, so the hit is checked on SQLite.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->get('/database?q=invented')->assertSee('<mark>', false);
        }

        $page = (string) $this->get('/database/'.$publication->slug)->assertOk()->getContent();
        $this->assertStringContainsString('<label class="x-field" for="rep-in"', $page);
        $this->assertStringContainsString('aria-pressed="false"', $page);
    }

    public function test_the_stylesheet_wraps_long_words_and_keeps_marks_readable(): void
    {
        $css = (string) file_get_contents(public_path('css/ern.css'));

        $this->assertMatchesRegularExpression('/\.x-pre\s*\{[^}]*white-space:\s*pre-wrap[^}]*overflow-wrap:\s*anywhere/', $css);
        $this->assertMatchesRegularExpression('/\.x-abstract h1\s*\{[^}]*overflow-wrap:\s*anywhere/', $css);
        $this->assertMatchesRegularExpression('/\.x-pub mark[^{]*\{[^}]*color:\s*hsl\(var\(--foreground\)\)/', $css);
        $this->assertMatchesRegularExpression('/\.x-item-main,\s*\.x-detail,\s*\.x-card\s*\{[^}]*overflow-wrap:\s*anywhere/', $css);
        $this->assertMatchesRegularExpression('/@media \(forced-colors: active\)\s*\{[^{]*\.x-pub mark[^{]*\{[^}]*background:\s*Mark/', $css);
    }

    public function test_the_unit_page_and_the_lecture_page_load_nothing_from_outside_at_first(): void
    {
        // R3-28: the player and its chapters are links until the visitor presses "Play here". The first response has no
        // script, frame, embed or style sheet from another host.
        $this->seed([ContentSeeder::class]);
        $unit = TeachingUnit::factory()->ready()->create(['title' => 'An invented unit for the outside check', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'chapters' => [[0, 'Start'], [60, 'Next']]]);
        $series = LectureSeries::factory()->published()->create(['year' => 2031]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'teaching_unit_id' => $unit->id]);
        $recordingUnit = TeachingUnit::factory()->recordingOnly()->create(['title' => 'An invented unit at recording for the outside check', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'chapters' => [[0, 'Start'], [60, 'Next']]]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2, 'starts_at' => '2020-09-11 14:00:00', 'teaching_unit_id' => $recordingUnit->id]);

        foreach (['/teaching/'.$unit->slug, '/teaching/'.$unit->slug.'/teacher-guide', '/teaching/series/2031/1', '/teaching/series/2031/2', '/teaching/propose', '/teaching/my-lectures'] as $address) {
            $html = (string) $this->get($address)->assertOk()->getContent();

            $this->assertDoesNotMatchRegularExpression('/<(iframe|frame|frameset|embed|object)\b/i', $html, $address.' should have no frame');
            preg_match_all('/<(?:script|link|img|source)\b[^>]*\b(?:src|href)="([^"]*)"/i', $html, $matches);
            foreach ($matches[0] as $i => $tag) {
                if (preg_match('/^<link\b(?![^>]*rel="(?:stylesheet|modulepreload|preload)")/i', $tag)) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression('#^(?:https?:)?//(?!'.preg_quote(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost', '#').'[/:])#i', $matches[1][$i], $address.' loads from outside: '.$tag);
            }
        }
    }

    public function test_the_teaching_pages_skip_no_heading_level(): void
    {
        $this->seed([ContentSeeder::class]);
        $unit = TeachingUnit::factory()->ready()->create(['title' => 'An invented unit for the heading check', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'chapters' => [[0, 'Start']]]);
        $series = LectureSeries::factory()->published()->create(['year' => 2031]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 1, 'teaching_unit_id' => $unit->id]);
        // A past lecture whose public unit is at "recording": the lecture page shows the player and the chapters.
        $recordingUnit = TeachingUnit::factory()->recordingOnly()->create(['title' => 'An invented unit at recording', 'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'chapters' => [[0, 'Start'], [60, 'Next']]]);
        SeriesLecture::factory()->create(['lecture_series_id' => $series->id, 'number' => 2, 'starts_at' => '2020-09-11 14:00:00', 'teaching_unit_id' => $recordingUnit->id]);

        foreach (['/teaching', '/teaching/guide', '/teaching/'.$unit->slug, '/teaching/'.$unit->slug.'/teacher-guide', '/teaching/series/2031/1', '/teaching/series/2031/2', '/teaching/propose', '/teaching/my-lectures'] as $address) {
            preg_match_all('/<h([1-6])[\s>]/i', (string) $this->get($address)->assertOk()->getContent(), $found);
            $last = 0;
            foreach ($found[1] as $level) {
                $this->assertLessThanOrEqual($last + 1, (int) $level, $address.' skips a heading level (h'.$last.' then h'.$level.')');
                $last = (int) $level;
            }
        }
    }

    public function test_no_teaching_view_or_teaching_mail_prints_unescaped_text(): void
    {
        // R3-28: the public teaching views, the Teaching tab views and the mails about proposals and "My lectures" escape
        // everything (CLAUDE.md rule 6). The older member mails are not part of this release.
        $files = array_merge(
            glob(resource_path('views/teaching/*.blade.php')) ?: [],
            glob(resource_path('views/teaching/partials/*.blade.php')) ?: [],
            glob(resource_path('views/admin/teaching/*.blade.php')) ?: [],
            glob(resource_path('views/mail/proposal-*.blade.php')) ?: [],
            glob(resource_path('views/mail/my-lectures-*.blade.php')) ?: [],
        );
        $this->assertGreaterThan(30, count($files));

        foreach ($files as $file) {
            $this->assertStringNotContainsString('{!!', (string) file_get_contents($file), basename($file).' prints unescaped text');
        }
    }

    public function test_the_stylesheet_wraps_a_long_title_in_the_admin_preview(): void
    {
        $css = (string) file_get_contents(public_path('css/ern.css'));

        $this->assertMatchesRegularExpression('/\.x-mail\s*\{[^}]*overflow-wrap:\s*anywhere/', $css);
    }

    /** R1-74: the menu can be scrolled in a low window, and the text on the banner photos stays dark. */
    public function test_the_stylesheet_keeps_the_menu_reachable_and_the_banner_readable(): void
    {
        $css = (string) file_get_contents(public_path('css/ern.css'));

        $this->assertMatchesRegularExpression('/\.mobile-menu\.active, \.mobile-menu:target\s*\{[^}]*overflow-y:\s*auto/', $css);
        $this->assertMatchesRegularExpression('/\.hero-section \.news-date, \.hero-section p\s*\{[^}]*--foreground\) \/ \.9\)/', $css);
        // On paper only the row of days is thinned out: chips elsewhere are content (keywords, chapters).
        $this->assertStringContainsString('.x-daychips .x-chip:not([aria-current="page"])', $css);
        $this->assertStringNotContainsString('.x-chips .x-chip:not(', $css);
        $this->assertStringContainsString("document.querySelector('.x-formerr a[href^=\"#\"]')", (string) file_get_contents(public_path('js/ern.js')));
    }

    public function test_public_pages_use_us_spelling(): void
    {
        // docs/DECISIONS.md: US spelling everywhere. Proper names such as "... Centre (MMTC)" are allowed.
        $uk = '/\b(organis(e|ed|es|ing|ation|ations|er|ers)|programmes?|behaviours?|colours?|favour(ite)?s?|honour|labour|licence|defence|recognis(e|ed|es|ing)|catalogue|travell(ed|ing)|cancell(ed|ing)|enrolment|analys(e|ed|es|ing)|whilst|amongst)\b/i';

        foreach ($this->addresses() as $address) {
            $html = (string) $this->get($address)->getContent();
            // The posts of the old website keep the wording of their authors (R1-71).
            if (str_starts_with($address, '/news/')) {
                $html = (string) preg_replace('#<div class="entry-content">.*</article>#s', '', $html);
            }
            $text = strip_tags($html);

            $this->assertDoesNotMatchRegularExpression($uk, $text, $address);
        }
    }

    public function test_no_public_page_names_the_person_behind_the_ombudsperson_role(): void
    {
        foreach ($this->addresses() as $address) {
            $text = strip_tags((string) $this->get($address)->getContent());

            // The role may be mentioned ("The ERN Ombudsperson reads every report"), never next to a name.
            $this->assertDoesNotMatchRegularExpression('/[A-Z][a-z]+\s*\((?:ERN )?Ombudsperson\)|Ombudsperson[:,]?\s+[A-Z][a-z]+ [A-Z][a-z]+/', $text, $address);
        }
    }

    public function test_page_titles_differ_between_pages(): void
    {
        $titles = [];
        foreach ($this->addresses() as $address) {
            preg_match('#<title>\s*([^<]*\S)\s*</title>#', (string) $this->get($address)->getContent(), $match);
            $titles[$address] = $match[1] ?? '';
        }

        // Pages of one step share a title: the tabs of a conference, and the two halves of
        // "Set a new password" (asking for the link and using it), and the search page with a search. All others have their own.
        $groups = [];
        foreach ($titles as $address => $title) {
            $this->assertNotSame('', $title, $address);
            $group = preg_replace(['#/(call|summary|abstracts)$#', '#^/members/reset-password/.*$#', '#\?.*$#'], ['', '/members/forgot-password', ''], (string) preg_replace('#\?.*$#', '', $address));
            $groups[$title][$group] = true;
        }
        foreach ($groups as $title => $members) {
            $this->assertCount(1, $members, 'Pages share the title "'.$title.'": '.implode(', ', array_keys($members)));
        }
    }

    public function test_the_pages_after_joining_and_from_the_welcome_link_have_one_h1_and_a_title(): void
    {
        $this->assertOneHeadingAndTitle($this->withSession(['joined' => 'Ada'])->get('/join')->assertOk()->assertSee('Thank you, Ada'), '/join after sending');

        $link = ActivationLink::for(User::factory()->withoutPassword()->create());
        $this->assertOneHeadingAndTitle($this->get($link)->assertOk(), 'activation');
        $this->assertOneHeadingAndTitle($this->get($link.'x'), 'broken activation');
    }

    public function test_the_not_found_page_has_one_h1_and_a_title(): void
    {
        $response = $this->get('/no-such-page');

        $response->assertNotFound();
        $this->assertOneHeadingAndTitle($response, '/no-such-page');
    }
}
