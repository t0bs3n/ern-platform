<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Http\Requests\Admin\PressSourceRequest;
use App\Members\AnonymizeMember;
use App\Models\ContentLog;
use App\Models\PressSource;
use App\Models\User;
use App\Press\FeedAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesPressSources;
use Tests\TestCase;

/** R6-02: an editor keeps the list of press sources. Invented sources only (hosts under example.org). */
class PressSourceAdminTest extends TestCase
{
    use MakesPressSources;
    use RefreshDatabase;

    private const LIST = '/admin/content/press/sources';

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 12:00');
        config(['app.url' => 'https://esportsresearch.net']);
        $this->editor = User::factory()->withRoles(Role::Editor)->create();
    }

    /** @return array<string, string> */
    private function payload(array $override = []): array
    {
        return $override + ['name' => 'Press one (example)', 'feed_url' => 'https://press-one.example.org/feed', 'site_url' => 'https://press-one.example.org'];
    }

    private function add(array $override = [])
    {
        return $this->actingAs($this->editor)->post(self::LIST, $this->payload($override));
    }

    public function test_a_valid_source_is_saved_with_normalized_addresses_and_one_log_line(): void
    {
        $this->add(['name' => '  Press one (example) ', 'feed_url' => 'https://Press-One.EXAMPLE.org:443/feed?x=1#top', 'site_url' => 'https://WWW.Press-One.example.org/#start'])
            ->assertRedirect(self::LIST)->assertSessionHas('status', 'Added: Press one (example).');

        $source = PressSource::sole();
        $this->assertSame('Press one (example)', $source->name);
        $this->assertSame('https://press-one.example.org/feed?x=1', $source->feed_url);
        $this->assertSame(hash('sha256', 'https://press-one.example.org/feed?x=1'), $source->feed_hash);
        $this->assertSame('https://www.press-one.example.org/', $source->site_url);
        $this->assertSame(PressSource::ACTIVE, $source->status);
        $this->assertSame($this->editor->id, $source->created_by);
        $this->assertNull($source->etag);
        $this->assertSame(0, $source->failures);

        $line = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_PRESS_SOURCE, ContentLog::CREATED, $this->editor->id, $source->id], [$line->kind, $line->action, $line->actor_id, $line->item_id]);
        $this->assertSame('Added press source '.$source->id, LogLines::describe('content', $line));
        $this->assertStringNotContainsString('example', json_encode($line->toArray()));
    }

    /** @return array<string, array{string, string}> */
    public static function refusedAddresses(): array
    {
        return [
            'http' => ['http://press-one.example.org/feed', FeedAddress::NOT_HTTPS],
            'an IP address' => ['https://127.0.0.1/feed', FeedAddress::IP],
            'localhost' => ['https://localhost/feed', FeedAddress::LOCAL],
            '.internal' => ['https://wiki.internal/feed', FeedAddress::LOCAL],
            'a port' => ['https://press-one.example.org:8443/feed', FeedAddress::PORT],
            'a user name' => ['https://user:pw@press-one.example.org/feed', FeedAddress::USER],
            'our own host' => ['https://esportsresearch.net/feed', FeedAddress::OWN],
            'too long' => ['https://press-one.example.org/'.str_repeat('a', 2030), FeedAddress::TOO_LONG],
        ];
    }

    #[DataProvider('refusedAddresses')]
    public function test_each_refused_address_shows_its_sentence_and_stores_nothing(string $url, string $sentence): void
    {
        foreach (['feed_url', 'site_url'] as $field) {
            $this->actingAs($this->editor)->from(self::LIST.'/new')->post(self::LIST, $this->payload([$field => $url]))
                ->assertRedirect(self::LIST.'/new')->assertSessionHasErrors([$field => $sentence]);
            $this->actingAs($this->editor)->followingRedirects()->from(self::LIST.'/new')->post(self::LIST, $this->payload([$field => $url]))
                ->assertSee('Not saved.');
        }

        $this->assertSame(0, PressSource::count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_missing_or_too_long_name_and_empty_addresses_are_refused_with_plain_sentences(): void
    {
        $this->add(['name' => '', 'feed_url' => '', 'site_url' => ''])->assertSessionHasErrors([
            'name' => 'Enter the name of the source.',
            'feed_url' => 'Enter the web address of the feed.',
            'site_url' => "Enter the address of the source's website.",
        ]);
        $this->add(['name' => str_repeat('n', 81)])->assertSessionHasErrors(['name' => 'The name is too long. Use at most 80 characters.']);
        $this->add(['name' => str_repeat('n', 80)])->assertSessionHasNoErrors();
    }

    public function test_the_same_feed_twice_is_refused_also_with_other_case_and_the_usual_port(): void
    {
        $this->add()->assertSessionHasNoErrors();

        foreach (['https://press-one.example.org/feed', 'https://PRESS-ONE.example.org:443/feed#x', 'HTTPS://Press-One.Example.Org/feed'] as $same) {
            $this->add(['name' => 'Again (example)', 'feed_url' => $same])->assertSessionHasErrors(['feed_url' => PressSourceRequest::ALREADY_LISTED]);
        }
        // A bare host and the host with a slash are one feed.
        $this->add(['name' => 'Bare (example)', 'feed_url' => 'https://bare.example.org'])->assertSessionHasNoErrors();
        foreach (['https://bare.example.org/', 'https://BARE.example.org:443', 'https://bare.example.org#x'] as $same) {
            $this->add(['name' => 'Bare again (example)', 'feed_url' => $same])->assertSessionHasErrors(['feed_url' => PressSourceRequest::ALREADY_LISTED]);
        }
        $this->assertSame(hash('sha256', 'https://bare.example.org/'), PressSource::where('name', 'Bare (example)')->value('feed_hash'));
        PressSource::where('name', 'Bare (example)')->delete();
        $this->add(['name' => 'Another path (example)', 'feed_url' => 'https://press-one.example.org/other-feed'])->assertSessionHasNoErrors();
        // Two sections of one site are fine.
        $this->assertSame(2, PressSource::count());
    }

    public function test_the_eleventh_source_is_refused(): void
    {
        for ($i = 1; $i <= PressSource::MAX; $i++) {
            $this->makeSource();
        }
        $logs = ContentLog::count();

        $this->add(['feed_url' => 'https://press-eleven.example.org/feed'])
            ->assertSessionHasErrors(['source' => 'There are 10 sources already. Remove one first.']);

        $this->assertSame(PressSource::MAX, PressSource::count());
        $this->assertSame($logs, ContentLog::count());
        $this->actingAs($this->editor)->followingRedirects()->from(self::LIST.'/new')->post(self::LIST, $this->payload(['feed_url' => 'https://press-eleven.example.org/feed']))
            ->assertSee('There are 10 sources already. Remove one first.');
    }

    public function test_the_add_button_gives_way_to_the_sentence_at_ten(): void
    {
        for ($i = 1; $i < PressSource::MAX; $i++) {
            $this->makeSource();
        }
        $this->actingAs($this->editor)->get(self::LIST)->assertOk()->assertSee('Add a source')->assertDontSee('There are 10 sources already.');
        $this->actingAs($this->editor)->get('/admin/content')->assertSee(route('admin.content.press.sources.create'), false);

        $this->makeSource();

        $this->actingAs($this->editor)->get(self::LIST)->assertOk()->assertDontSee('Add a source')->assertSee('There are 10 sources already. Remove one first.');
        $this->actingAs($this->editor)->get('/admin/content')->assertDontSee(route('admin.content.press.sources.create'), false);
    }

    public function test_editing_saves_and_logs_edited(): void
    {
        $source = $this->makeSource(['created_by' => $this->editor->id]);
        $other = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($other)->put(self::LIST.'/'.$source->id, $this->payload(['name' => 'Renamed (example)', 'site_url' => 'https://other.example.org']))
            ->assertRedirect(self::LIST)->assertSessionHas('status', 'Saved: Renamed (example).');

        $source->refresh();
        $this->assertSame('Renamed (example)', $source->name);
        $this->assertSame('https://other.example.org/', $source->site_url);
        $this->assertSame($this->editor->id, $source->created_by);
        $line = ContentLog::sole();
        $this->assertSame([ContentLog::EDITED, $other->id, $source->id], [$line->action, $line->actor_id, $line->item_id]);
        $this->assertSame('Edited press source '.$source->id, LogLines::describe('content', $line));
    }

    public function test_saving_the_same_feed_again_keeps_the_fetch_state(): void
    {
        $source = $this->makeSource(['feed_url' => 'https://press-one.example.org/feed', 'etag' => '"abc"', 'last_modified' => 'Sat, 19 Dec 2026 06:00:00 GMT', 'last_problem' => 'timeout', 'failures' => 2]);

        $this->actingAs($this->editor)->put(self::LIST.'/'.$source->id, $this->payload(['name' => 'Only the name (example)', 'feed_url' => 'https://PRESS-ONE.example.org:443/feed']))
            ->assertSessionHasNoErrors();

        $source->refresh();
        $this->assertSame('Only the name (example)', $source->name);
        $this->assertSame(['"abc"', 'timeout', 2], [$source->etag, $source->last_problem, $source->failures]);
    }

    public function test_changing_the_feed_address_clears_etag_last_modified_problem_and_failures(): void
    {
        $success = now()->subDay();
        $source = $this->makeSource(['feed_url' => 'https://press-one.example.org/feed', 'etag' => '"abc"', 'last_modified' => 'Sat, 19 Dec 2026 06:00:00 GMT', 'last_problem' => 'timeout', 'failures' => 2, 'last_success_at' => $success]);

        $this->actingAs($this->editor)->put(self::LIST.'/'.$source->id, $this->payload(['feed_url' => 'https://press-one.example.org/new-feed']))->assertSessionHasNoErrors();

        $source->refresh();
        $this->assertSame('https://press-one.example.org/new-feed', $source->feed_url);
        $this->assertSame(PressSource::hashOf('https://press-one.example.org/new-feed'), $source->feed_hash);
        $this->assertSame([null, null, null, 0], [$source->etag, $source->last_modified, $source->last_problem, $source->failures]);
    }

    public function test_a_feed_that_another_source_has_cannot_be_taken_over_by_an_edit(): void
    {
        $this->makeSource(['feed_url' => 'https://press-one.example.org/feed']);
        $second = $this->makeSource();

        $this->actingAs($this->editor)->put(self::LIST.'/'.$second->id, $this->payload())->assertSessionHasErrors(['feed_url' => PressSourceRequest::ALREADY_LISTED]);

        $this->assertNotSame('https://press-one.example.org/feed', $second->fresh()->feed_url);
    }

    public function test_pause_and_resume_change_the_status_and_log_edited(): void
    {
        $source = $this->makeSource(['name' => 'Press (example)']);

        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/pause')->assertRedirect(self::LIST)
            ->assertSessionHas('status', 'Paused: Press (example). Its feed is not read until you resume it.');
        $this->assertTrue($source->fresh()->isPaused());

        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/resume')->assertRedirect(self::LIST)
            ->assertSessionHas('status', 'Resumed: Press (example).');
        $this->assertFalse($source->fresh()->isPaused());

        $this->assertSame([ContentLog::EDITED, ContentLog::EDITED], ContentLog::orderBy('id')->pluck('action')->all());
    }

    public function test_a_second_pause_or_resume_changes_nothing_and_writes_no_line(): void
    {
        $source = $this->makeSource();

        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/resume')->assertRedirect(self::LIST);
        $this->assertSame(0, ContentLog::count());

        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/pause');
        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/pause')->assertRedirect(self::LIST)->assertSessionMissing('status');

        $this->assertSame(1, ContentLog::count());
        $this->assertTrue($source->fresh()->isPaused());
    }

    public function test_the_delete_page_names_the_source_and_changes_nothing(): void
    {
        $source = $this->makeSource(['name' => 'Press (example)']);

        $this->actingAs($this->editor)->get(self::LIST.'/'.$source->id.'/delete')->assertOk()
            ->assertSee('Remove Press (example)? Its headlines leave the member area too. This cannot be undone.')
            ->assertSee('Remove the source')->assertSee('Cancel');

        $this->assertSame(1, PressSource::count());
        $this->assertSame(0, ContentLog::count());
    }

    public function test_remove_deletes_the_row_and_logs_deleted_with_the_id_only(): void
    {
        $source = $this->makeSource(['name' => 'Press (example)']);

        $this->actingAs($this->editor)->delete(self::LIST.'/'.$source->id)->assertRedirect(self::LIST)->assertSessionHas('status', 'Removed: Press (example).');

        $this->assertSame(0, PressSource::count());
        $line = ContentLog::sole();
        $this->assertSame([ContentLog::KIND_PRESS_SOURCE, ContentLog::DELETED, $source->id], [$line->kind, $line->action, $line->item_id]);
        $this->assertSame('Removed press source '.$source->id, LogLines::describe('content', $line));
    }

    public function test_removing_a_removed_source_answers_404(): void
    {
        $source = $this->makeSource();
        $this->actingAs($this->editor)->delete(self::LIST.'/'.$source->id);

        $this->actingAs($this->editor)->delete(self::LIST.'/'.$source->id)->assertNotFound();
        $this->actingAs($this->editor)->get(self::LIST.'/'.$source->id.'/delete')->assertNotFound();
        $this->assertSame(1, ContentLog::count());
    }

    public function test_a_name_with_script_shows_as_text(): void
    {
        $name = '<script>alert(1)</script> (example)';
        $source = $this->makeSource(['name' => $name]);
        $escaped = e($name);

        foreach ([self::LIST, self::LIST.'/'.$source->id, self::LIST.'/'.$source->id.'/delete', '/admin/content'] as $address) {
            $this->actingAs($this->editor)->get($address)->assertOk()->assertSee($escaped, false)->assertDontSee($name, false);
        }
        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/pause')->assertSessionHas('status', 'Paused: '.$name.'. Its feed is not read until you resume it.');
        $this->actingAs($this->editor)->followingRedirects()->post(self::LIST.'/'.$source->id.'/resume')->assertSee('Resumed: '.$escaped, false)->assertDontSee($name, false);
    }

    public function test_the_list_shows_last_collected_not_collected_paused_and_the_problem_sentence(): void
    {
        $this->makeSource(['name' => 'Never (example)', 'feed_url' => 'https://never.example.org/feed']);
        $this->makeSource(['name' => 'Fine (example)', 'feed_url' => 'https://fine.example.org/feed', 'last_success_at' => '2026-12-18 06:00:00']);
        $this->makeSource(['name' => 'Stopped (example)', 'feed_url' => 'https://stopped.example.org/feed', 'status' => PressSource::PAUSED, 'last_problem' => 'answer-503']);
        $this->makeSource(['name' => 'Odd (example)', 'feed_url' => 'https://odd.example.org/feed', 'last_problem' => 'something-new']);

        $page = $this->actingAs($this->editor)->get(self::LIST)->assertOk();

        $page->assertSeeInOrder(['Fine (example)', 'fine.example.org', 'collected every day', 'Last collected 18 December 2026']);
        $page->assertSeeInOrder(['Never (example)', 'never.example.org', 'Not collected yet']);
        $page->assertSeeInOrder(['Stopped (example)', 'stopped.example.org', 'Paused', 'The feed answered with an error (503).', 'Resume']);
        $page->assertSee('The last collection did not work.');
        $page->assertSee('The platform reads the public feed of each active source once a day. Headlines may link only to these sites.');
    }

    /** @return array<string, array{?string, ?string}> */
    public static function problems(): array
    {
        return [
            'none' => [null, null],
            'timeout' => ['timeout', 'The feed could not be reached in time.'],
            'too large' => ['too-large', 'The feed is larger than 2 MB.'],
            'moved' => ['moved', 'The feed has moved. Check its address.'],
            'answer' => ['answer-404', 'The feed answered with an error (404).'],
            'answer with a long code' => ['answer-4040', 'The last collection did not work.'],
            'not a feed' => ['not-a-feed', 'This is not an RSS or Atom feed.'],
            'refused' => ['address-refused', 'This address is not allowed.'],
            'no items' => ['no-items', 'The feed had no headlines.'],
            'unknown' => ['whatever', 'The last collection did not work.'],
        ];
    }

    #[DataProvider('problems')]
    public function test_a_problem_word_has_one_plain_sentence(?string $problem, ?string $sentence): void
    {
        $this->assertSame($sentence, (new PressSource)->forceFill(['last_problem' => $problem])->problemSentence());
    }

    public function test_saving_makes_no_request_to_the_outside(): void
    {
        // No fake: a stray request would throw (preventStrayRequests), and nothing may be recorded as sent.
        Http::preventStrayRequests();

        $this->add()->assertSessionHasNoErrors();
        $source = PressSource::sole();
        $this->actingAs($this->editor)->put(self::LIST.'/'.$source->id, $this->payload(['feed_url' => 'https://press-one.example.org/other']));
        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/pause');
        $this->actingAs($this->editor)->post(self::LIST.'/'.$source->id.'/resume');
        $this->actingAs($this->editor)->get(self::LIST.'/'.$source->id.'/delete');
        $this->actingAs($this->editor)->delete(self::LIST.'/'.$source->id);

        Http::assertNothingSent();
        $this->assertSame(0, PressSource::count());
        $this->assertSame(5, ContentLog::count());
    }

    public function test_the_content_tab_shows_the_press_sources_card(): void
    {
        $this->actingAs($this->editor)->get('/admin/content')->assertOk()
            ->assertSee('Press sources')->assertSee('No sources yet.')->assertSee('Open the press sources')->assertSee('Add a source');

        $this->makeSource(['name' => 'Active (example)']);
        $this->makeSource(['name' => 'Paused (example)', 'status' => PressSource::PAUSED]);

        $this->actingAs($this->editor)->get('/admin/content')->assertOk()
            ->assertSeeInOrder(['Active (example)', 'collected every day', 'Paused (example)', 'Paused'])
            ->assertSee(route('admin.content.press.sources.index'), false)
            ->assertDontSee('No sources yet.');
    }

    public function test_the_log_line_reads_added_press_source_n_on_the_system_tab(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->add();
        $source = PressSource::sole();

        $this->actingAs($admin)->get('/admin/system/logs/content')->assertOk()->assertSee('Added press source '.$source->id);
    }

    public function test_ending_a_membership_keeps_created_by(): void
    {
        $source = $this->makeSource(['created_by' => $this->editor->id]);

        app(AnonymizeMember::class)($this->editor, now());

        $this->assertSame('keep', AnonymizeMember::REFERENCES['press_sources.created_by']);
        $this->assertSame($this->editor->id, $source->fresh()->created_by);
    }

    public function test_removing_the_editor_account_row_leaves_the_source_with_an_empty_creator(): void
    {
        $source = $this->makeSource(['created_by' => $this->editor->id]);

        $this->editor->delete();

        $this->assertNull($source->fresh()->created_by);
    }

    public function test_nothing_is_fillable(): void
    {
        $this->assertTrue((new PressSource)->isGuarded('name'));
        $this->assertTrue((new PressSource)->isGuarded('feed_hash'));
    }

    public function test_every_page_has_exactly_one_h1(): void
    {
        $source = $this->makeSource();

        foreach ([self::LIST, self::LIST.'/new', self::LIST.'/'.$source->id, self::LIST.'/'.$source->id.'/delete', '/admin/content'] as $address) {
            $html = $this->actingAs($this->editor)->get($address)->assertOk()->getContent();
            $this->assertSame(1, preg_match_all('/<h1[\s>]/', $html), $address);
        }
    }
}
