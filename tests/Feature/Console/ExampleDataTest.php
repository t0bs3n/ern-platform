<?php

namespace Tests\Feature\Console;

use App\Atlas\BuildStatus;
use App\Backup\UnfinishedRestore;
use App\ExampleData\ExampleContent;
use App\ExampleData\ExampleData;
use App\Members\AnonymizeMember;
use App\Members\MailingRecipients;
use App\Models\Assembly;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ConferenceSponsor;
use App\Models\Event;
use App\Models\Publication;
use App\Models\SeriesLecture;
use App\Models\Submission;
use App\Models\SystemValue;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Rules\SendableAddress;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-96: invented content for the testers, on staging only, and away again without taking anything a tester made. */
class ExampleDataTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['conferences', 'conference_abstracts', 'conference_sessions', 'conference_slots', 'conference_rooms', 'conference_sponsors', 'teaching_units', 'events', 'users', 'user_roles'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->onStaging();
    }

    private function onStaging(string $env = 'staging', string $url = 'https://next.esportsresearch.net'): void
    {
        $this->app['env'] = $env;
        config(['app.env' => $env, 'app.url' => $url]);
    }

    /** @return array{int, string} */
    private function step(string $step): array
    {
        $code = Artisan::call('ern:example-data', ['step' => $step]);

        return [$code, Artisan::output()];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return array_combine(self::TABLES, array_map(fn (string $table) => DB::table($table)->count(), self::TABLES));
    }

    public function test_it_runs_on_staging_only(): void
    {
        $before = $this->counts();
        foreach ([['production', 'https://next.esportsresearch.net'], ['local', 'https://next.esportsresearch.net'], ['testing', 'https://next.esportsresearch.net'], ['staging', 'https://esportsresearch.net'], ['staging', 'https://live.esportsresearch.net'], ['staging', '']] as [$env, $url]) {
            $this->onStaging($env, $url);
            foreach (['trial', 'load', 'remove'] as $step) {
                [$code, $out] = $this->step($step);
                $this->assertSame(1, $code, $env.$url.$step);
                $this->assertStringContainsString('Nothing was changed.', $out);
            }
        }
        // "--env=staging" on a live site: the settings file still says production.
        $this->onStaging();
        config(['app.env' => 'production']);
        $this->assertSame(1, $this->step('load')[0]);

        $this->assertSame($before, $this->counts());
    }

    public function test_it_refuses_where_real_members_were_imported(): void
    {
        $member = User::factory()->create();
        $member->forceFill(['imported_at' => now()])->save();
        $this->assertStringContainsString('Real members were imported', $this->step('load')[1]);

        $member->forceFill(['imported_at' => null])->save();
        SystemValue::put(SystemValue::MEMBERS_IMPORTED_AT, now()->toIso8601String());
        $this->assertStringContainsString('Real members were imported', $this->step('load')[1]);
        $this->assertSame(0, Conference::count());
    }

    public function test_it_refuses_during_and_after_a_broken_restore_and_an_unknown_step(): void
    {
        $lock = fopen((string) config('ern.restore_lock'), 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        $this->assertStringContainsString('still running on the server', $this->step('load')[1]);
        $this->assertSame(0, $this->step('trial')[0]);
        fclose($lock);

        $this->assertSame(1, $this->step('import')[0]);

        $this->mock(UnfinishedRestore::class)->shouldReceive('exists')->andReturnTrue();
        $this->assertStringContainsString('A restore has not finished.', $this->step('load')[1]);
        $this->assertSame(0, Conference::count());
    }

    public function test_the_trial_run_writes_nothing_and_says_what_would_happen(): void
    {
        $before = $this->counts() + ['values' => SystemValue::count()];
        [$code, $out] = $this->step('trial');

        $this->assertSame(0, $code);
        $this->assertSame("Trial run: nothing was written.\nConference EXAMPLE26 with its abstracts and program: would be loaded (20 abstracts).\nTeaching units: would be loaded (2).\nEvents: would be loaded (2).\nMembers: would be loaded (12).\n", $out);
        $this->assertSame($before, $this->counts() + ['values' => SystemValue::count()]);

        $this->step('load');
        $this->assertStringContainsString('Members: loaded already. "remove" would delete 12 and leave 0.', $this->step('trial')[1]);
    }

    public function test_it_loads_all_groups_once_and_sends_nothing(): void
    {
        Mail::fake();
        [$code, $out] = $this->step('load');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Members: loaded (12).', $out);

        $counts = $this->counts();
        $this->assertSame(['conferences' => 1, 'conference_abstracts' => 20, 'conference_sessions' => 11, 'conference_slots' => 22, 'conference_rooms' => 2, 'conference_sponsors' => 3, 'teaching_units' => 2, 'events' => 2, 'users' => 12, 'user_roles' => 0], $counts);
        $this->assertSame(20, ConferenceSlot::whereNotNull('conference_abstract_id')->distinct()->count('conference_abstract_id'));
        $this->assertNotNull(SystemValue::find(BuildStatus::STALE_AT));

        [$code, $out] = $this->step('load');
        $this->assertSame(0, $code);
        $this->assertSame(4, substr_count($out, 'was loaded before, left as it is.'));
        $this->assertSame($counts, $this->counts());
        Mail::assertNothingOutgoing();
    }

    public function test_the_program_fits_together(): void
    {
        $this->step('load');
        $conference = Conference::where('slug', 'example26')->firstOrFail();
        $rooms = [];
        foreach ($conference->sessions as $session) {
            $this->assertFalse($session->isOutsideDays($conference));
            foreach ($session->slots as $slot) {
                $this->assertTrue($slot->starts_at >= $session->starts_at && $slot->ends_at <= $session->ends_at && $slot->starts_at < $slot->ends_at);
                if ($slot->conference_room_id !== null) {
                    foreach ($rooms[$slot->conference_room_id] ?? [] as [$from, $to]) {
                        $this->assertTrue($slot->starts_at >= $to || $slot->ends_at <= $from, 'Two talks at once in one room.');
                    }
                    $rooms[$slot->conference_room_id][] = [$slot->starts_at, $slot->ends_at];
                }
            }
        }
        $this->assertSame('09:00', $conference->sessions->first()->startsIn('Europe/Berlin')->format('H:i'));
    }

    public function test_visitors_and_members_find_it_on_the_pages(): void
    {
        $this->travelTo('2027-01-02 12:00:00');
        $this->step('load');
        $this->onStaging('testing', (string) env('APP_URL', 'http://localhost'));

        $this->get('/conferences')->assertOk()->assertSee('EXAMPLE26');
        $abstract = ConferenceAbstract::where('ref', 'EX-01')->firstOrFail();
        $this->get('/conferences/example26')->assertOk()->assertSee($abstract->title);
        $this->get('/conferences/example26/summary')->assertOk()->assertSee('This conference is invented.');
        $this->get('/conferences/example26/program')->assertOk()->assertSee('Coffee break')->assertSee('Welcome to Northmere')->assertSee('Room Lantern (example)');
        $this->get('/conferences/example26/program?day=2026-12-08')->assertOk()->assertSee('Online session');
        $this->get('/conferences/example26/sponsors')->assertOk()->assertSee('Lantern Games Studio (example)');
        $this->get('/teaching')->assertOk()->assertSee('How a Small League Tells Its Story (example)');
        foreach (ExampleContent::units() as $unit) {
            $this->get('/teaching/'.$unit['slug'])->assertOk()->assertSee($unit['speaker_line']);
        }
        $this->get('/events')->assertOk()->assertSee('questions to an invented researcher (example)')->assertSee('proposals for the invented workshop (example)');
        $this->get('/')->assertOk();

        // The members only for members.
        $this->get('/members/directory')->assertRedirect();
        $this->actingAs(User::factory()->create())->get('/members/directory')->assertOk()->assertSee('Quillmere');
        $this->get('/members/'.User::where('last_name', 'Quillmere')->value('slug'))->assertOk()->assertSee('Fan communities')->assertSee('University of Northmere (example)');
    }

    public function test_an_example_member_can_neither_sign_in_nor_get_an_e_mail(): void
    {
        config(['ern.seed_password' => 'seed-password']);
        $this->step('load');

        foreach (User::all() as $member) {
            $this->assertFalse(SendableAddress::accepts($member->email));
            $this->assertStringEndsWith('@example.org', $member->email);
            $this->assertCount(0, $member->roles);
            $this->assertFalse($member->members_may_write);
            $this->assertNull($member->imported_at);
            $this->assertNotNull($member->membership_kind);
            foreach (['', 'password', 'seed-password', $member->email, 'example'] as $guess) {
                $this->assertFalse(Hash::check($guess, $member->password));
            }
        }
        $this->assertSame(12, User::distinct()->count('password'));
        $this->onStaging('testing', (string) env('APP_URL', 'http://localhost'));
        $this->post('/members/sign-in', ['email' => 'no mail 01@example.org', 'password' => 'password']);
        $this->assertGuest();

        // Nor by a new password: the form refuses the address, and a link sent past the form reaches nobody.
        Mail::fake();
        $this->post('/members/forgot-password', ['email' => 'no mail 01@example.org'])->assertSessionHasErrors('email');
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        Mail::assertNothingOutgoing();
    }

    public function test_an_e_mail_to_all_members_leaves_them_out_and_lists_them(): void
    {
        $this->step('load');
        $recipients = app(MailingRecipients::class)->byEmail()->pluck('email');
        $this->assertCount(12, $recipients);
        $this->assertCount(0, $recipients->filter(SendableAddress::accepts(...)));
        // Nobody can write to them through the platform either.
        $this->onStaging('testing', (string) env('APP_URL', 'http://localhost'));
        $slug = User::where('last_name', 'Quillmere')->value('slug');
        $this->actingAs(User::factory()->create())->get('/members/'.$slug)->assertOk()->assertDontSee('no mail 01@example.org');
        Mail::fake();
        $this->post('/members/'.$slug.'/contact', ['contact_message' => 'Hello'])->assertForbidden();
        Mail::assertNothingOutgoing();
    }

    public function test_everything_says_example_and_names_nobody_real(): void
    {
        $this->step('load');
        foreach (ConferenceAbstract::all() as $abstract) {
            $this->assertStringEndsWith('(example)', $abstract->title);
            $this->assertStringEndsWith('(example)', $abstract->byline);
            $this->assertFalse(WithheldTalks::isWithheld($abstract->title));
            $this->assertStringNotContainsString('doi.org', implode(' ', $abstract->references));
        }
        foreach (TeachingUnit::all() as $unit) {
            $this->assertStringEndsWith('(example)', $unit->title);
            $this->assertStringEndsWith('(example)', $unit->speaker_line);
            $this->assertNull($unit->recording_id);
            $this->assertCount(0, $unit->publications);
        }
        $this->assertSame(12, User::where('institution', 'like', '%(example)')->count());
        $this->assertSame(2, Event::where('title', 'like', '%(example)')->count());

        $public = File::get(base_path('docs/mockup/data.json')).File::get(database_path('seeders/content/team.json'));
        foreach (ExampleContent::MEMBERS as [$first, $last]) {
            $this->assertStringNotContainsString($last, $public);
        }
        foreach (ConferenceAbstract::all()->flatMap(fn ($a) => $a->authors)->unique() as $name) {
            $this->assertStringNotContainsString($name, $public);
        }
    }

    public function test_it_needs_nothing_that_is_missing_on_the_server(): void
    {
        foreach (['app/ExampleData/ExampleData.php', 'app/ExampleData/ExampleContent.php', 'app/Console/Commands/ExampleData.php', 'database/seeders/InventedAbstracts.php'] as $file) {
            $this->assertDoesNotMatchRegularExpression('/factory\(|fake\(|Faker|base_path\(|tests\//', File::get(base_path($file)), $file);
        }
    }

    public function test_a_taken_place_is_left_alone_and_named(): void
    {
        $conference = Conference::factory()->create(['slug' => 'example26', 'name' => 'A tester was faster']);
        [, $out] = $this->step('trial');
        $this->assertStringContainsString('EXAMPLE26 with its abstracts and program: would not be loaded.', $out);
        [$code, $out] = $this->step('load');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('EXAMPLE26 with its abstracts and program: not loaded.', $out);
        $this->assertSame(12, User::count());

        $this->step('remove');
        $this->assertSame('A tester was faster', $conference->refresh()->name);
        $this->assertSame(0, User::count());
    }

    public function test_removing_takes_exactly_what_was_loaded_and_loading_works_again(): void
    {
        $tester = User::factory()->create();
        $other = Conference::factory()->create();
        $unit = TeachingUnit::factory()->create();
        $publication = Publication::factory()->create();
        $before = $this->counts();
        $this->step('load');
        $event = (new Event)->forceFill(['title' => 'A tester made this', 'kind' => 'Association', 'all_day' => true, 'date' => '2027-02-01']);
        $event->save();
        // A tester marked a talk in the own agenda: that goes along.
        DB::table('conference_agenda_items')->insert(['user_id' => $tester->id, 'conference_slot_id' => ConferenceSlot::whereNotNull('conference_abstract_id')->value('id')]);

        [$code, $out] = $this->step('remove');
        $this->assertSame(0, $code, $out);
        $this->assertSame("Members: removed 12.\nEvents: removed 2.\nTeaching units: removed 2.\nConference EXAMPLE26 with its abstracts and program: removed 1.\n", $out);
        $this->assertSame(['events' => $before['events'] + 1] + $before, ['events' => $this->counts()['events']] + $this->counts());
        foreach ([$tester, $other, $unit, $publication, $event] as $kept) {
            $this->assertNotNull($kept->fresh());
        }
        $this->assertFalse(SystemValue::where('key', 'like', 'example.%')->exists());
        // The files of the atlas that hold the abstracts are closed.
        $this->assertNotNull(SystemValue::find(BuildStatus::EPOCH));

        $this->assertSame(4, substr_count($this->step('remove')[1], 'nothing removed.'));
        $this->assertStringContainsString('Members: loaded (12).', $this->step('load')[1]);
        $this->assertSame(12, User::where('email', 'like', 'no mail%')->count());
    }

    public function test_what_testers_use_stays(): void
    {
        $this->step('load');
        $conference = Conference::where('slug', 'example26')->firstOrFail();
        Submission::factory()->create(['conference_id' => $conference->id]);
        $unit = TeachingUnit::where('slug', ExampleContent::units()[0]['slug'])->firstOrFail();
        Event::query()->orderBy('id')->firstOrFail()->forceFill(['title' => 'Renamed by a tester'])->save();
        $ended = User::where('last_name', 'Foxhaven')->firstOrFail();
        $ended->forceFill(['email' => 'ended-1@invalid', 'membership_ended_at' => now()])->save();
        $conflict = User::where('last_name', 'Ashgrove')->firstOrFail();
        DB::table('submission_editor_conflicts')->insert(['user_id' => $conflict->id, 'submission_id' => Submission::value('id')]);

        [$code, $out] = $this->step('remove');

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Members: removed 10, left 2 ', $out);
        $this->assertStringContainsString('Events: removed 1, left 1 ', $out);
        $this->assertStringContainsString('program: removed 0, left 1 ', $out);
        $this->assertSame(20, $conference->abstracts()->count());
        $this->assertSame([$conflict->id, $ended->id], User::whereKey([$conflict->id, $ended->id])->orderBy('id')->pluck('id')->all());
        $this->assertNull($unit->fresh());
    }

    public function test_a_conference_with_an_abstract_of_a_tester_stays(): void
    {
        $this->step('load');
        $conference = Conference::where('slug', 'example26')->firstOrFail();
        $this->travel(1)->minutes();
        ConferenceAbstract::factory()->create(['conference_id' => $conference->id, 'ref' => null]);

        $this->step('remove');
        $this->assertSame(21, $conference->abstracts()->count());
    }

    /** @return array<string, array{\Closure(Conference): mixed}> */
    public static function changesToTheConference(): array
    {
        $abstract = fn (Conference $c) => $c->abstracts()->orderBy('id')->firstOrFail();
        $claim = fn (Conference $c) => DB::table('conference_abstract_claims')->insert(['conference_abstract_id' => $abstract($c)->id, 'user_id' => User::factory()->create()->id, 'author_position' => 1, 'author_name' => 'A', 'status' => 'open']);

        return [
            'the conference itself' => [fn (Conference $c) => $c->forceFill(['name' => 'Renamed'])->save()],
            'a new room' => [fn (Conference $c) => (new ConferenceRoom)->forceFill(['conference_id' => $c->id, 'name' => 'Tester room', 'position' => 9])->save()],
            'a changed sponsor' => [fn (Conference $c) => ConferenceSponsor::where('conference_id', $c->id)->firstOrFail()->forceFill(['name' => 'Tester sponsor'])->save()],
            'a changed session' => [fn (Conference $c) => $c->sessions()->firstOrFail()->forceFill(['title' => 'Tester session'])->save()],
            'a changed talk' => [fn (Conference $c) => ConferenceSlot::query()->firstOrFail()->forceFill(['speaker_line' => 'Tester'])->save()],
            'a changed abstract' => [fn (Conference $c) => $abstract($c)->forceFill(['title' => 'Tester title'])->save()],
            'a claimed abstract' => [$claim],
            'an agreement to an abstract' => [fn (Conference $c) => DB::table('conference_abstract_agreements')->insert(['conference_abstract_id' => $abstract($c)->id, 'agreed' => true, 'source' => 'form', 'created_at' => now()])],
            'a teaching unit from an abstract' => [fn (Conference $c) => TeachingUnit::factory()->create()->forceFill(['conference_abstract_id' => $abstract($c)->id])->save()],
        ];
    }

    /** @param  \Closure(Conference): mixed  $change */
    #[DataProvider('changesToTheConference')]
    public function test_the_conference_stays_when_a_tester_worked_in_it(\Closure $change): void
    {
        $this->step('load');
        $this->travel(1)->minutes();
        $change(Conference::where('slug', 'example26')->firstOrFail());
        $count = fn () => [Conference::count(), ConferenceSession::count(), ConferenceSlot::count(), ConferenceRoom::count(), ConferenceSponsor::count(), ConferenceAbstract::count(), DB::table('conference_abstract_claims')->count(), TeachingUnit::whereNotNull('conference_abstract_id')->count()];
        $before = $count();

        $this->assertStringContainsString('program: loaded already. "remove" would delete 0 and leave 1.', $this->step('trial')[1]);
        $this->assertStringContainsString('program: removed 0, left 1 ', $this->step('remove')[1]);
        $this->assertSame($before, $count());
    }

    public function test_changed_or_used_units_and_events_stay(): void
    {
        $this->step('load');
        $this->travel(1)->minutes();
        [$first, $second] = TeachingUnit::orderBy('id')->get()->all();
        $first->forceFill(['title' => 'Rewritten by a tester'])->save();
        $lecture = SeriesLecture::factory()->create();
        $lecture->forceFill(['teaching_unit_id' => $second->id])->save();
        Event::orderBy('id')->firstOrFail()->forceFill(['place' => 'Somewhere else'])->save();

        [, $out] = $this->step('remove');
        $this->assertStringContainsString('Teaching units: removed 0, left 2 ', $out);
        $this->assertStringContainsString('Events: removed 1, left 1 ', $out);
        $this->assertSame($second->id, $lecture->fresh()->teaching_unit_id);
    }

    public function test_a_unit_with_a_reading_of_a_tester_stays(): void
    {
        $this->step('load');
        TeachingUnit::orderBy('id')->firstOrFail()->publications()->attach(Publication::factory()->create());
        $this->assertStringContainsString('Teaching units: removed 1, left 1 ', $this->step('remove')[1]);
    }

    /** @return array<string, array{string}> */
    public static function tablesThatHoldAMember(): array
    {
        return array_combine(array_keys(ExampleData::MEMBER_STAYS), array_map(fn (string $table) => [$table], array_keys(ExampleData::MEMBER_STAYS)));
    }

    #[DataProvider('tablesThatHoldAMember')]
    public function test_a_member_with_a_role_in_an_assembly_on_about_us_or_in_a_conflict_stays(string $table): void
    {
        $this->step('load');
        $member = User::where('last_name', 'Foxhaven')->firstOrFail();
        $assembly = (new Assembly)->forceFill(['title' => 'Test assembly', 'format' => 'online', 'starts_at' => now(), 'agenda' => 'One']);
        $assembly->save();
        $vote = DB::table('assembly_votes')->insertGetId(['assembly_id' => $assembly->id, 'position' => 1, 'kind' => 'motion', 'topic' => 'other', 'title' => 'T', 'majority' => 'simple', 'subject_user_id' => $table === 'assembly_votes' ? $member->id : null]);
        match ($table) {
            'assembly_votes' => null,
            'assembly_voters', 'assembly_vote_exclusions' => DB::table($table)->insert(['vote_id' => $vote, 'user_id' => $member->id]),
            'assembly_candidates' => DB::table($table)->insert(['vote_id' => $vote, 'user_id' => $member->id, 'name' => 'F', 'position' => 1]),
            'assembly_attendance' => DB::table($table)->insert(['assembly_id' => $assembly->id, 'user_id' => $member->id, 'name' => 'F']),
            'team_members' => DB::table($table)->insert(['group' => 'board', 'name' => 'F', 'role_title' => 'T', 'user_id' => $member->id]),
            'user_roles' => DB::table($table)->insert(['user_id' => $member->id, 'role' => 'reviewer']),
            'submission_editor_conflicts' => DB::table($table)->insert(['submission_id' => Submission::factory()->create()->id, 'user_id' => $member->id]),
        };

        $this->assertStringContainsString('Members: removed 11, left 1 ', $this->step('remove')[1]);
        $this->assertNotNull($member->fresh());
        $this->assertSame(1, DB::table($table)->where(ExampleData::MEMBER_STAYS[$table], $member->id)->count());
    }

    public function test_a_member_changed_by_a_tester_stays(): void
    {
        $this->step('load');
        $this->travel(1)->minutes();
        $member = User::where('last_name', 'Foxhaven')->firstOrFail();
        $member->forceFill(['institution' => 'Another Institute (example)'])->save();

        $this->assertStringContainsString('Members: removed 11, left 1 ', $this->step('remove')[1]);
        $this->assertSame('Another Institute (example)', $member->fresh()->institution);
    }

    public function test_all_members_come_back_once_the_one_left_has_ended(): void
    {
        $this->step('load');
        $this->travel(1)->minutes();
        $member = User::where('last_name', 'Foxhaven')->firstOrFail();
        $member->forceFill(['institution' => 'Another Institute (example)'])->save();
        $this->step('remove');
        $this->assertStringContainsString('Members: not loaded.', $this->step('load')[1]);

        app(AnonymizeMember::class)($member->fresh(), now());

        $this->assertStringContainsString('Members: loaded (12).', $this->step('load')[1]);
    }

    public function test_no_other_table_can_block_the_deletion_of_a_member(): void
    {
        foreach (Schema::getTables() as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if ($key['foreign_table'] === 'users' && ! in_array(strtolower((string) $key['on_delete']), ['cascade', 'set null'], true)) {
                    $this->assertSame(ExampleData::MEMBER_STAYS[$table['name']] ?? null, $key['columns'][0], $table['name'].' blocks the deletion: add it to ExampleData::MEMBER_STAYS.');
                }
            }
        }
        $this->assertArrayHasKey('submission_editor_conflicts', ExampleData::MEMBER_STAYS);
    }

    public function test_what_is_left_over_still_counts_as_example_data(): void
    {
        $this->assertSame([false, false, false, false], array_map(app(ExampleData::class)->isTaken(...), array_keys(ExampleData::GROUPS)));
        $this->step('load');
        Submission::factory()->create(['conference_id' => Conference::where('slug', 'example26')->value('id')]);
        $this->step('remove');
        $this->assertSame([true, false, false, false], array_map(app(ExampleData::class)->isTaken(...), array_keys(ExampleData::GROUPS)));
    }

    public function test_an_error_before_the_first_step_prints_no_values_either(): void
    {
        $this->mock(UnfinishedRestore::class)->shouldReceive('exists')->andThrow(new \RuntimeException('Secret host and user'));
        foreach (['trial', 'load', 'remove'] as $step) {
            $this->assertSame([1, "The run broke off (RuntimeException). Nothing was changed.\n"], $this->step($step));
        }
    }

    public function test_an_error_prints_no_values_and_changes_nothing(): void
    {
        User::creating(fn () => throw new \RuntimeException('Secret value'));
        [$code, $out] = $this->step('load');

        $this->assertSame(1, $code);
        $this->assertSame("The run broke off (RuntimeException). Nothing was changed.\n", substr($out, -strlen("The run broke off (RuntimeException). Nothing was changed.\n")));
        $this->assertStringNotContainsString('Secret', $out);
        $this->assertSame(0, Conference::count());
    }
}
