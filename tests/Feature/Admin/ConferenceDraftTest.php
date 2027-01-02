<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-01: a conference is added as a draft, nobody else sees it, and the conference team publishes it. */
class ConferenceDraftTest extends TestCase
{
    use RefreshDatabase;

    private Conference $draft;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->seed(ContentSeeder::class);
        // Earlier than ERNC27, so that it would be the featured conference if it were public.
        $this->draft = new Conference;
        $this->draft->forceFill([
            'slug' => 'ernc28', 'name' => 'ERNC28', 'theme' => 'An invented theme', 'place' => 'An invented hall (example)', 'mode' => 'In person',
            'start_date' => '2027-06-01', 'end_date' => '2027-06-03', 'status' => Conference::DRAFT,
            'key_dates' => [['label' => 'Invented deadline', 'date' => '2027-02-01']],
        ])->save();
    }

    /** @return array<string, string> */
    private function payload(array $override = []): array
    {
        return $override + [
            'name' => 'ERNC29', 'theme' => 'Another invented theme', 'place' => 'Another invented hall (example)', 'mode' => 'Hybrid',
            'start_date' => '2028-11-10', 'end_date' => '2028-11-12', 'timezone' => 'Europe/Oslo', 'time_label' => 'Oslo time',
        ];
    }

    private function team(): User
    {
        return User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    // Creating a draft.

    public function test_the_team_creates_a_draft_and_it_is_logged(): void
    {
        $team = $this->team();

        $this->actingAs($team)->get('/admin/conference/new')->assertOk()
            ->assertSee('New conference')
            ->assertSee('Short name')
            ->assertSee('Time zone name shown')
            ->assertSee('For example Raleigh time')
            ->assertSee('The conference starts as a draft. Call for Abstracts, submission form, program and sponsors are added step by step and published when ready.')
            ->assertSee('Create as a draft');

        $this->actingAs($team)->post('/admin/conference', $this->payload(['name' => 'ERNC29']))
            ->assertSessionHasNoErrors()->assertRedirect('/admin/conference/ernc29');

        $conference = Conference::where('slug', 'ernc29')->firstOrFail();
        $this->assertSame(['ERNC29', Conference::DRAFT, 'Europe/Oslo', 'Oslo time', 'Hybrid'], [$conference->name, $conference->status, $conference->timezone, $conference->time_label, $conference->mode]);
        $this->assertSame('10 to 12 November 2028', $conference->datesText());

        $line = ContentLog::where('item_id', $conference->id)->sole();
        $this->assertSame(['conference', 'created', $team->id], [$line->kind, $line->action, $line->actor_id]);
        $this->assertSame('Created conference '.$conference->id, LogLines::describe('content', $line));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function refusedForms(): array
    {
        return [
            'no short name' => [['name' => ''], 'name'],
            'no place' => [['place' => ''], 'place'],
            'no first day' => [['start_date' => ''], 'start_date'],
            'no last day' => [['end_date' => ''], 'end_date'],
            'last day before first day' => [['end_date' => '2028-11-01'], 'end_date'],
            'not a date' => [['start_date' => 'soon'], 'start_date'],
            'name with a space' => [['name' => 'ERNC 29'], 'name'],
            'name with a dash' => [['name' => 'ernc-29'], 'name'],
            'name too long' => [['name' => str_repeat('a', 41)], 'name'],
            'reserved: submit' => [['name' => 'submit'], 'name'],
            'reserved: new' => [['name' => 'NEW'], 'name'],
            'reserved: reviews (R5-09)' => [['name' => 'Reviews'], 'name'],
            'taken, other case' => [['name' => 'Ernc27'], 'name'],
            'taken by a draft' => [['name' => 'ERNC28'], 'name'],
            'not a time zone' => [['timezone' => 'Mars/Olympus'], 'timezone'],
            'an abbreviation is not a zone name' => [['timezone' => 'CEST'], 'timezone'],
            'no time zone' => [['timezone' => ''], 'timezone'],
            'no zone name shown' => [['time_label' => ''], 'time_label'],
            'unknown format' => [['mode' => 'On the moon'], 'mode'],
            'a list where a text belongs' => [['name' => ['a', 'b']], 'name'],
        ];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('refusedForms')]
    public function test_a_wrong_form_is_refused_and_nothing_is_stored(array $override, string $field): void
    {
        $before = [Conference::count(), ContentLog::count()];

        $this->actingAs($this->team())->post('/admin/conference', $this->payload($override))->assertSessionHasErrors($field);

        $this->assertSame($before, [Conference::count(), ContentLog::count()]);
    }

    public function test_the_slug_is_the_short_name_in_small_letters(): void
    {
        $this->actingAs($this->team())->post('/admin/conference', $this->payload(['name' => 'Ernc30x']))->assertRedirect('/admin/conference/ernc30x');

        $conference = Conference::where('slug', 'ernc30x')->firstOrFail();
        $this->assertSame('Ernc30x', $conference->name);
    }

    public function test_the_new_form_lists_the_time_zone_names(): void
    {
        $this->actingAs($this->team())->get('/admin/conference/new')->assertOk()
            ->assertSee('<option value="America/New_York"', false)
            ->assertSee('<option value="Asia/Tokyo"', false);
    }

    // The list, the edit page and publishing.

    public function test_the_list_marks_a_draft_and_offers_the_new_form(): void
    {
        $page = $this->actingAs($this->team())->get('/admin/conference')->assertOk()
            ->assertSee('Add a conference')
            ->assertSee('href="'.url('/admin/conference/new').'"', false)
            ->getContent();

        $this->assertSame(1, substr_count($page, 'Draft, not public'));
        $this->assertLessThan(strpos($page, 'Draft, not public'), strpos($page, 'ERNC28'));
    }

    public function test_the_edit_page_of_a_draft_offers_publishing_and_a_public_one_does_not(): void
    {
        $team = $this->team();

        $this->actingAs($team)->get('/admin/conference/ernc28')->assertOk()
            ->assertSee('Publish the conference')
            ->assertSee('action="'.url('/admin/conference/ernc28/publish').'"', false)
            ->assertSee('Short line under the title')
            ->assertSee('Time zone name shown')
            ->assertDontSee('Upcoming: the earliest one is shown as the next conference');
        $this->actingAs($team)->get('/admin/conference/ernc27')->assertOk()
            ->assertDontSee('Publish the conference')
            ->assertSee('Upcoming: the earliest one is shown as the next conference');
    }

    public function test_publishing_makes_it_upcoming_and_public_and_is_logged(): void
    {
        $team = $this->team();
        $this->get('/conferences/ernc28')->assertNotFound();

        $this->actingAs($team)->post('/admin/conference/ernc28/publish')->assertRedirect('/admin/conference');

        $this->assertSame(Conference::UPCOMING, $this->draft->fresh()->status);
        $this->get('/conferences/ernc28/call')->assertOk()->assertSee('ERNC28');
        $this->get('/conferences')->assertSee('ERNC28');
        $this->get('/')->assertSee('ERNC28 Details');
        $this->get('/events')->assertSee('ERNC28: invented deadline');
        $this->get('/events.ics')->assertSee('conference-ernc28', false);

        $line = ContentLog::where('item_id', $this->draft->id)->sole();
        $this->assertSame(['conference', 'published', $team->id], [$line->kind, $line->action, $line->actor_id]);
        $this->assertSame('Published conference '.$this->draft->id, LogLines::describe('content', $line));
    }

    public function test_publishing_twice_changes_nothing_and_logs_once(): void
    {
        $team = $this->team();
        $this->actingAs($team)->post('/admin/conference/ernc28/publish')->assertRedirect();
        $this->actingAs($team)->post('/admin/conference/ernc28/publish')->assertRedirect('/admin/conference/ernc28');
        $this->actingAs($team)->post('/admin/conference/ernc27/publish')->assertRedirect('/admin/conference/ernc27');

        $this->assertSame(1, ContentLog::where('action', 'published')->count());
        $this->assertSame(Conference::UPCOMING, Conference::where('slug', 'ernc27')->value('status'));
    }

    public function test_saving_a_draft_keeps_it_a_draft_and_saves_the_new_details(): void
    {
        $team = $this->team();

        $this->actingAs($team)->put('/admin/conference/ernc28', [
            'theme' => 'A changed theme', 'place' => 'A place', 'mode' => 'Online', 'start_date' => '2027-06-01', 'end_date' => '2027-06-03',
            'status' => 'upcoming', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time', 'hero_note' => 'An invented line',
        ])->assertSessionHasNoErrors()->assertRedirect('/admin/conference');

        $draft = $this->draft->fresh();
        $this->assertSame([Conference::DRAFT, 'America/New_York', 'Raleigh time', 'An invented line'], [$draft->status, $draft->timezone, $draft->time_label, $draft->hero_note]);
        $this->get('/conferences/ernc28')->assertNotFound();
        $this->assertSame('edited', ContentLog::where('item_id', $draft->id)->sole()->action);
    }

    public function test_a_public_conference_cannot_go_back_to_a_draft_by_the_form(): void
    {
        $this->actingAs($this->team())->put('/admin/conference/ernc27', [
            'theme' => 'x', 'place' => 'x', 'mode' => 'x', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'draft',
        ])->assertSessionHasErrors('status');

        $this->assertSame(Conference::UPCOMING, Conference::where('slug', 'ernc27')->value('status'));
    }

    public function test_the_edit_form_checks_the_zone_and_the_short_line(): void
    {
        $base = ['theme' => 'x', 'place' => 'x', 'mode' => 'x', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'upcoming'];
        $team = $this->team();

        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['timezone' => 'Nowhere/Land'])->assertSessionHasErrors('timezone');
        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['time_label' => ''])->assertSessionHasErrors('time_label');
        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['hero_note' => str_repeat('a', 121)])->assertSessionHasErrors('hero_note');
        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['hero_note' => str_repeat('a', 120)])->assertSessionHasNoErrors();
        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['hero_note' => ''])->assertSessionHasNoErrors();

        $this->assertNull(Conference::where('slug', 'ernc27')->value('hero_note'));
    }

    public function test_the_program_note_is_saved_limited_and_shown_in_the_form(): void
    {
        $base = ['theme' => 'x', 'place' => 'x', 'mode' => 'x', 'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'upcoming'];
        $team = $this->team();

        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['program_note' => str_repeat('a', 5001)])->assertSessionHasErrors('program_note');
        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['program_note' => 'An invented **note**'])->assertSessionHasNoErrors();
        $this->assertSame('An invented **note**', Conference::where('slug', 'ernc27')->value('program_note'));
        $this->actingAs($team)->get('/admin/conference/ernc27')->assertOk()->assertSee('Note before the program is published')->assertSee('An invented **note**');
        $this->actingAs($team)->put('/admin/conference/ernc27', $base + ['program_note' => ''])->assertSessionHasNoErrors();
        $this->assertNull(Conference::where('slug', 'ernc27')->value('program_note'));
    }

    public function test_the_short_line_shows_under_the_title(): void
    {
        Conference::where('slug', 'ernc26')->update(['hero_note' => '163 participants from 29 countries (invented)']);
        Conference::where('slug', 'ernc27')->update(['hero_note' => 'An invented line for the call']);

        $this->get('/conferences/ernc26')->assertOk()->assertSee('163 participants from 29 countries (invented)');
        $this->get('/conferences/ernc27/call')->assertOk()->assertSee('An invented line for the call');
        $this->get('/conferences/ernc25')->assertOk()->assertDontSee('participants from');
    }

    // The public side.

    /** @return array<string, array{string}> */
    public static function publicAddresses(): array
    {
        return [
            'page' => ['/conferences/ernc28'], 'call' => ['/conferences/ernc28/call'], 'summary' => ['/conferences/ernc28/summary'],
            'other tab' => ['/conferences/ernc28/program'], 'submit' => ['/conferences/ernc28/submit'], 'abstract' => ['/conferences/ernc28/abstracts/1'], // no route yet: kept for R4-06, not coverage of the draft guard now
        ];
    }

    #[DataProvider('publicAddresses')]
    public function test_a_draft_answers_404_on_every_public_address_like_an_unknown_one(string $address): void
    {
        $this->get($address)->assertNotFound();
        $this->actingAs($this->team())->get($address)->assertNotFound();
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get($address)->assertNotFound();
    }

    public function test_a_draft_is_absent_from_the_lists_the_start_page_the_events_and_the_feed(): void
    {
        $this->assertSame(Conference::DRAFT, $this->draft->status);

        foreach (['/', '/conferences', '/events'] as $address) {
            $this->get($address)->assertOk()->assertDontSee('ERNC28')->assertDontSee('Invented deadline')->assertDontSee('An invented hall');
        }
        $feed = $this->get('/events.ics')->assertOk()->getContent();
        $this->assertStringNotContainsString('ernc28', strtolower($feed));
        $this->assertStringNotContainsString('Invented deadline', $feed);
        $this->assertSame($this->draft->id, Conference::where('status', Conference::DRAFT)->value('id'));
        $this->get('/')->assertSee('ERNC27 Details');
    }

    public function test_a_draft_alone_leaves_the_start_page_without_a_featured_conference(): void
    {
        Conference::where('status', '!=', Conference::DRAFT)->delete();

        $this->assertNull(Conference::featured());
        $this->get('/')->assertOk()->assertDontSee('ERNC28');
        $this->get('/conferences')->assertOk()->assertDontSee('ERNC28');
    }

    // Defaults of the migration and the seeder.

    public function test_the_seeded_conferences_have_their_zones_and_older_rows_get_berlin_time(): void
    {
        $this->assertSame(['America/New_York', 'Raleigh time'], [Conference::where('slug', 'ernc27')->value('timezone'), Conference::where('slug', 'ernc27')->value('time_label')]);
        $this->assertSame(['Asia/Tokyo', 'Tsukuba time'], [Conference::where('slug', 'ernc26')->value('timezone'), Conference::where('slug', 'ernc26')->value('time_label')]);
        foreach (['ernc25', 'ernc24', 'ernc22', 'ernc21'] as $slug) {
            $this->assertSame(['Europe/Berlin', 'Berlin time', null], [
                Conference::where('slug', $slug)->value('timezone'), Conference::where('slug', $slug)->value('time_label'), Conference::where('slug', $slug)->value('hero_note'),
            ]);
        }

        // A row written without the new columns (as an old row is) gets the defaults.
        DB::table('conferences')->insert(['slug' => 'old', 'name' => 'OLD', 'theme' => 't', 'place' => 'p', 'mode' => 'm', 'start_date' => '2020-01-01', 'end_date' => '2020-01-02', 'status' => 'past']);
        $this->assertSame(['Europe/Berlin', 'Berlin time'], [Conference::where('slug', 'old')->value('timezone'), Conference::where('slug', 'old')->value('time_label')]);
    }

    // Access, on every new address.

    /** @return array<string, array{string, string, int}> method, address ({d} the draft), status for a team member and an admin */
    public static function addresses(): array
    {
        return [
            'new' => ['get', '/admin/conference/new', 200],
            'create' => ['post', '/admin/conference', 302],
            'publish' => ['post', '/admin/conference/{d}/publish', 302],
            'edit a draft' => ['get', '/admin/conference/{d}', 200],
            'save a draft' => ['put', '/admin/conference/{d}', 302],
        ];
    }

    private function send(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace('{d}', 'ernc28', $address);
        $body = in_array($method, ['post', 'put'], true) && ! str_ends_with($address, '/publish') ? $this->payload(['name' => 'ERNC31']) : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([Conference::orderBy('id')->get()->toArray(), ContentLog::count()]);
    }

    #[DataProvider('addresses')]
    public function test_the_conference_team_and_an_admin_pass(string $method, string $address, int $status): void
    {
        $this->send($this->team(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
        // The team member may have published the draft or taken the name already: an admin tries again on a fresh draft.
        Conference::where('slug', 'ernc28')->update(['status' => Conference::DRAFT]);
        Conference::where('slug', 'ernc31')->delete();
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_conference_team_member_is_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->send(User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(), $method, $address)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_publishing_an_unknown_conference_answers_404(): void
    {
        $this->actingAs($this->team())->post('/admin/conference/ernc99/publish')->assertNotFound();
    }
}
