<?php

namespace Tests\Feature\About;

use App\Enums\Role;
use App\Members\ProfilePhoto;
use App\Models\ContentLog;
use App\Models\Page;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R8-19: board terms and former board members on About Us. Invented people only. */
class BoardTermsTest extends TestCase
{
    use RefreshDatabase;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'UTC'));
        $this->editor = User::factory()->withRoles(Role::Editor)->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function entry(string $name, ?string $from, ?string $until, string $group = 'board', array $more = []): TeamMember
    {
        return TeamMember::create($more + [
            'group' => $group, 'name' => $name, 'role_title' => 'Board Member', 'affiliation' => 'Example Institute (example)',
            'term_from' => $from, 'term_until' => $until,
        ]);
    }

    private function block(string $body): void
    {
        Page::query()->where('slug', 'about-former-board')->delete();
        (new Page(['title' => 'Former ERN Board Members', 'body' => $body]))->forceFill(['slug' => 'about-former-board'])->save();
    }

    /** The text of a section of About Us, by its id. */
    private function section(string $id): string
    {
        $html = $this->get('/about')->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<section id="sec-'.$id.'".*?</section>#s', $html, $m));

        return $m[0];
    }

    public function test_migration_adds_both_columns_and_rolls_back(): void
    {
        $this->assertTrue(Schema::hasColumns('team_members', ['term_from', 'term_until']));
        $this->assertNull($this->entry('Ana Example', null, null)->fresh()->term_until);

        // The migration file itself, so a newer migration does not change what this test undoes.
        $migration = require base_path('database/migrations/2026_12_30_100000_add_terms_to_team_members.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('team_members', 'term_from'));
        $this->assertFalse(Schema::hasColumn('team_members', 'term_until'));
        $migration->up();
        $this->assertTrue(Schema::hasColumns('team_members', ['term_from', 'term_until']));
    }

    public function test_current_and_former_split_by_date_with_a_fake_clock(): void
    {
        $this->entry('Yesterday Yuki', '2024-01-01', '2026-06-14');
        $this->entry('Today Tomas', '2024-01-01', '2026-06-15');
        $this->entry('Open Olga', null, null);
        $this->entry('Future Femi', '2026-07-01', '2026-12-31');

        $board = $this->section('board');
        $this->assertStringContainsString('Today Tomas', $board);
        $this->assertStringContainsString('Open Olga', $board);
        $this->assertStringContainsString('Future Femi', $board);
        $this->assertStringNotContainsString('Yesterday Yuki', $board);
        $this->assertStringContainsString('Yesterday Yuki, Board member 2024 to 2026', $this->section('history'));
        $this->assertStringNotContainsString('Today Tomas', $this->section('history'));

        Carbon::setTestNow(Carbon::parse('2026-06-16 10:00:00', 'UTC'));
        $this->assertStringNotContainsString('Today Tomas', $this->section('board'));
        $this->assertStringContainsString('Today Tomas, Board member 2024 to 2026', $this->section('history'));
    }

    public function test_the_split_uses_berlin_date_not_utc(): void
    {
        $this->entry('Silvester Sam', '2024-01-01', '2026-12-31');

        // 23:30 UTC on 31 December is 00:30 on 1 January in Berlin: the term has ended.
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
        $this->assertSame('2027-01-01', TeamMember::today());
        $this->assertStringNotContainsString('Silvester Sam', $this->section('board'));
        $this->assertStringContainsString('Silvester Sam, Board member 2024 to 2026', $this->section('history'));

        // 22:30 UTC on 31 December is 23:30 in Berlin: still the last day in office.
        Carbon::setTestNow(Carbon::parse('2026-12-31 22:30:00', 'UTC'));
        $this->assertSame('2026-12-31', TeamMember::today());
        $this->assertStringContainsString('Silvester Sam', $this->section('board'));
    }

    public function test_former_years_two_years(): void
    {
        $this->entry('Two Years Tia', '2024-03-01', '2026-02-01');
        $this->assertStringContainsString('Two Years Tia, Board member 2024 to 2026', $this->section('history'));
    }

    public function test_former_years_one_year(): void
    {
        $this->entry('One Year Uma', '2025-01-01', '2025-11-30');
        $history = $this->section('history');
        $this->assertStringContainsString('One Year Uma, Board member 2025<', $history);
        $this->assertStringNotContainsString('2025 to 2025', $history);
    }

    public function test_former_years_without_start(): void
    {
        $this->entry('No Start Nia', null, '2026-01-31');
        $this->assertStringContainsString('No Start Nia, Board member until 2026', $this->section('history'));
    }

    public function test_former_newest_end_first(): void
    {
        $this->entry('Older Oskar', '2020-01-01', '2022-12-31');
        $this->entry('Newest Nora', '2024-01-01', '2026-01-31');
        $this->entry('Middle Mira', '2022-01-01', '2024-12-31');

        $history = $this->section('history');
        $this->assertLessThan(strpos($history, 'Middle Mira'), strpos($history, 'Newest Nora'));
        $this->assertLessThan(strpos($history, 'Older Oskar'), strpos($history, 'Middle Mira'));
    }

    public function test_former_line_has_no_institution_photo_or_link(): void
    {
        $member = User::factory()->ordinary()->create([
            'first_name' => 'Rafael', 'last_name' => 'Monteiro', 'slug' => 'rafael-monteiro',
            'institution' => 'Porto Games Lab (example)', 'listed_in_directory' => true,
        ]);
        $this->entry('Typed Copy', '2024-01-01', '2026-01-31', 'board', ['affiliation' => 'Typed Institute (example)'])
            ->forceFill(['user_id' => $member->id])->save();
        // A stored photo with the switch on: the former line must still show no picture.
        app(ProfilePhoto::class)->save($member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $member->forceFill(['show_photo_on_about' => true])->save();
        $viewer = User::factory()->create();

        $html = $this->actingAs($viewer)->get('/about')->assertOk()->getContent();
        preg_match('#<section id="sec-history".*?</section>#s', $html, $m);
        $this->assertStringContainsString('Rafael Monteiro, Board member 2024 to 2026', $m[0]);
        $this->assertStringNotContainsString('Porto Games Lab', $m[0]);
        $this->assertStringNotContainsString('Typed Institute', $m[0]);
        $this->assertStringNotContainsString('<img', $m[0]);
        $this->assertStringNotContainsString('<a ', $m[0]);
        $this->assertStringNotContainsString('Porto Games Lab', $html);
    }

    public function test_old_text_block_still_shows_below_the_list(): void
    {
        $this->block('Names from before the platform: Old Example Person.');
        $this->entry('Listed Lena', '2024-01-01', '2026-01-31');

        $history = $this->section('history');
        $this->assertStringContainsString('Old Example Person', $history);
        $this->assertLessThan(strpos($history, 'Old Example Person'), strpos($history, 'Listed Lena'));
    }

    public function test_heading_shows_with_only_the_block_or_only_the_list(): void
    {
        $this->assertStringNotContainsString('Former ERN Board Members', $this->section('history'));

        $this->entry('Listed Lena', null, '2026-01-31');
        $this->assertStringContainsString('Former ERN Board Members', $this->section('history'));

        TeamMember::query()->delete();
        $this->block('Only the block.');
        $history = $this->section('history');
        $this->assertStringContainsString('Former ERN Board Members', $history);
        $this->assertStringContainsString('Only the block.', $history);
    }

    public function test_volunteer_terms_do_not_move_volunteers(): void
    {
        $this->entry('Volunteer Vera', '2020-01-01', '2021-01-01', 'governance');

        $this->assertStringContainsString('Volunteer Vera', $this->section('governance'));
        $history = $this->section('history');
        $this->assertStringNotContainsString('Volunteer Vera', $history);
        $this->assertStringNotContainsString('Former ERN Board Members', $history);
    }

    public function test_ended_board_term_photo_answers_404(): void
    {
        $member = User::factory()->ordinary()->create(['first_name' => 'Pia', 'last_name' => 'Example']);
        app(ProfilePhoto::class)->save($member, TestImages::upload(TestImages::jpegBytes(TestImages::draw(300, 300))));
        $member->forceFill(['show_photo_on_about' => true])->save();
        $entry = $this->entry('Pia Example', '2024-01-01', '2026-06-15');
        $entry->forceFill(['user_id' => $member->id])->save();

        $this->get('/about/people/'.$entry->id.'/photo')->assertOk();

        Carbon::setTestNow(Carbon::parse('2026-06-16 10:00:00', 'UTC'));
        $this->get('/about/people/'.$entry->id.'/photo')->assertNotFound();
    }

    public function test_editor_saves_and_clears_terms_with_content_log_line(): void
    {
        $this->actingAs($this->editor)->post('/admin/content/people', [
            'group' => 'board', 'name' => 'New Nils', 'role_title' => 'Board Member', 'term_from' => '2024-05-01', 'term_until' => '2026-04-30',
        ])->assertRedirect();
        $entry = TeamMember::where('name', 'New Nils')->firstOrFail();
        $this->assertSame('2024-05-01', $entry->term_from->toDateString());
        $this->assertSame('2026-04-30', $entry->term_until->toDateString());

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'name' => 'New Nils', 'role_title' => 'Board Member', 'term_from' => '2024-05-01', 'term_until' => '',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $fresh = $entry->fresh();
        $this->assertSame('2024-05-01', $fresh->term_from->toDateString());
        $this->assertNull($fresh->term_until);
        $this->assertSame(1, ContentLog::where('action', 'edited')->where('actor_id', $this->editor->id)->count());
    }

    public function test_the_form_shows_both_fields_and_the_help_line(): void
    {
        $entry = $this->entry('Form Fred', '2024-05-01', '2026-04-30');

        $this->actingAs($this->editor)->get('/admin/content/people/'.$entry->id)->assertOk()
            ->assertSee('Term from')->assertSee('Term until')->assertSee('Leave empty while the term runs.')
            ->assertSee('value="2024-05-01"', false)->assertSee('value="2026-04-30"', false);
        $this->actingAs($this->editor)->get('/admin/content/people/new')->assertOk()->assertSee('Term from');
    }

    public function test_term_until_before_term_from_is_refused(): void
    {
        $entry = $this->entry('Refused Rik', '2024-05-01', null);

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'name' => 'Refused Rik', 'role_title' => 'Board Member', 'term_from' => '2024-05-01', 'term_until' => '2024-04-30',
        ])->assertSessionHasErrors(['term_until' => 'The term cannot end before it starts.']);
        $this->assertNull($entry->fresh()->term_until);

        // The same day is allowed.
        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'name' => 'Refused Rik', 'role_title' => 'Board Member', 'term_from' => '2024-05-01', 'term_until' => '2024-05-01',
        ])->assertSessionHasNoErrors();
    }

    public function test_invalid_and_out_of_range_dates_are_refused(): void
    {
        $entry = $this->entry('Range Rosa', null, null);
        foreach (['not a date', '2026-02-31', '31.12.2026', '1999-12-31', '2101-01-01', ['2026-01-01']] as $bad) {
            foreach (['term_from', 'term_until'] as $field) {
                $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
                    'group' => 'board', 'name' => 'Range Rosa', 'role_title' => 'Board Member', $field => $bad,
                ])->assertSessionHasErrors($field);
            }
        }
        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'name' => 'Range Rosa', 'role_title' => 'Board Member', 'term_from' => 'x',
        ])->assertSessionHasErrors(['term_from' => 'Enter a valid date.']);
        $fresh = $entry->fresh();
        $this->assertNull($fresh->term_from);
        $this->assertNull($fresh->term_until);

        foreach (['2000-01-01', '2100-12-31'] as $good) {
            $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
                'group' => 'board', 'name' => 'Range Rosa', 'role_title' => 'Board Member', 'term_from' => $good,
            ])->assertSessionHasNoErrors();
        }
    }

    public function test_terms_can_be_set_on_a_linked_entry(): void
    {
        $member = User::factory()->ordinary()->create(['first_name' => 'Rafael', 'last_name' => 'Monteiro']);
        $entry = $this->entry('Rafael Monteiro', null, null);
        $entry->forceFill(['user_id' => $member->id, 'affiliation' => null])->save();

        $this->actingAs($this->editor)->put('/admin/content/people/'.$entry->id, [
            'group' => 'board', 'role_title' => 'Board Member', 'term_from' => '2024-01-01', 'term_until' => '2026-01-31',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $fresh = $entry->fresh();
        $this->assertSame($member->id, $fresh->user_id);
        $this->assertSame('2026-01-31', $fresh->term_until->toDateString());
    }

    public function test_admin_list_tags_former_entries(): void
    {
        $this->entry('Gone Gabi', '2020-01-01', '2022-01-01');
        $this->entry('Here Hana', null, null);

        $html = $this->actingAs($this->editor)->get('/admin/content')->assertOk()->assertSee('Gone Gabi')->assertSee('Here Hana')->getContent();
        $this->assertSame(1, substr_count($html, '>Former<'));
    }

    public function test_about_answers_200_with_one_h1(): void
    {
        $this->entry('Gone Gabi', '2020-01-01', '2022-01-01');
        $this->entry('Here Hana', null, null);

        $this->assertSame(1, substr_count($this->get('/about')->assertOk()->getContent(), '<h1'));
    }

    public function test_names_are_escaped(): void
    {
        $this->entry('<b>Bold</b> Bea', '2020-01-01', '2022-01-01');

        $this->get('/about')->assertDontSee('<b>Bold</b>', false)->assertSee('&lt;b&gt;Bold&lt;/b&gt; Bea, Board member 2020 to 2022', false);
    }
}
