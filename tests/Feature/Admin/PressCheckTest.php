<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use App\Press\PressCheck;
use App\Press\PressCheckOutcome;
use App\Teaching\WithdrawalRecordException;
use Database\Seeders\PressSourceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/** R6-04: the editor's check of press headlines. Invented sources and headlines only; the clock is pinned. */
class PressCheckTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    private const NOW = '2027-02-10 12:00:00';

    private User $editor;

    private PressSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::NOW);
        $this->editor = User::factory()->withRoles(Role::Editor)->create();
        $this->source = $this->makeSource(['name' => 'Source A (example)']);
    }

    private function press(string $name, mixed $item = null, array $body = [])
    {
        return $this->actingAs($this->editor)->post($item === null ? route($name) : route($name, $item), $body);
    }

    /** The part of the page that this task writes: after the heading, before the footer (the site frame has its own logo and script). */
    private function panel(string $html): string
    {
        $start = strpos($html, '<h2 class="x-h2">Press headlines');
        $this->assertNotFalse($start);

        return substr($html, $start, strpos($html, '<footer') - $start);
    }

    private function recordFile(): string
    {
        return config('ern.withdrawal_folder').'/press-2027-02.txt';
    }

    /** @return list<string> */
    private function lines(): array
    {
        return is_file($this->recordFile()) ? array_values(array_filter(explode("\n", (string) file_get_contents($this->recordFile())))) : [];
    }

    private function logs(string $action): int
    {
        return ContentLog::where('kind', ContentLog::KIND_PRESS)->where('action', $action)->count();
    }

    public function test_show_sets_status_decider_time_and_one_log_line(): void
    {
        $item = $this->makeItem($this->source);

        $this->press('admin.content.press.show', $item->id)->assertRedirect(route('admin.content.press.index'))->assertSessionHas('status', 'Shown to members.');

        $row = $item->fresh();
        $this->assertSame(PressItem::SHOWN, $row->status);
        $this->assertSame($this->editor->id, $row->decided_by);
        $this->assertSame('2027-02-10 12:00:00', $row->decided_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, ContentLog::count());
        $log = ContentLog::first();
        $this->assertSame([ContentLog::KIND_PRESS, ContentLog::PUBLISHED, $this->editor->id, $item->id], [$log->kind, $log->action, $log->actor_id, $log->item_id]);
        $this->assertSame([], $this->lines());
    }

    public function test_leave_out_waiting_only(): void
    {
        $item = $this->makeItem($this->source);

        $this->press('admin.content.press.leave-out', $item->id)->assertSessionHas('status', 'Left out.');

        $row = $item->fresh();
        $this->assertSame(PressItem::LEFT_OUT, $row->status);
        $this->assertSame($this->editor->id, $row->decided_by);
        $this->assertNotNull($row->decided_at);
        $this->assertSame(1, $this->logs(ContentLog::LEFT_OUT));
        $this->assertSame([], $this->lines());
    }

    public function test_take_down_shown_only_and_writes_one_record_line(): void
    {
        $found = now()->subHours(5);
        $item = $this->makeItem($this->source, ['status' => PressItem::SHOWN, 'found_at' => $found, 'decided_at' => now()->subDay()]);

        $this->press('admin.content.press.take-down', $item->id)->assertSessionHas('status', 'Taken down.');

        $row = $item->fresh();
        $this->assertSame(PressItem::LEFT_OUT, $row->status);
        $this->assertSame($this->editor->id, $row->decided_by);
        $this->assertSame('2027-02-10 12:00:00', $row->decided_at->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->logs(ContentLog::HIDDEN));
        $this->assertSame([now()->getTimestamp().' press '.$item->id.' '.$found->getTimestamp().' hidden'], $this->lines());
    }

    public function test_a_taken_down_headline_can_be_shown_again(): void
    {
        $item = $this->makeItem($this->source, ['status' => PressItem::SHOWN]);
        $this->press('admin.content.press.take-down', $item->id);
        $this->travelTo('2027-02-10 13:00:00');

        $this->press('admin.content.press.show', $item->id)->assertSessionHas('status', 'Shown to members.');

        $row = $item->fresh();
        $this->assertSame(PressItem::SHOWN, $row->status);
        $this->assertSame('2027-02-10 13:00:00', $row->decided_at->format('Y-m-d H:i:s'));
        $this->assertSame($this->editor->id, $row->decided_by);
        $this->assertSame(1, $this->logs(ContentLog::PUBLISHED));
        $this->assertCount(1, $this->lines());
    }

    public function test_a_left_out_headline_can_be_shown_from_the_seven_day_list(): void
    {
        $item = $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT, 'decided_at' => now()->subDays(2), 'title' => 'Left out one (example)']);

        $this->actingAs($this->editor)->get(route('admin.content.press.index'))->assertSee('Left out in the last 7 days')->assertSee('Left out one (example)');
        $this->press('admin.content.press.show', $item->id)->assertSessionHas('status', 'Shown to members.');

        $this->assertSame(PressItem::SHOWN, $item->fresh()->status);
    }

    public function test_left_out_list_includes_day_7_and_not_day_8(): void
    {
        $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT, 'decided_at' => now()->subDays(7), 'title' => 'Day seven (example)']);
        $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT, 'decided_at' => now()->subDays(7)->subSecond(), 'title' => 'Day eight (example)']);

        $this->actingAs($this->editor)->get(route('admin.content.press.index'))->assertSee('Day seven (example)')->assertDontSee('Day eight (example)');
    }

    public function test_the_left_out_section_is_hidden_when_empty_and_the_other_empty_sentences_show(): void
    {
        $this->actingAs($this->editor)->get(route('admin.content.press.index'))
            ->assertSee('No headlines wait for a check.')->assertSee('No headlines are shown to members.')->assertDontSee('Left out in the last 7 days');
    }

    public function test_refused_transitions_change_nothing_and_log_nothing(): void
    {
        $shown = $this->makeItem($this->source, ['status' => PressItem::SHOWN, 'decided_at' => now()->subDay()]);
        $waiting = $this->makeItem($this->source);
        $left = $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT, 'decided_at' => now()->subDay()]);
        $before = PressItem::orderBy('id')->get()->toArray();

        $this->press('admin.content.press.leave-out', $shown->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');
        $this->press('admin.content.press.leave-out', $left->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');
        $this->press('admin.content.press.take-down', $waiting->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');
        $this->press('admin.content.press.take-down', $left->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');
        $this->press('admin.content.press.show', $shown->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');

        $this->assertSame($before, PressItem::orderBy('id')->get()->toArray());
        $this->assertSame(0, ContentLog::count());
        $this->assertSame([], $this->lines());
    }

    public function test_a_double_click_changes_once(): void
    {
        $item = $this->makeItem($this->source);
        $this->press('admin.content.press.show', $item->id);
        $decided = $item->fresh()->decided_at;
        $this->travelTo('2027-02-10 12:05:00');

        $this->press('admin.content.press.show', $item->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');

        $this->assertEquals($decided, $item->fresh()->decided_at);
        $this->assertSame(1, $this->logs(ContentLog::PUBLISHED));

        $this->press('admin.content.press.take-down', $item->id);
        $decided = $item->fresh()->decided_at;
        $this->travelTo('2027-02-10 12:10:00');
        $this->press('admin.content.press.take-down', $item->id)->assertSessionHas('status', 'Nothing changed: this headline was checked already.');

        $this->assertEquals($decided, $item->fresh()->decided_at);
        $this->assertSame(1, $this->logs(ContentLog::HIDDEN));
        $this->assertCount(1, $this->lines());
    }

    public function test_the_second_of_two_editors_finds_the_state_changed_under_the_lock(): void
    {
        // Another editor was first: the check works on the row as it is now, never on what the page showed.
        $item = $this->makeItem($this->source);
        $other = User::factory()->withRoles(Role::Editor)->create();
        $check = new PressCheck;

        $this->assertSame(PressCheckOutcome::Done, $check->leaveOut($item->id, $other->id));
        $this->assertSame(PressCheckOutcome::Skipped, $check->leaveOut($item->id, $this->editor->id));
        $this->assertSame($other->id, $item->fresh()->decided_by);

        $shown = $this->makeItem($this->source);
        $this->assertSame(PressCheckOutcome::Done, $check->show($shown->id, $other->id));
        $this->assertSame(PressCheckOutcome::Skipped, $check->leaveOut($shown->id, $this->editor->id));
        $this->assertSame(PressItem::SHOWN, $shown->fresh()->status);
        $this->assertSame(PressCheckOutcome::Done, $check->takeDown($shown->id, $other->id));
        $this->assertSame(PressCheckOutcome::Skipped, $check->takeDown($shown->id, $this->editor->id));
        $this->assertSame($other->id, $shown->fresh()->decided_by);
        $this->assertSame(1, $this->logs(ContentLog::LEFT_OUT));
        $this->assertSame(1, $this->logs(ContentLog::HIDDEN));
    }

    public function test_an_unknown_id_gives_the_sentence_not_an_error_page(): void
    {
        foreach (['show', 'leave-out', 'take-down'] as $action) {
            $this->press('admin.content.press.'.$action, 999999)->assertRedirect(route('admin.content.press.index'))
                ->assertSessionHas('status', 'This headline is not in the list any more.');
        }
        $this->assertSame(0, ContentLog::count());
    }

    public function test_show_all_shows_only_the_posted_waiting_ids(): void
    {
        $a = $this->makeItem($this->source);
        $b = $this->makeItem($this->source);
        $notPosted = $this->makeItem($this->source);

        $this->press('admin.content.press.show-page', null, ['items' => [$a->id, $b->id]])->assertSessionHas('status', '2 headlines shown to members.');

        $this->assertSame(PressItem::SHOWN, $a->fresh()->status);
        $this->assertSame(PressItem::SHOWN, $b->fresh()->status);
        $this->assertSame(PressItem::WAITING, $notPosted->fresh()->status);
        $this->assertSame(2, $this->logs(ContentLog::PUBLISHED));
        $this->assertSame($this->editor->id, $a->fresh()->decided_by);

        $one = $this->makeItem($this->source);
        $this->press('admin.content.press.show-page', null, ['items' => [$one->id]])->assertSessionHas('status', '1 headline shown to members.');
    }

    public function test_show_all_skips_forged_shown_left_out_and_unknown_ids(): void
    {
        $waiting = $this->makeItem($this->source);
        $shown = $this->makeItem($this->source, ['status' => PressItem::SHOWN, 'decided_at' => now()->subDay()]);
        $left = $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT, 'decided_at' => now()->subDay()]);

        $this->press('admin.content.press.show-page', null, ['items' => [$waiting->id, $shown->id, $left->id, 999999]])
            ->assertSessionHas('status', '1 headline shown to members. 3 stayed as they were.');

        $this->assertSame(PressItem::SHOWN, $waiting->fresh()->status);
        $this->assertSame(PressItem::LEFT_OUT, $left->fresh()->status);
        $this->assertSame(1, ContentLog::count());

        $this->press('admin.content.press.show-page', null, ['items' => [$shown->id, $left->id]])
            ->assertSessionHas('status', 'Nothing changed: these headlines were checked already.');
        $this->assertSame(1, ContentLog::count());
    }

    public function test_show_all_never_shows_a_headline_collected_after_the_page_loaded(): void
    {
        $a = $this->makeItem($this->source);
        $page = $this->actingAs($this->editor)->get(route('admin.content.press.index'));
        $page->assertSee('Show all 1 on this page');
        $late = $this->makeItem($this->source);

        // The form of the page holds only the id it drew.
        preg_match_all('/name="items\[\]" value="(\d+)"/', $page->getContent(), $m);
        $this->assertSame([(string) $a->id], $m[1]);
        $this->press('admin.content.press.show-page', null, ['items' => $m[1]]);

        $this->assertSame(PressItem::SHOWN, $a->fresh()->status);
        $this->assertSame(PressItem::WAITING, $late->fresh()->status);
    }

    public function test_show_all_after_another_editor_took_one_down_keeps_it_down(): void
    {
        $a = $this->makeItem($this->source);
        $b = $this->makeItem($this->source);
        $c = $this->makeItem($this->source);
        $ids = [$a->id, $b->id, $c->id];
        // Before the post: another editor leaves b out, shows c and takes it down.
        $other = User::factory()->withRoles(Role::Editor)->create();
        $check = new PressCheck;
        $check->leaveOut($b->id, $other->id);
        $check->show($c->id, $other->id);
        $check->takeDown($c->id, $other->id);
        $cLine = $this->lines();
        $this->assertCount(1, $cLine);

        $this->press('admin.content.press.show-page', null, ['items' => $ids])->assertSessionHas('status', '1 headline shown to members. 2 stayed as they were.');

        $this->assertSame(PressItem::SHOWN, $a->fresh()->status);
        $this->assertSame(PressItem::LEFT_OUT, $b->fresh()->status);
        $this->assertSame(PressItem::LEFT_OUT, $c->fresh()->status);
        $this->assertSame($other->id, $c->fresh()->decided_by);
        $this->assertSame($cLine, $this->lines());
    }

    public function test_show_all_is_safe_to_send_twice(): void
    {
        $a = $this->makeItem($this->source);
        $this->press('admin.content.press.show-page', null, ['items' => [$a->id]]);
        $this->press('admin.content.press.show-page', null, ['items' => [$a->id]])->assertSessionHas('status', 'Nothing changed: these headlines were checked already.');

        $this->assertSame(1, $this->logs(ContentLog::PUBLISHED));
    }

    public function test_show_all_refuses_more_than_50_and_bad_input(): void
    {
        $a = $this->makeItem($this->source);

        foreach ([
            [],
            ['items' => []],
            ['items' => 'abc'],
            ['items' => [$a->id, $a->id]],
            ['items' => [$a->id, 'x']],
            ['items' => [$a->id, 1.5]],
            ['items' => [$a->id, 0]],
            ['items' => [[1]]],
            ['items' => range($a->id, $a->id + 50)],
        ] as $body) {
            $this->press('admin.content.press.show-page', null, $body)->assertRedirect(route('admin.content.press.index'))->assertSessionHas('status', 'Nothing changed.');
        }

        $this->assertSame(PressItem::WAITING, $a->fresh()->status);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_exactly_50_ids_are_accepted(): void
    {
        $items = collect(range(1, 50))->map(fn () => $this->makeItem($this->source));

        $this->press('admin.content.press.show-page', null, ['items' => $items->pluck('id')->all()])->assertSessionHas('status', '50 headlines shown to members.');

        $this->assertSame(50, PressItem::where('status', PressItem::SHOWN)->count());
    }

    public function test_record_line_holds_ids_and_times_only(): void
    {
        $item = $this->makeItem($this->source, ['status' => PressItem::SHOWN, 'title' => 'Secret Title Words (example)']);
        $this->press('admin.content.press.take-down', $item->id);

        $line = $this->lines()[0];
        $this->assertMatchesRegularExpression('/^\d{10} press \d+ \d{10} hidden$/', $line);
        foreach (['Secret', 'Source A', 'example', 'https', (string) $this->editor->email] as $needle) {
            $this->assertStringNotContainsString($needle, $line);
        }
        $this->assertSame(0600, fileperms($this->recordFile()) & 0777);
    }

    public function test_a_failed_record_write_does_not_block_the_take_down(): void
    {
        $file = sys_get_temp_dir().'/ern-not-a-folder-'.bin2hex(random_bytes(4));
        File::put($file, 'x');
        config(['ern.withdrawal_folder' => $file]);
        Log::spy();
        $item = $this->makeItem($this->source, ['status' => PressItem::SHOWN]);

        $this->press('admin.content.press.take-down', $item->id)->assertSessionHas('status', 'Taken down.');

        $this->assertSame(PressItem::LEFT_OUT, $item->fresh()->status);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['error' => WithdrawalRecordException::class]);
        File::delete($file);
    }

    public function test_a_take_down_without_found_at_succeeds_and_writes_no_record_file(): void
    {
        $item = $this->makeItem($this->source, ['status' => PressItem::SHOWN, 'found_at' => null]);

        $this->press('admin.content.press.take-down', $item->id)->assertSessionHas('status', 'Taken down.');

        $this->assertSame(PressItem::LEFT_OUT, $item->fresh()->status);
        $this->assertSame(1, $this->logs(ContentLog::HIDDEN));
        $this->assertFileDoesNotExist($this->recordFile());
    }

    public function test_a_take_down_writes_no_line_when_refused(): void
    {
        $waiting = $this->makeItem($this->source);
        $left = $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT]);

        $this->press('admin.content.press.take-down', $waiting->id);
        $this->press('admin.content.press.take-down', $left->id);
        $this->press('admin.content.press.take-down', 999999);

        $this->assertFileDoesNotExist($this->recordFile());
    }

    public function test_leave_out_and_show_write_no_record_line(): void
    {
        $a = $this->makeItem($this->source);
        $b = $this->makeItem($this->source);
        $this->press('admin.content.press.leave-out', $a->id);
        $this->press('admin.content.press.show', $b->id);
        $this->press('admin.content.press.show-page', null, ['items' => [$a->id]]);

        $this->assertFileDoesNotExist($this->recordFile());
    }

    public function test_link_failing_the_recheck_shows_no_link_and_no_show_button(): void
    {
        $http = $this->makeItem($this->source, ['url' => 'http://'.$this->source->siteHost().'/a', 'title' => 'Http one (example)']);
        $other = $this->makeItem($this->source, ['url' => 'https://elsewhere.example.org/a', 'title' => 'Other host one (example)']);
        $good = $this->makeItem($this->source, ['title' => 'Good one (example)']);

        $html = $this->panel($this->actingAs($this->editor)->get(route('admin.content.press.index'))->assertOk()->getContent());

        $this->assertStringNotContainsString('http://'.$this->source->siteHost(), $html);
        $this->assertStringNotContainsString('elsewhere.example.org', $html);
        $this->assertSame(2, substr_count($html, "The link does not lead to this source's website. Leave it out."));
        $this->assertStringNotContainsString(route('admin.content.press.show', $http->id), $html);
        $this->assertStringNotContainsString(route('admin.content.press.show', $other->id), $html);
        $this->assertStringContainsString(route('admin.content.press.show', $good->id), $html);
        $this->assertStringContainsString(route('admin.content.press.leave-out', $http->id), $html);
        $this->assertStringContainsString('Show all 1 on this page', $html);
        preg_match_all('/name="items\[\]" value="(\d+)"/', $html, $m);
        $this->assertSame([(string) $good->id], $m[1]);
    }

    public function test_the_link_is_checked_again_when_the_source_website_changed(): void
    {
        $item = $this->makeItem($this->source);
        $this->source->forceFill(['site_url' => 'https://new-site.example.org', 'feed_url' => 'https://new-feed.example.org/feed'])->save();

        $html = $this->actingAs($this->editor)->get(route('admin.content.press.index'))->getContent();

        $this->assertStringNotContainsString($item->url, $html);
        $this->assertStringNotContainsString('Show all', $html);
    }

    public function test_show_refuses_a_link_that_fails_the_recheck_but_take_down_works(): void
    {
        $waiting = $this->makeItem($this->source, ['url' => 'https://elsewhere.example.org/a']);
        $left = $this->makeItem($this->source, ['url' => 'http://'.$this->source->siteHost().'/a', 'status' => PressItem::LEFT_OUT]);
        $shown = $this->makeItem($this->source, ['url' => 'https://elsewhere.example.org/b', 'status' => PressItem::SHOWN]);

        $refused = "Nothing changed: the link does not lead to this source's website. Leave it out.";
        $this->press('admin.content.press.show', $waiting->id)->assertSessionHas('status', $refused);
        $this->press('admin.content.press.show', $left->id)->assertSessionHas('status', $refused);
        $this->press('admin.content.press.show-page', null, ['items' => [$waiting->id]])->assertSessionHas('status', 'Nothing changed: these headlines were checked already.');
        $this->assertSame(PressItem::WAITING, $waiting->fresh()->status);
        $this->assertSame(PressItem::LEFT_OUT, $left->fresh()->status);
        $this->assertSame(0, ContentLog::count());

        $this->press('admin.content.press.leave-out', $waiting->id)->assertSessionHas('status', 'Left out.');
        $this->press('admin.content.press.take-down', $shown->id)->assertSessionHas('status', 'Taken down.');
        $this->assertSame(PressItem::LEFT_OUT, $shown->fresh()->status);
        $this->assertCount(1, $this->lines());
    }

    public function test_safe_url_refuses_every_unsafe_shape(): void
    {
        $host = $this->source->siteHost();
        $source = $this->source;
        $safe = fn (string $url) => $this->makeItem($source, ['url' => $url])->safeUrl();

        $this->assertSame('https://'.$host.'/a', $safe('https://'.$host.'/a'));
        $this->assertNotNull($safe('https://www.'.$host.'/a'));
        $this->assertNull($safe('http://'.$host.'/a'));
        $this->assertNull($safe('https://other.example.org/a'));
        $this->assertNull($safe('https://'.$host.'.evil.example.org/a'));
        $this->assertNull($safe('https://user@'.$host.'/a'));
        $this->assertNull($safe('https://'.$host.':8443/a'));
        $this->assertNull($safe('https://127.0.0.1/a'));
        $this->assertNull($safe('javascript:alert(1)'));
        $this->assertNull($safe('//'.$host.'/a'));
        $this->assertNull($safe('https://'.$host.'/a b'));
        $this->assertNull($safe(''));
    }

    public function test_outside_links_have_target_blank_and_noopener_noreferrer(): void
    {
        $item = $this->makeItem($this->source);
        $this->makeItem($this->source, ['status' => PressItem::SHOWN]);

        $html = $this->actingAs($this->editor)->get(route('admin.content.press.index'))->getContent();

        preg_match_all('/<a [^>]*href="(https:\/\/[^"]*)"[^>]*>/', $html, $m);
        $outside = array_filter($m[0], fn (string $tag) => str_contains($tag, 'example.org/articles/'));
        $this->assertCount(2, $outside);
        foreach ($outside as $tag) {
            $this->assertStringContainsString('target="_blank"', $tag);
            $this->assertStringContainsString('rel="noopener noreferrer"', $tag);
        }
        $this->assertStringContainsString('(opens in a new tab)', $html);
        $this->assertStringContainsString($item->url, $html);
    }

    public function test_script_in_title_category_and_source_name_shows_as_text(): void
    {
        $source = $this->makeSource(['name' => '<script>alert("s")</script> Name (example)']);
        $this->makeItem($source, ['title' => '<script>alert("t")</script><b>x</b>', 'category' => '<img src=x onerror=alert(1)>']);
        $this->makeItem($source, ['title' => '"><script>alert("u")</script>', 'status' => PressItem::SHOWN]);

        $html = $this->actingAs($this->editor)->get(route('admin.content.press.index'))->getContent();

        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;t&quot;)&lt;/script&gt;', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;s&quot;)&lt;/script&gt; Name (example)', $html);
    }

    public function test_page_has_no_img_and_no_outside_script(): void
    {
        $this->makeItem($this->source);
        $this->makeItem($this->source, ['status' => PressItem::SHOWN]);
        $this->makeItem($this->source, ['status' => PressItem::LEFT_OUT, 'decided_at' => now()]);

        $page = $this->actingAs($this->editor)->get(route('admin.content.press.index'))->getContent();
        $html = $this->panel($page);

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertStringNotContainsString('style="background', $html);
        $this->assertSame(1, substr_count($page, '<h1'));
        // The only scripts of the page are the site's own file (as on every page).
        preg_match_all('/<script[^>]*\ssrc="([^"]+)"/', $page, $m);
        foreach ($m[1] as $src) {
            $this->assertStringStartsWith(url('/js/'), $src);
        }
    }

    public function test_waiting_paging_50_and_the_count(): void
    {
        for ($i = 1; $i <= 52; $i++) {
            $this->makeItem($this->source, ['title' => sprintf('Number %02d (example)', $i), 'published_at' => now()->subMinutes($i)]);
        }

        $first = $this->actingAs($this->editor)->get(route('admin.content.press.index'));
        $first->assertSee('Waiting for a check (52)')->assertSee('Show all 50 on this page')->assertSee('Number 01 (example)')->assertDontSee('Number 51 (example)');
        $first->assertSee('rel="next"', false);
        $this->assertSame(50, substr_count($first->getContent(), 'name="items[]"'));

        $second = $this->actingAs($this->editor)->get(route('admin.content.press.index', ['page' => 2]));
        $second->assertSee('Number 51 (example)')->assertSee('Number 52 (example)')->assertDontSee('Number 01 (example)')->assertSee('Show all 2 on this page')->assertSee('rel="prev"', false);
    }

    public function test_waiting_is_newest_first_and_shown_is_limited_to_50(): void
    {
        $this->makeItem($this->source, ['title' => 'Older one (example)', 'published_at' => now()->subDays(3)]);
        $this->makeItem($this->source, ['title' => 'Newer one (example)', 'published_at' => now()->subDay()]);
        for ($i = 1; $i <= 51; $i++) {
            $this->makeItem($this->source, ['status' => PressItem::SHOWN, 'title' => sprintf('Shown %02d (example)', $i), 'published_at' => now()->subHours($i)]);
        }

        $html = $this->actingAs($this->editor)->get(route('admin.content.press.index'))->getContent();

        $this->assertLessThan(strpos($html, 'Older one (example)'), strpos($html, 'Newer one (example)'));
        $this->assertStringContainsString('Shown 50 (example)', $html);
        $this->assertStringNotContainsString('Shown 51 (example)', $html);
    }

    public function test_source_filter_and_unknown_or_non_numeric_source_shows_all(): void
    {
        $other = $this->makeSource(['name' => 'Source B (example)']);
        $this->makeItem($this->source, ['title' => 'From A (example)']);
        $this->makeItem($other, ['title' => 'From B (example)']);
        $this->makeItem($other, ['title' => 'Shown from B (example)', 'status' => PressItem::SHOWN]);

        $only = $this->actingAs($this->editor)->get(route('admin.content.press.index', ['source' => $this->source->id]));
        $only->assertSee('From A (example)')->assertDontSee('From B (example)')->assertDontSee('Shown from B (example)')->assertSee('Waiting for a check (1)');
        $only->assertSee('Source B (example)');
        $this->assertStringContainsString('aria-current="page">Source A (example)', $only->getContent());

        foreach (['999999', 'abc', '1abc', '-1', '1.5', '', '1 OR 1=1'] as $value) {
            $html = $this->actingAs($this->editor)->get(route('admin.content.press.index', ['source' => $value]))->assertOk()->getContent();
            $this->assertStringContainsString('From A (example)', $html);
            $this->assertStringContainsString('From B (example)', $html);
            $this->assertStringContainsString('aria-current="page">All sources', $html);
        }
        $this->actingAs($this->editor)->get('/admin/content/press?source[]=1')->assertOk()->assertSee('From B (example)');
    }

    public function test_the_filter_stays_after_a_button(): void
    {
        $item = $this->makeItem($this->source);

        $this->press('admin.content.press.leave-out', $item->id, ['source' => (string) $this->source->id])
            ->assertRedirect(route('admin.content.press.index', ['source' => $this->source->id]));
        $other = $this->makeItem($this->source);
        $this->press('admin.content.press.leave-out', $other->id, ['source' => '999999'])->assertRedirect(route('admin.content.press.index'));
        $third = $this->makeItem($this->source);
        $this->press('admin.content.press.leave-out', $third->id, ['source' => 'abc'])->assertRedirect(route('admin.content.press.index'));
    }

    public function test_the_log_lines_read_on_the_system_tab(): void
    {
        $item = $this->makeItem($this->source);
        $this->press('admin.content.press.show', $item->id);
        $this->press('admin.content.press.take-down', $item->id);
        $other = $this->makeItem($this->source);
        $this->press('admin.content.press.leave-out', $other->id);

        $admin = User::factory()->withRoles(Role::Admin)->create();
        $html = $this->actingAs($admin)->get('/admin/system/logs/content')->assertOk()->getContent();

        $this->assertStringContainsString('Showed press headline '.$item->id.' to members', $html);
        $this->assertStringContainsString('Took down press headline '.$item->id, $html);
        $this->assertStringContainsString('Left out press headline '.$other->id, $html);
    }

    public function test_the_content_tab_and_the_sources_page_link_to_the_check(): void
    {
        $this->actingAs($this->editor)->get(route('admin.tab', 'content'))->assertSee('Check the press headlines')->assertSee(route('admin.content.press.index'), false);
        $this->actingAs($this->editor)->get(route('admin.content.press.sources.index'))->assertSee('Check the press headlines')->assertSee(route('admin.content.press.index'), false);
        $this->actingAs($this->editor)->get(route('admin.content.press.index'))->assertSee('Open the press sources')->assertSee(route('admin.content.press.sources.index'), false)
            ->assertSee('Members see a headline only after you press "Show to members". Check that it is about esports and that the link opens the right article.', false);
    }

    public function test_the_log_page_has_the_lines_of_a_deleted_source_headline(): void
    {
        // The headline vanished with its source: the buttons answer with a sentence.
        $item = $this->makeItem($this->source);
        $this->source->delete();

        $this->press('admin.content.press.show', $item->id)->assertSessionHas('status', 'This headline is not in the list any more.');
    }

    public function test_the_seeder_headlines_show_in_every_state(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->seed(PressSourceSeeder::class);

        $this->assertSame([PressItem::LEFT_OUT => 1, PressItem::SHOWN => 1, PressItem::WAITING => 2], PressItem::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->sortKeys()->all());
        $this->assertSame(0, PressItem::query()->get()->filter(fn ($i) => $i->safeUrl() === null)->count());
    }
}
