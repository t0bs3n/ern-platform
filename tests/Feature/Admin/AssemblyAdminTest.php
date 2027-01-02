<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-07: the General Assemblies in the Assembly tab. */
class AssemblyAdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-09 12:00:00');
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $extra @return array<string, mixed> */
    private function body(array $extra = []): array
    {
        return $extra + [
            'title' => 'General Assembly 2027', 'date' => '2027-03-12', 'time' => '18:00', 'timezone' => 'Europe/Berlin',
            'format' => 'in_person', 'place' => 'Invented hall, Example Street 1', 'agenda' => "Welcome\nReports\nElections",
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function prepare(array $extra = [])
    {
        return $this->actingAs($this->admin)->post('/admin/assembly', $this->body($extra));
    }

    /** @param  array<string, mixed>  $attributes */
    private function assembly(array $attributes = []): Assembly
    {
        $assembly = (new Assembly)->forceFill($attributes + [
            'title' => 'Invented assembly', 'format' => 'in_person', 'starts_at' => '2027-03-12 17:00:00', 'timezone' => 'Europe/Berlin',
            'place' => 'Invented hall', 'agenda' => "One\nTwo", 'status' => Assembly::DRAFT, 'created_by' => $this->admin->id,
        ]);
        $assembly->save();

        return $assembly;
    }

    public function test_the_tab_shows_the_empty_list_and_the_prepare_button(): void
    {
        $this->actingAs($this->admin)->get('/admin/assembly')->assertOk()
            ->assertSee('General Assemblies')
            ->assertSee('No assembly prepared yet.')
            ->assertSee('Prepare an assembly')
            ->assertSee('href="'.url('/admin/assembly/new').'"', false)
            ->assertSee('aria-current="page">Assembly</a>', false);
    }

    public function test_an_admin_prepares_a_draft_stored_in_utc_with_a_log_line_without_a_name(): void
    {
        $this->prepare(['board_message' => 'A word from the board', 'names_statutes' => '1'])->assertRedirect();

        $assembly = Assembly::firstOrFail();
        $this->assertSame('2027-03-12 17:00:00', $assembly->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('Europe/Berlin', $assembly->timezone);
        $this->assertSame(Assembly::DRAFT, $assembly->status);
        $this->assertSame($this->admin->id, $assembly->created_by);
        $this->assertSame("Welcome\nReports\nElections", $assembly->agenda);
        $this->assertTrue($assembly->names_statutes);
        $this->assertFalse($assembly->names_merger);
        $this->assertSame('A word from the board', $assembly->board_message);

        $line = MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_CREATED)->firstOrFail();
        $this->assertSame($this->admin->id, $line->actor_id);
        $this->assertNull($line->member_id);
        $this->assertSame('assembly:'.$assembly->id, $line->detail);
        $this->assertStringNotContainsString('General Assembly 2027', json_encode($line->toArray()));

        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk()->assertSee('Assembly saved.', false)
            ->assertSee('value="2027-03-12"', false)->assertSee('value="18:00"', false);
    }

    public function test_the_list_shows_date_with_zone_format_and_status_words(): void
    {
        $this->assembly(['title' => 'Later one', 'starts_at' => '2027-06-12 17:00:00', 'format' => 'hybrid', 'video_link' => 'https://example.org/v', 'status' => Assembly::OPEN]);
        $this->assembly(['title' => 'Earlier one', 'starts_at' => '2027-03-12 17:00:00', 'status' => Assembly::INVITED]);
        $this->assembly(['title' => 'Oslo one', 'starts_at' => '2027-01-12 17:00:00', 'timezone' => 'Europe/Oslo', 'format' => 'online', 'place' => null, 'video_link' => 'https://example.org/o', 'status' => Assembly::CANCELED]);
        $this->assembly(['title' => 'Old one', 'starts_at' => '2026-12-20 17:00:00', 'status' => Assembly::ENDED]);
        $this->assembly(['title' => 'Draft one', 'starts_at' => '2026-12-10 17:00:00']);

        $this->actingAs($this->admin)->get('/admin/assembly')->assertOk()
            ->assertSeeInOrder(['Later one', '12 June 2027, 19:00 (Berlin time)', 'Hybrid', 'In session', 'Earlier one', '12 March 2027, 18:00 (Berlin time)', 'In person', 'Invited', 'Oslo one', '12 January 2027, 18:00 (Oslo time)', 'Online', 'Canceled', 'Old one', 'Ended', 'Draft one', 'Draft']);
    }

    public function test_an_admin_changes_a_draft(): void
    {
        $assembly = $this->assembly();

        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id, $this->body(['title' => 'Changed', 'format' => 'hybrid', 'video_link' => 'https://example.org/room', 'time' => '19:30', 'names_dissolution' => '1']))
            ->assertRedirect('/admin/assembly/'.$assembly->id)->assertSessionHasNoErrors();

        $assembly->refresh();
        $this->assertSame('Changed', $assembly->title);
        $this->assertSame('hybrid', $assembly->format);
        $this->assertSame('https://example.org/room', $assembly->video_link);
        $this->assertSame('2027-03-12 18:30:00', $assembly->starts_at->format('Y-m-d H:i:s'));
        $this->assertTrue($assembly->names_dissolution);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_CANCELED)->count());
    }

    public function test_an_admin_deletes_a_draft(): void
    {
        $assembly = $this->assembly();

        $this->actingAs($this->admin)->delete('/admin/assembly/'.$assembly->id)->assertRedirect('/admin/assembly');
        $this->assertSame(0, Assembly::count());
        $this->actingAs($this->admin)->get('/admin/assembly')->assertSee('Draft deleted.');
    }

    public function test_an_invited_assembly_cannot_be_deleted(): void
    {
        $assembly = $this->assembly(['status' => Assembly::INVITED]);

        $this->actingAs($this->admin)->delete('/admin/assembly/'.$assembly->id)->assertRedirect('/admin/assembly');
        $this->assertSame(1, Assembly::count());
        $this->actingAs($this->admin)->get('/admin/assembly')->assertSee('Only a draft can be deleted.');
    }

    public function test_place_is_required_for_in_person_and_hybrid(): void
    {
        foreach (['in_person', 'hybrid'] as $format) {
            $this->prepare(['format' => $format, 'place' => '', 'video_link' => 'https://example.org/v'])->assertSessionHasErrors(['place' => 'Enter the place. In-person and hybrid assemblies need one.']);
        }
        $this->prepare(['format' => 'online', 'place' => '', 'video_link' => 'https://example.org/v'])->assertSessionHasNoErrors();
        $this->prepare(['place' => str_repeat('a', 301)])->assertSessionHasErrors(['place' => 'This is too long.']);
        $this->assertSame(1, Assembly::count());
    }

    public function test_video_link_is_required_for_hybrid_and_online(): void
    {
        foreach (['hybrid', 'online'] as $format) {
            $this->prepare(['format' => $format, 'video_link' => ''])->assertSessionHasErrors(['video_link' => 'Enter the video link. Hybrid and online assemblies need one.']);
        }
        $this->prepare(['format' => 'in_person', 'video_link' => ''])->assertSessionHasNoErrors();
        $this->assertSame(1, Assembly::count());
    }

    public function test_a_video_link_that_is_not_https_is_refused(): void
    {
        foreach (['http://example.org/v', 'javascript:alert(1)', 'https://example.org/a b', "https://example.org/a\nb", 'https://example.org/a\\b', 'https://', 'ftp://example.org'] as $link) {
            $this->prepare(['format' => 'online', 'video_link' => $link])->assertSessionHasErrors(['video_link' => 'Enter a video link starting with https://.']);
        }
        $this->prepare(['format' => 'online', 'video_link' => 'https://example.org/'.str_repeat('a', 500)])->assertSessionHasErrors('video_link');
        $this->assertSame(0, Assembly::count());
    }

    public function test_the_unused_place_or_link_is_emptied_on_save(): void
    {
        $this->prepare(['format' => 'in_person', 'video_link' => 'https://old.example.org/meeting'])->assertSessionHasNoErrors();
        $this->assertNull(Assembly::firstOrFail()->video_link);

        $this->prepare(['format' => 'online', 'place' => 'An old hall', 'video_link' => 'https://example.org/new', 'title' => 'Second'])->assertSessionHasNoErrors();
        $online = Assembly::where('title', 'Second')->firstOrFail();
        $this->assertNull($online->place);
        $this->assertSame('https://example.org/new', $online->video_link);

        $hybrid = $this->assembly(['format' => 'hybrid', 'video_link' => 'https://example.org/h']);
        $this->actingAs($this->admin)->put('/admin/assembly/'.$hybrid->id, $this->body(['format' => 'in_person', 'video_link' => 'https://example.org/h']));
        $this->assertNull($hybrid->refresh()->video_link);
    }

    public function test_a_time_zone_not_in_the_list_is_refused(): void
    {
        $this->prepare(['timezone' => 'Mars/Olympus'])->assertSessionHasErrors(['timezone' => 'Choose a time zone from the list.']);
        $this->prepare(['timezone' => ''])->assertSessionHasErrors(['timezone' => 'Choose a time zone from the list.']);
        $this->prepare(['format' => 'cinema'])->assertSessionHasErrors(['format' => 'Choose the format.']);
        $this->assertSame(0, Assembly::count());
    }

    public function test_a_date_in_the_past_is_refused(): void
    {
        $this->prepare(['date' => '2026-12-08'])->assertSessionHasErrors(['date' => 'Choose a date in the future.']);
        // Today, an hour earlier than now in Berlin (13:00 local).
        $this->prepare(['date' => '2026-12-09', 'time' => '12:00'])->assertSessionHasErrors(['date' => 'Choose a date in the future.']);
        $this->prepare(['date' => '2026-12-09', 'time' => '19:00'])->assertSessionHasNoErrors();
        $this->prepare(['date' => 'tomorrow'])->assertSessionHasErrors(['date' => 'Enter a valid date.']);
        $this->prepare(['date' => ''])->assertSessionHasErrors(['date' => 'Enter the date.']);
        $this->prepare(['time' => '6 pm'])->assertSessionHasErrors(['time' => 'Enter the time as hours and minutes, for example 18:00.']);
        $this->assertSame(1, Assembly::count());
    }

    public function test_a_time_that_does_not_exist_is_refused(): void
    {
        $this->prepare(['date' => '2027-03-28', 'time' => '02:30'])->assertSessionHasErrors(['time' => 'This time does not exist in Berlin time: the clocks change that night.']);
        $this->prepare(['date' => '2027-03-28', 'time' => '03:30'])->assertSessionHasNoErrors();
        $this->assertSame(1, Assembly::count());
    }

    public function test_a_time_that_happens_twice_is_refused(): void
    {
        $this->prepare(['date' => '2027-10-31', 'time' => '02:30'])->assertSessionHasErrors(['time' => 'This time happens twice in Berlin time: the clocks change that night.']);
        $this->prepare(['date' => '2027-10-31', 'time' => '01:59'])->assertSessionHasNoErrors();
        $this->prepare(['date' => '2027-10-31', 'time' => '03:00'])->assertSessionHasNoErrors();
        $this->assertSame(2, Assembly::count());
    }

    public function test_a_time_in_new_york_after_the_clock_change_is_stored_in_utc(): void
    {
        // The US clocks changed on 14 March 2027, so New York is on EDT (UTC-4): 18:00 local is 22:00 UTC.
        $this->prepare(['date' => '2027-03-20', 'time' => '18:00', 'timezone' => 'America/New_York'])->assertSessionHasNoErrors();
        $this->assertSame('2027-03-20 22:00:00', Assembly::firstOrFail()->starts_at->format('Y-m-d H:i:s'));
        $this->actingAs($this->admin)->get('/admin/assembly')->assertOk()->assertSee('20 March 2027, 18:00 (New York time)');
    }

    public function test_the_agenda_needs_one_item_and_drops_empty_lines(): void
    {
        $this->prepare(['agenda' => ''])->assertSessionHasErrors(['agenda' => 'Enter at least one agenda item.']);
        $this->prepare(['agenda' => "  \n \r\n"])->assertSessionHasErrors(['agenda' => 'Enter at least one agenda item.']);
        $this->prepare(['agenda' => "  First  \r\n\r\n\n Second\n  "])->assertSessionHasNoErrors();
        $this->assertSame("First\nSecond", Assembly::firstOrFail()->agenda);
    }

    public function test_the_agenda_allows_30_items_and_refuses_31(): void
    {
        $this->prepare(['agenda' => implode("\n", array_map(fn ($i) => 'Item '.$i, range(1, 30)))])->assertSessionHasNoErrors();
        $this->assertCount(30, Assembly::firstOrFail()->agendaItems());
        $this->prepare(['agenda' => implode("\n", array_map(fn ($i) => 'Item '.$i, range(1, 31)))])->assertSessionHasErrors(['agenda' => 'The agenda can have at most 30 items.']);
        $this->assertSame(1, Assembly::count());
    }

    public function test_an_agenda_item_of_301_characters_is_refused(): void
    {
        $this->prepare(['agenda' => "Fine\n".str_repeat('a', 300)])->assertSessionHasNoErrors();
        $this->prepare(['agenda' => "Fine\n".str_repeat('a', 301)])->assertSessionHasErrors(['agenda' => 'Each agenda item can have at most 300 characters.']);
        $this->assertSame(1, Assembly::count());
    }

    public function test_a_forged_list_in_a_field_is_refused_not_an_error(): void
    {
        foreach (['title', 'date', 'time', 'timezone', 'format', 'place', 'agenda'] as $field) {
            $this->actingAs($this->admin)->post('/admin/assembly', [$field => ['a', 'b']] + $this->body())->assertRedirect()->assertSessionHasErrors($field);
        }
        $this->actingAs($this->admin)->post('/admin/assembly', ['format' => 'online', 'video_link' => ['x']] + $this->body())->assertSessionHasErrors('video_link');
        $this->assertSame(0, Assembly::count());

        // Forged board words and boxes are an empty text and an unticked box: saved without them, never an error page.
        $this->actingAs($this->admin)->post('/admin/assembly', ['board_message' => ['x'], 'names_merger' => ['1']] + $this->body())->assertSessionHasNoErrors();
        $assembly = Assembly::firstOrFail();
        $this->assertNull($assembly->board_message);
        $this->assertFalse($assembly->names_merger);

        $draft = $this->assembly(['status' => Assembly::INVITED]);
        $this->actingAs($this->admin)->put('/admin/assembly/'.$draft->id, ['title' => ['a']])->assertSessionHasErrors('title');
    }

    public function test_raw_html_in_title_agenda_and_board_words_is_not_rendered(): void
    {
        $html = '<script>alert(1)</script>';
        $this->prepare(['title' => 'T '.$html, 'agenda' => "A $html\nB <b>bold</b>", 'board_message' => 'Words '.$html, 'place' => 'P '.$html])->assertSessionHasNoErrors();
        $assembly = Assembly::firstOrFail();

        $draft = $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk();
        $draft->assertDontSee($html, false)->assertDontSee('<b>bold</b>', false)->assertSee('&lt;script&gt;', false);
        $this->actingAs($this->admin)->get('/admin/assembly')->assertDontSee($html, false);

        $assembly->forceFill(['status' => Assembly::INVITED])->save();
        $locked = $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk();
        $locked->assertDontSee($html, false)->assertDontSee('<b>bold</b>', false)->assertSee('&lt;b&gt;bold&lt;/b&gt;', false);
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/cancel')->assertOk()->assertDontSee($html, false);
    }

    public function test_the_locked_fields_are_shown_read_only_once_invited(): void
    {
        $assembly = $this->assembly(['status' => Assembly::INVITED, 'format' => 'hybrid', 'video_link' => 'https://example.org/room', 'names_merger' => true, 'agenda' => "Welcome\nVote"]);

        $page = $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk();
        $page->assertSee('The invitation has gone out. To change date, place or agenda, cancel this assembly and invite again.')
            ->assertSee('12 March 2027')->assertSee('18:00 (Berlin time)')->assertSee('Hybrid')->assertSee('Invented hall')
            ->assertSee('https://example.org/room')->assertSee('<ol', false)->assertSee('<li>Welcome</li>', false)
            ->assertSee('a merger or split: yes', false)->assertSee('a change of the statutes: no', false)
            ->assertSee('Cancel the assembly')->assertDontSee('Delete the draft')
            ->assertSee('name="title"', false)->assertSee('name="board_message"', false);
        foreach (['date', 'time', 'timezone', 'format', 'place', 'video_link', 'agenda', 'names_statutes'] as $name) {
            $page->assertDontSee('name="'.$name.'"', false);
        }
    }

    public function test_a_draft_form_posted_after_the_invitation_changes_nothing(): void
    {
        $assembly = $this->assembly(['status' => Assembly::INVITED]);
        $before = $assembly->fresh()->toArray();

        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id, $this->body(['title' => 'Sneaky', 'date' => '2027-04-01']))
            ->assertSessionHasErrors(['assembly' => 'The invitation has gone out. Nothing was saved. To change date, place or agenda, cancel this assembly and invite again.']);
        $this->assertSame($before, $assembly->fresh()->toArray());

        // Even one locked input alone refuses the whole save.
        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id, ['title' => 'Sneaky', 'names_merger' => '1'])->assertSessionHasErrors('assembly');
        $this->assertSame($before, $assembly->fresh()->toArray());
    }

    public function test_title_and_board_words_can_still_be_changed_once_invited(): void
    {
        $assembly = $this->assembly(['status' => Assembly::INVITED]);
        $before = $assembly->fresh();

        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id, ['title' => 'A better title', 'board_message' => 'New words'])
            ->assertRedirect('/admin/assembly/'.$assembly->id)->assertSessionHasNoErrors();

        $after = $assembly->fresh();
        $this->assertSame('A better title', $after->title);
        $this->assertSame('New words', $after->board_message);
        $this->assertEquals($before->starts_at, $after->starts_at);
        $this->assertSame($before->agenda, $after->agenda);
        $this->assertSame(Assembly::INVITED, $after->status);

        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id, ['title' => ''])->assertSessionHasErrors(['title' => 'Enter a title.']);
    }

    public function test_an_invited_assembly_is_canceled_with_a_log_line_and_the_reminder(): void
    {
        $assembly = $this->assembly(['status' => Assembly::INVITED, 'title' => 'Secret title']);

        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/cancel')->assertOk()
            ->assertSee('Cancel Secret title?')->assertSee('Members no longer see it. This cannot be undone.')->assertSee('Back');
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/cancel')->assertRedirect('/admin/assembly/'.$assembly->id);

        $this->assertSame(Assembly::CANCELED, $assembly->fresh()->status);
        $line = MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_CANCELED)->firstOrFail();
        $this->assertSame('assembly:'.$assembly->id, $line->detail);
        $this->assertSame($this->admin->id, $line->actor_id);
        $this->assertStringNotContainsString('Secret title', json_encode($line->toArray()));

        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertOk()
            ->assertSee('Assembly canceled. Tell the members with an e-mail to all members.')
            ->assertSee('This assembly was canceled. It can no longer be changed.')
            ->assertDontSee('cancel this assembly and invite again')
            ->assertDontSee('Save the assembly')->assertDontSee('Cancel the assembly');

        // A second cancel changes nothing and adds no line.
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/cancel')->assertSessionHasErrors('assembly');
        $this->assertSame(1, MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_CANCELED)->count());
    }

    public function test_a_draft_cannot_be_canceled_and_a_canceled_one_cannot_be_changed(): void
    {
        $draft = $this->assembly();
        $this->actingAs($this->admin)->get('/admin/assembly/'.$draft->id.'/cancel')->assertRedirect('/admin/assembly/'.$draft->id);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$draft->id.'/cancel')->assertSessionHasErrors('assembly');
        $this->assertSame(Assembly::DRAFT, $draft->fresh()->status);
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_CANCELED)->count());
        $this->actingAs($this->admin)->get('/admin/assembly/'.$draft->id)->assertDontSee('Cancel the assembly');

        $canceled = $this->assembly(['status' => Assembly::CANCELED]);
        $before = $canceled->fresh()->toArray();
        $this->actingAs($this->admin)->put('/admin/assembly/'.$canceled->id, ['title' => 'Nope'])
            ->assertSessionHasErrors(['assembly' => 'This assembly was canceled. It can no longer be changed.']);
        $this->actingAs($this->admin)->put('/admin/assembly/'.$canceled->id, $this->body())->assertSessionHasErrors('assembly');
        $this->actingAs($this->admin)->delete('/admin/assembly/'.$canceled->id)->assertSessionHasErrors('assembly');
        $this->assertSame($before, $canceled->fresh()->toArray());

        $ended = $this->assembly(['status' => Assembly::OPEN]);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$ended->id.'/cancel')->assertSessionHasErrors('assembly');
        $this->assertSame(Assembly::OPEN, $ended->fresh()->status);
    }

    public function test_the_log_list_describes_the_two_new_lines(): void
    {
        $this->prepare()->assertRedirect();
        $assembly = Assembly::firstOrFail();
        $assembly->forceFill(['status' => Assembly::INVITED])->save();
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/cancel');

        $this->actingAs($this->admin)->get('/admin/system/logs/members')->assertOk()
            ->assertSee('Prepared a General Assembly')->assertSee('Canceled a General Assembly')
            ->assertSee('assembly:'.$assembly->id)->assertDontSee('General Assembly 2027');
        $row = MemberAdminLog::where('action', MemberAdminLog::ASSEMBLY_CREATED)->firstOrFail();
        $this->assertSame('Prepared a General Assembly', LogLines::describe('members', $row));
    }

    public function test_an_unknown_assembly_answers_404(): void
    {
        $this->actingAs($this->admin)->get('/admin/assembly/999999')->assertNotFound();
        $this->actingAs($this->admin)->put('/admin/assembly/999999', $this->body())->assertNotFound();
        $this->actingAs($this->admin)->delete('/admin/assembly/999999')->assertNotFound();
        $this->actingAs($this->admin)->get('/admin/assembly/999999/cancel')->assertNotFound();
        $this->actingAs($this->admin)->post('/admin/assembly/999999/cancel')->assertNotFound();
        $this->actingAs($this->admin)->get('/admin/assembly/abc')->assertNotFound();
    }

    /** R8-42: an unticked box sends nothing, so the form must not tick it again after a mistake in another field. */
    public function test_an_unticked_topic_box_stays_unticked_after_a_refused_save(): void
    {
        $assembly = $this->assembly(['names_statutes' => true]);
        $url = '/admin/assembly/'.$assembly->id;
        $box = '/<input(?=[^>]*type="checkbox")(?=[^>]*name="names_statutes")[^>]*>/';
        $page = $this->actingAs($this->admin)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match($box, $page, $m));
        $this->assertStringContainsString('checked', $m[0]);
        $this->assertStringContainsString('<input type="hidden" name="names_statutes" value="0">', $page);

        $again = $this->actingAs($this->admin)->from($url)->followingRedirects()->put($url, $this->body(['title' => '', 'names_statutes' => '0']))->assertOk()->getContent();
        $this->assertSame(1, preg_match($box, $again, $m));
        $this->assertStringNotContainsString('checked', $m[0]);

        $this->actingAs($this->admin)->put($url, $this->body(['names_statutes' => '0']))->assertSessionHasNoErrors();
        $this->assertFalse((bool) $assembly->fresh()->names_statutes);
    }
}
