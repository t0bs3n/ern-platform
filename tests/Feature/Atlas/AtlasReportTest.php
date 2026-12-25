<?php

namespace Tests\Feature\Atlas;

use App\Atlas\Objection;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Http\Controllers\AtlasReportController;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-24: the form of the atlas for mistakes and objections, and what the team sees of it. */
class AtlasReportTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    private const THANKS = 'Thank you. The Database Lead reads your note.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @param  array<string, mixed>  $fields */
    private function note(string $about, array $fields = []): TestResponse
    {
        $data = ['report_about' => $about];
        foreach ($fields as $name => $value) {
            $data[$name === 'website' ? $name : 'report_'.$name] = $value;
        }

        return $this->post('/atlas/report', $data);
    }

    private function same(TestResponse $answer): string
    {
        return $answer->getStatusCode().$answer->headers->get('Location').preg_replace('/(name="_token" value="|<meta name="csrf-token" content=")[^"]*/', '$1', (string) $answer->getContent());
    }

    public function test_each_kind_is_stored_with_its_person_or_work(): void
    {
        $person = $this->person('Ada Example');
        $work = $this->publication(['title' => 'An invented work']);

        $this->note('wrong', ['work' => $work->slug, 'note' => 'The year is 2021.'])->assertRedirect('/atlas/report?sent=note');
        $this->note('missing', ['note' => 'The invented handbook of 2020.'])->assertRedirect('/atlas/report?sent=note');
        $this->note('mixed', ['person' => $person->slug, 'note' => 'Two people of this name.'])->assertRedirect('/atlas/report?sent=note');
        $this->note('objection', ['person' => $person->slug])->assertRedirect('/atlas/report?sent=objection');

        $this->assertSame([
            ['wrong', $work->id, null, 'The year is 2021.'], ['missing', null, null, 'The invented handbook of 2020.'],
            ['mixed', null, $person->id, 'Two people of this name.'], ['objection', null, $person->id, null],
        ], PublicationReport::orderBy('id')->get()->map(fn ($one) => [$one->about, $one->publication_id, $one->researcher_id, $one->note])->all());
        $this->assertSame(4, PublicationReport::open()->count());

        $this->get('/atlas/report?sent=note')->assertOk()->assertSee(self::THANKS)->assertDontSee('<form method="POST" action="'.route('atlas.report.send'), false);
        $this->get('/atlas/report?sent=objection')->assertSee('Thank you. The Database Lead reads your note and takes the name out.')->assertSee('If the name is still there after a month');
        // Nothing happens to a person by itself.
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
        $this->get('/atlas/people/'.$person->slug)->assertOk();
    }

    public function test_an_objection_needs_a_person_or_the_name_and_other_notes_need_a_text(): void
    {
        $this->note('objection')->assertStatus(422)->assertSee('Write the name as it stands in the atlas.');
        $this->note('wrong', ['person' => $this->person('Ada Example')->slug])->assertStatus(422)->assertSee('Say in a few words what is wrong.')->assertSee('About: <strong>Ada Example</strong>', false);
        $this->note('nonsense', ['note' => 'Kept <b>text</b>.'])->assertStatus(422)->assertSee('Choose what it is about.')->assertSee('Kept &lt;b&gt;text&lt;/b&gt;.', false);
        $this->note('missing', ['note' => str_repeat('a', 1001)])->assertStatus(422)->assertSee('This is too long.');
        $this->assertDatabaseCount('publication_reports', 0);

        $this->note('objection', ['note' => 'Bo Sample'])->assertRedirect('/atlas/report?sent=objection');
        $this->assertSame([null, 'Bo Sample'], [PublicationReport::sole()->researcher_id, PublicationReport::sole()->note]);
    }

    public function test_the_form_and_the_answers_never_say_who_objected_or_is_held(): void
    {
        $public = $this->person('Ada Example');
        $held = $this->person('Bo Held');
        $held->forceFill(['state' => Researcher::HELD])->save();
        $gone = $this->person('Cem Gone');
        Objection::store($gone);
        $few = $this->person('Dana Few', 2);

        $this->get('/atlas/report?person='.$public->slug.'&about=objection')->assertOk()->assertSee('About: <strong>Ada Example</strong>', false)
            ->assertSee('value="'.$public->slug.'"', false)->assertSee('value="objection" checked', false);
        // The clock moves on below. Not over New Year: the foot of the page names the year.
        $this->travelTo(now()->setDateTime(2026, 6, 1, 12, 0));
        $general = $this->same($this->get('/atlas/report?person=nobody-at-all'));
        $slugs = [$held->slug, $gone->slug, $few->slug];
        foreach ($slugs as $slug) {
            $this->assertSame($general, $this->same($this->get('/atlas/report?person='.$slug)), $slug);
        }
        foreach ([['objection', []], ['mixed', ['note' => 'Two people here.']], ['wrong', []]] as [$about, $fields]) {
            $answer = $this->same($this->note($about, $fields + ['person' => 'nobody-at-all']));
            foreach ($slugs as $slug) {
                $this->travel(2)->hours();
                $this->assertSame($answer, $this->same($this->note($about, $fields + ['person' => $slug])), $about.' '.$slug);
            }
        }
        // A held person can object, one with few works too. Of the others only the text is kept.
        $this->assertSame([$held->id, $few->id], PublicationReport::where('about', 'objection')->orderBy('researcher_id')->pluck('researcher_id')->all());
        $this->assertSame(2, PublicationReport::where('about', 'mixed')->whereNull('researcher_id')->count());
        // A hidden work is as unknown as an invented one.
        $hidden = $this->publication(['title' => 'A hidden invented work'], ['review' => Publication::UNCLEAR, 'status' => Publication::HIDDEN]);
        $this->assertSame($general, $this->same($this->get('/atlas/report?work='.$hidden->slug)));
    }

    public function test_a_second_objection_is_not_stored_twice_but_a_text_is(): void
    {
        $person = $this->person('Ada Example');
        $this->note('objection', ['person' => $person->slug]);
        $this->note('objection', ['person' => $person->slug])->assertRedirect('/atlas/report?sent=objection');
        $this->assertDatabaseCount('publication_reports', 1);
        $this->note('objection', ['person' => $person->slug, 'note' => 'I also write as A. Sample.']);
        $this->assertDatabaseCount('publication_reports', 2);
    }

    public function test_nothing_about_the_sender_is_stored_or_kept_in_the_session(): void
    {
        $person = $this->person('Ada Example');
        $this->actingAs(User::factory()->create());
        $this->get('/atlas');
        $lines = [];
        Log::listen(function ($line) use (&$lines): void {
            $lines[] = $line->message;
        });
        $this->withSession(['url.intended' => url('/atlas/report?person='.$person->slug)])->get('/atlas/report?person='.$person->slug);
        $this->note('mixed', ['person' => $person->slug]);
        $this->note('mixed', ['person' => $person->slug, 'note' => 'An invented secret.']);
        $this->get('/atlas/report?sent=objection');

        $session = json_encode(session()->all());
        foreach (['atlas/report', $person->slug, 'secret', 'mixed', 'objection'] as $word) {
            $this->assertStringNotContainsString($word, $session);
        }
        $this->assertSame(url('/atlas'), session('_previous.url'));
        $this->assertSame([], $lines);
        $this->assertEqualsCanonicalizing(['id', 'publication_id', 'about', 'researcher_id', 'note', 'status', 'closed_by', 'closed_at', 'created_at'], Schema::getColumnListing('publication_reports'));
        $this->assertNull(PublicationReport::sole()->closed_by);
        $this->assertDatabaseCount('database_log', 0);
    }

    public function test_a_failed_save_keeps_the_text_and_logs_no_note(): void
    {
        $lines = [];
        Log::listen(function ($line) use (&$lines): void {
            $lines[] = $line->message.json_encode($line->context);
        });
        Schema::drop('publication_reports');
        $this->note('missing', ['note' => 'An invented secret.'])->assertStatus(503)->assertSee('Your note could not be sent.')->assertSee('An invented secret.');
        $this->assertCount(1, $lines);
        $this->assertStringNotContainsString('secret', implode('', $lines));
    }

    public function test_a_robots_post_stores_nothing_and_gets_the_same_answer(): void
    {
        $real = $this->same($this->note('missing', ['note' => 'An invented handbook.']));
        $this->assertSame($real, $this->same($this->note('missing', ['note' => 'Buy this.', 'website' => 'https://spam.example'])));
        $this->assertDatabaseCount('publication_reports', 1);
    }

    public function test_the_sixth_note_is_refused_with_the_text_kept_and_counts_with_the_form_of_the_database(): void
    {
        $work = $this->publication();
        $this->post('/database/'.$work->slug.'/report', ['note' => 'The link is broken.']);
        for ($i = 0; $i < 4; $i++) {
            $this->note('missing', ['note' => 'An invented handbook.'])->assertRedirect();
        }
        $this->withHeaders(['Sec-Fetch-Site' => 'same-origin'])->note('missing', ['note' => 'My sixth text.'])->assertStatus(429)
            ->assertSee('Too many notes were sent from your network. Your text is still here.')->assertSee('My sixth text.')->assertHeader('Retry-After');
        // Another site cannot put words into the form.
        $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->note('missing', ['note' => 'Foreign words.'])->assertStatus(429)->assertDontSee('Foreign words.')->assertDontSee('Your text is still here');
        // The form of the Database keeps its plain page.
        $this->post('/database/'.$work->slug.'/report', ['note' => 'The link is broken.'])->assertStatus(429)->assertDontSee('atlas/report');
        $this->assertDatabaseCount('publication_reports', 5);
        $this->travel(61)->minutes();
        $this->note('missing', ['note' => 'An invented handbook.'])->assertRedirect();
    }

    public function test_sending_needs_the_token_and_a_late_post_keeps_the_text(): void
    {
        $this->get('/atlas/report')->assertSee('name="_token"', false);
        $answer = AtlasReportController::expired(Request::create('/atlas/report', 'POST', ['report_about' => 'missing', 'report_note' => 'Typed for hours.'], server: ['HTTP_SEC_FETCH_SITE' => 'same-origin']));
        $this->assertSame(419, $answer->getStatusCode());
        $this->assertStringContainsString('Typed for hours.', (string) $answer->getContent());

        // The test run switches the check off; switch it back on for this request.
        $this->app->instance('env', 'staging');
        $this->note('missing', ['note' => 'An invented handbook.'])->assertStatus(419);
        $this->assertDatabaseCount('publication_reports', 0);
    }

    public function test_every_answer_says_noindex_also_on_live(): void
    {
        $this->app->instance('env', 'production');
        $this->get('/atlas/report')->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
        $this->get('/atlas/report?sent=note')->assertHeader('X-Robots-Tag', 'noindex');
        $this->put('/atlas/report')->assertHeader('X-Robots-Tag', 'noindex');
        $this->post('/atlas/report')->assertHeader('X-Robots-Tag', 'noindex');
    }

    public function test_the_form_says_what_goes_and_what_stays_and_the_ways_lead_there(): void
    {
        $person = $this->person('Ada Example');
        $this->get('/atlas/report')->assertOk()->assertSee('Your name disappears for good')->assertSee('Your works stay in the Database, with your name in the citation')
            ->assertSee('You do not have to give a reason.')->assertSee('Nothing about you as the sender is stored, so there is no answer.');
        $this->get('/atlas/people/'.$person->slug)->assertSee(route('atlas.report', ['person' => $person->slug, 'about' => 'objection']));
        $this->get('/atlas')->assertSee('Report a mistake or a missing work')->assertSee('href="'.route('atlas.report').'"', false);
        $script = (string) file_get_contents(public_path('js/atlas.js'));
        $this->assertStringContainsString("'/atlas/report?person='", $script);
        $this->assertStringContainsString("'/atlas/report?work='", $script);
        $this->assertStringNotContainsString('board@', $script);
    }

    public function test_odd_input_does_no_harm(): void
    {
        $this->get('/atlas/report?person[]=a&work[]=b&about[]=c&sent[]=d')->assertOk();
        $this->get('/atlas/report?sent=nonsense')->assertOk()->assertDontSee(self::THANKS);
        $this->get('/atlas/report?about='.urlencode('"><script>alert(1)</script>'))->assertOk()->assertDontSee('<script>alert', false);
        $this->post('/atlas/report', ['report_about' => ['wrong'], 'report_note' => ['x'], 'report_person' => ['y']])->assertStatus(422);
        $this->assertDatabaseCount('publication_reports', 0);
    }

    public function test_the_migration_goes_back_and_forth_and_keeps_the_notes_on_entries(): void
    {
        $this->stored('objection', $this->person('Ada Example'));
        $entry = $this->publication();
        DB::table('publication_reports')->insert(['publication_id' => $entry->id, 'note' => 'The year is 2021.', 'status' => 'open', 'created_at' => now()]);
        $this->assertSame('entry', PublicationReport::where('publication_id', $entry->id)->value('about'));

        $migration = require database_path('migrations/2027_02_09_100000_add_atlas_to_publication_reports.php');
        $migration->down();
        $this->assertSame(['The year is 2021.'], DB::table('publication_reports')->pluck('note')->all());
        $this->assertFalse(Schema::hasColumn('publication_reports', 'researcher_id'));
        $migration->up();
        $this->assertSame(['entry'], DB::table('publication_reports')->pluck('about')->all());
        $entry->delete();
        $this->assertDatabaseCount('publication_reports', 0);
    }

    // ---------- the team ----------

    private function stored(string $about, ?Researcher $person = null, ?string $note = null): PublicationReport
    {
        $report = new PublicationReport;
        $report->forceFill(['about' => $about, 'researcher_id' => $person?->id, 'note' => $note, 'status' => PublicationReport::OPEN])->save();

        return $report;
    }

    public function test_the_list_shows_objections_first_with_the_person_and_escapes_the_note(): void
    {
        $person = $this->person('Ada Example');
        $this->stored('missing', note: 'An invented <b>handbook</b>.');
        $this->travel(1)->hours();
        $this->stored('objection', $person);
        $this->stored('objection', note: 'Bo Sample');

        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create())->get('/admin/database/reports')->assertOk()
            ->assertSeeInOrder(['Ada Example', 'Close without taking out', 'Bo Sample', 'Look for the person', 'An invented &lt;b&gt;handbook&lt;/b&gt;.'], false)
            ->assertSee('href="'.route('admin.database.people.show', $person->id).'"', false)
            ->assertSee('After taking somebody out, the person must also be marked in the people file, the same day.');
        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create()] as $other) {
            $this->actingAs($other)->get('/admin/database/reports')->assertForbidden();
        }
    }

    public function test_an_objection_is_not_closed_by_accident_and_the_log_has_no_name(): void
    {
        $person = $this->person('Ada Example');
        $report = $this->stored('objection', $person, 'An invented secret.');
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $address = '/admin/database/reports/'.$report->id.'/done';

        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->post($address, ['keep' => '1'])->assertForbidden();
        $this->actingAs($lead)->post($address)->assertSessionHas('status', 'Not closed: take the person out first. The buttons of this list say what closes the note.');
        $named = $this->stored('objection', note: 'Bo Sample');
        $this->actingAs($lead)->post('/admin/database/reports/'.$named->id.'/done');
        $this->assertSame(PublicationReport::OPEN, $named->fresh()->status);
        $named->delete();
        $this->assertSame(PublicationReport::OPEN, $report->fresh()->status);
        $this->assertDatabaseCount('database_log', 0);
        $this->actingAs($lead)->post($address, ['keep' => '1'])->assertSessionHas('status', 'Marked as done.');
        $this->assertSame(PublicationReport::DONE, $report->fresh()->status);
        $this->assertSame('objection, person '.$person->id, DatabaseLog::sole()->detail);
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
    }

    public function test_taking_somebody_out_closes_the_objection_and_leaves_other_notes(): void
    {
        $person = $this->person('Ada Example');
        $other = $this->person('Bo Sample');
        $wish = $this->stored('objection', $person);
        $mixed = $this->stored('mixed', $person, 'Two people here.');
        $foreign = $this->stored('objection', $other);
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();

        $page = $this->actingAs($lead)->get(route('admin.database.people.objection', $person->id))->assertOk()->assertSee('There is 1 open note with a text about this person.')->getContent();
        preg_match('/name="seen" value="([^"]+)"/', $page, $seen);
        $this->actingAs($lead)->post(route('admin.database.people.take-out', $person->id), ['seen' => $seen[1]])->assertRedirect();

        $this->assertSame(Researcher::OBJECTED, $person->fresh()->state);
        $this->assertSame([PublicationReport::DONE, PublicationReport::OPEN, PublicationReport::OPEN], [$wish->fresh()->status, $mixed->fresh()->status, $foreign->fresh()->status]);
        $this->assertNotNull($wish->fresh()->closed_at);
        $this->travel(PublicationReport::KEEP_CLOSED_DAYS)->days();
        $this->artisan('ern:delete-closed-reports')->assertSuccessful();
        $this->assertNull($wish->fresh());
        $this->assertNotNull($mixed->fresh());
    }

    public function test_an_objection_with_a_text_stays_open_until_it_is_read(): void
    {
        $person = $this->person('Ada Example');
        $report = $this->stored('objection', $person, 'I also stand there as Zed Other.');
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->actingAs($lead)->get(route('admin.database.people.objection', $person->id))->assertSee('There is 1 open note with a text about this person.');
        Objection::store($person);

        $this->assertSame(PublicationReport::OPEN, $report->fresh()->status);
        $this->actingAs($lead)->get('/admin/database/reports')->assertSee('I also stand there as Zed Other.')->assertSee('This person is taken out already.')->assertSee('Close: note read')->assertDontSee('Close without taking out');
        $this->actingAs($lead)->get(route('admin.database.people.show', $person->id))->assertSee('There is still a note to read');

        // The row takes its notes along, so it stays until they are read.
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->assertSame(PeopleDesk::UNREAD, app(PeopleDesk::class)->delete($person->id, PeopleDesk::stamp($person->fresh()), $admin));
        $this->assertNotNull($person->fresh());
        $report->forceFill(['status' => PublicationReport::DONE])->save();
        app(PeopleDesk::class)->delete($person->id, PeopleDesk::stamp($person->fresh()), $admin);
        $this->assertNull($person->fresh());
    }

    public function test_a_held_person_who_objected_cannot_be_shown(): void
    {
        $person = $this->person('Bo Held');
        $person->forceFill(['state' => Researcher::HELD])->save();
        $wish = $this->stored('objection', $person);
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $page = $this->actingAs($lead)->get(route('admin.database.people.show', $person->id))->assertSee('This person asked not to be listed')->getContent();
        preg_match('/name="seen" value="([^"]+)"/', $page, $seen);
        $release = fn () => $this->actingAs($lead)->post(route('admin.database.people.release', $person->id), ['seen' => $seen[1]]);
        $release()->assertSessionHas('status', PeopleDesk::WANTS_OUT);
        $this->assertSame(Researcher::HELD, $person->fresh()->state);
        $wish->forceFill(['status' => PublicationReport::DONE])->save();
        $release();
        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
    }

    public function test_an_objection_from_the_page_of_a_work_leads_to_the_people(): void
    {
        $work = $this->publication(['title' => 'An invented work']);
        $this->note('objection', ['work' => $work->slug, 'note' => 'Ada Example']);
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead)->create())->get('/admin/database/reports')
            ->assertSee('Look for the person')->assertSee('Close: taken out or not found')->assertDontSee('Edit the entry');
    }

    public function test_the_overview_shows_waiting_objections_and_warns_after_21_days(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->actingAs($lead)->get('/admin')->assertDontSee('not want to be listed');
        $this->stored('objection', $this->person('Ada Example'));
        $this->stored('missing', note: 'An invented handbook.');
        $this->actingAs($lead)->get('/admin')->assertSee('1 note says that somebody does not want to be listed in the atlas')->assertSee('1 problem report waits')->assertDontSee('more than 21 days')->assertDontSee('Ada Example');
        $this->stored('objection', note: 'Bo Sample');
        $this->travel(21)->days();
        $this->actingAs($lead)->get('/admin')->assertSee('2 notes say that somebody does not want to be listed in the atlas. The oldest has waited more than 21 days. Data protection law allows one month.');
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin')->assertDontSee('not want to be listed');
    }

    public function test_a_person_with_an_open_note_is_not_deleted(): void
    {
        [$a, $b] = [Researcher::factory()->create(), Researcher::factory()->create()];
        $this->stored('objection', $a);
        $this->travel(Researcher::KEEP_WITHOUT_WORKS_DAYS + 1)->days();
        $this->artisan('ern:delete-old-researchers')->assertSuccessful();
        $this->assertSame([$a->id], Researcher::pluck('id')->all());
        $this->assertNull($b->fresh());
        DB::table('publication_reports')->update(['status' => PublicationReport::DONE]);
        $this->artisan('ern:delete-old-researchers')->assertSuccessful();
        $this->assertDatabaseCount('researchers', 0);
        $this->assertDatabaseCount('publication_reports', 0);
    }
}
