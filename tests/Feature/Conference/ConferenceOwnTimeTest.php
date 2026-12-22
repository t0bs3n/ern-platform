<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/**
 * R4-33: the markup behind "your own time". The server sends only the conference's time and the exact UTC moment; the
 * browser adds the rest (checked in a real browser, see docs/briefs/R4-33.md). Invented data only; "today" is pinned.
 */
class ConferenceOwnTimeTest extends TestCase
{
    use MakesAgenda;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAgenda();
    }

    public function test_every_time_on_the_program_has_its_utc_moment_and_the_conference_text_is_unchanged(): void
    {
        $this->talk('Invented talk A', '2027-11-09 14:10:00', '2027-11-09 14:30:00');
        $this->item('Invented keynote (example)', '2027-11-09 15:10:00', '2027-11-09 15:30:00');

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        $this->assertStringContainsString('<time datetime="2027-11-09T14:10:00Z">09:10</time>', $html);
        $this->assertStringContainsString('<time datetime="2027-11-09T15:10:00Z">10:10</time>', $html);
        $this->assertStringContainsString('<time datetime="2027-11-09T14:00:00Z">09:00</time> to <time datetime="2027-11-09T17:00:00Z">12:00</time>', $html);
        $this->assertSame(substr_count($html, '<time '), preg_match_all('/<time datetime="\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:00Z">\d{2}:\d{2}<\/time>/', $html));
        $this->assertStringContainsString('All times are Raleigh time.</p>', $html);
        // The zone the script compares with: the conference's, once for the page.
        $this->assertStringContainsString('data-conference-zone="America/New_York"', $html);
        $this->assertSame(1, substr_count($html, 'data-own-time-note'));
        $this->assertStringNotContainsString('your time', $html);
    }

    public function test_the_agenda_clash_notice_of_a_member_keeps_its_utc_moments(): void
    {
        $member = User::factory()->create();
        $a = $this->talk('Invented talk A', '2027-11-09 14:10:00', '2027-11-09 14:30:00');
        $b = $this->talk('Invented talk B', '2027-11-09 14:20:00', '2027-11-09 14:40:00', $this->hallB);
        $this->inAgenda($member, $a, $b);

        $html = $this->actingAs($member)->get($this->programUrl().'?mine=1')->assertOk()->getContent();

        $this->assertStringContainsString('Two talks in your agenda overlap', $html);
        $this->assertSame(1, substr_count($html, '(<time datetime="2027-11-09T14:10:00Z">09:10</time>, Hall A (example)) and '));
        $this->assertStringContainsString('(<time datetime="2027-11-09T14:20:00Z">09:20</time>, Hall B (example))', $html);
    }

    public function test_the_guest_buttons_carry_the_utc_moments_the_script_builds_clash_lines_from(): void
    {
        $this->talk('Invented talk A', '2027-11-09 14:10:00', '2027-11-09 14:30:00');

        $html = $this->get($this->programUrl())->assertOk()->getContent();

        $this->assertStringContainsString('data-start="2027-11-09T14:10:00Z" data-end="2027-11-09T14:30:00Z" data-time="09:10"', $html);
    }

    public function test_the_session_line_of_the_abstract_page_and_the_list_have_the_moment_and_the_zone(): void
    {
        $slot = $this->talk('Invented talk A', '2027-11-09 14:10:00', '2027-11-09 14:30:00');
        $abstractId = $slot->conference_abstract_id;

        $page = $this->get('/conferences/exconfag/abstracts/'.$abstractId)->assertOk()->getContent();
        $this->assertStringContainsString('<time datetime="2027-11-09T14:10:00Z">09:10</time> (Raleigh time)', $page);
        $this->assertStringContainsString('data-conference-zone="America/New_York"', $page);

        // The list is the tab of a past conference.
        $this->conference->update(['status' => Conference::PAST, 'start_date' => '2027-10-09', 'end_date' => '2027-10-11']);
        $list = $this->get('/conferences/exconfag/abstracts')->assertOk()->getContent();
        $this->assertStringContainsString('<time datetime="2027-11-09T14:10:00Z">09:10</time> (Raleigh time)', $list);
        $this->assertStringContainsString('data-conference-zone="America/New_York"', $list);
    }

    public function test_the_zone_follows_the_conference_and_daylight_saving_time(): void
    {
        // 2027-03-14 is the day New York clocks go forward: 13:00 UTC is 09:00 (UTC-4), but 06:30 UTC on 13 March is 01:30 (UTC-5).
        $before = $this->makeSession($this->conference, 'Before change (example)', '2027-03-13 06:30:00', '2027-03-13 07:30:00');
        $after = $this->makeSession($this->conference, 'After change (example)', '2027-03-14 13:00:00', '2027-03-14 14:00:00');
        $this->item('Invented early item', '2027-03-13 06:30:00', '2027-03-13 06:50:00', $before);
        $this->item('Invented late item', '2027-03-14 13:00:00', '2027-03-14 13:20:00', $after);

        $this->get($this->programUrl().'?day=2027-03-13')->assertOk()->assertSee('<time datetime="2027-03-13T06:30:00Z">01:30</time>', false);
        $this->get($this->programUrl().'?day=2027-03-14')->assertOk()->assertSee('<time datetime="2027-03-14T13:00:00Z">09:00</time>', false);
    }

    public function test_no_form_or_request_carries_a_time_zone_and_the_script_block_sends_nothing(): void
    {
        $member = User::factory()->create();
        $this->talk('Invented talk A');
        $pages = [$this->get($this->programUrl())->getContent(), $this->actingAs($member)->get($this->programUrl())->getContent()];

        foreach ($pages as $html) {
            preg_match_all('/<(?:input|select|textarea|button)\b[^>]*>/i', $html, $fields);
            foreach ($fields[0] as $field) {
                $this->assertDoesNotMatchRegularExpression('/(?:name|id)="[^"]*(?:zone|tz|offset|locale)[^"]*"/i', $field);
            }
            $this->assertDoesNotMatchRegularExpression('/<form\b[^>]*(?:zone|offset)/i', $html);
        }

        $script = file_get_contents(public_path('js/ern.js'));
        $start = strpos($script, '// Own time (R4-33)');
        $end = strpos($script, '// End of the own time block.');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($script, $start, $end - $start);
        $this->assertLessThan(4500, strlen($block));
        $this->assertStringContainsString('textContent', $block);
        foreach (['localStorage', 'sessionStorage', 'document.cookie', 'fetch(', 'XMLHttpRequest', 'sendBeacon', 'FormData', 'eval(', 'innerHTML', 'insertAdjacentHTML', 'WebSocket', 'EventSource', 'location', 'history'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $block, $forbidden);
        }
        // The clash lines the script builds ask the block for the same text.
        $this->assertSame(2, substr_count($script, 'window.ernOwnTime(line)'));
    }

    public function test_the_agenda_button_keeps_the_keyboard_focus_and_sends_once(): void
    {
        // R4-28: `disabled` would take the focus away; the guard stands before the request.
        $script = (string) file_get_contents(public_path('js/ern.js'));
        $block = substr($script, (int) strpos($script, '// Personal agenda (R4-14)'), (int) strpos($script, '// End of the personal agenda block.') - (int) strpos($script, '// Personal agenda (R4-14)'));

        $this->assertStringNotContainsString('button.disabled', $block);
        $this->assertLessThan(strpos($block, 'fetch(form.action'), strpos($block, "button.getAttribute('aria-disabled') === 'true'"));
        $this->assertStringContainsString("window.addEventListener('pageshow'", $block);
    }
}
