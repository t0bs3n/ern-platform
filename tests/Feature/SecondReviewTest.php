<?php

namespace Tests\Feature;

use App\Calendar\EventCalendar;
use App\Database\Sources\Crossref;
use App\Database\Sources\PubMed;
use App\Enums\Role;
use App\Mail\MembershipEndRequested;
use App\Models\Event;
use App\Models\MembershipApplication;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\User;
use App\Providers\FortifyServiceProvider;
use App\Search\PublicationQuery;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Findings of the second in-depth review of 4 December 2026. */
class SecondReviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
        config(['services.sources' => ['contact_email' => 'ern-test@example.test', 'openalex_key' => null, 'ncbi_key' => null]]);
    }

    public function test_a_reply_to_the_end_of_membership_e_mail_goes_to_the_member(): void
    {
        $member = User::factory()->create(['email' => 'leaving@example.test']);

        $this->assertTrue((new MembershipEndRequested($member))->hasReplyTo('leaving@example.test'));
    }

    public function test_adding_twice_and_removing_what_is_not_there_say_so(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $entry = Publication::factory()->create();
        $other = Publication::factory()->create();
        $list = new ReadingList(['slug' => 'basics', 'name' => 'Basics', 'note' => 'N.', 'order' => 'newest_first']);
        $list->forceFill(['status' => ReadingList::DRAFT])->save();
        $base = '/admin/database/lists/'.$list->id.'/publications';

        $this->actingAs($lead)->post($base, ['publication_id' => $entry->id])->assertSessionHas('status', 'Added to the list.');
        $this->actingAs($lead)->post($base, ['publication_id' => $entry->id])->assertSessionHas('status', 'It is in the list already.');
        $this->assertSame(1, $list->publications()->count());

        $this->actingAs($lead)->delete($base.'/'.$other->id)->assertSessionHas('status', 'Nothing changed: it was not in the list.');
        $this->actingAs($lead)->delete($base.'/'.$entry->id)->assertSessionHas('status', 'Removed from the list.');
    }

    public function test_the_database_lead_learns_why_details_could_not_be_fetched(): void
    {
        config(['services.sources.contact_email' => null]);
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        Http::fake();

        $this->actingAs($lead)->post('/admin/database/entries/new/fetch', ['fetch_doi' => '10.5555/x'])
            ->assertSessionHas('status', 'The details could not be fetched. Enter them by hand. Crossref was not asked: the contact address for the public sources is not set.');
    }

    public function test_crossref_titles_sent_as_plain_text_are_not_cut_to_one_letter(): void
    {
        Http::fake(['api.crossref.org/*' => ['message' => [
            'DOI' => '10.5555/plain', 'type' => 'journal-article', 'title' => 'Esports study', 'container-title' => 'Example Journal',
            'author' => [['family' => 'Mori', 'given' => 'Kenji']], 'issued' => ['date-parts' => [[2026]]],
        ]]]);

        $work = (new Crossref)->byDoi('10.5555/plain');

        $this->assertSame('Esports study', $work?->title);
        $this->assertSame('Example Journal', $work->venue);
    }

    public function test_a_pubmed_doi_never_ends_up_as_the_page_number(): void
    {
        $xml = <<<'XML'
            <PubmedArticleSet><PubmedArticle><MedlineCitation><PMID>90000009</PMID><Article>
              <Journal><JournalIssue><Volume>12</Volume><Issue>3</Issue><PubDate><Year>2026</Year></PubDate></JournalIssue><Title>Example Journal</Title></Journal>
              <ArticleTitle>An online-only article.</ArticleTitle>
              <ELocationID EIdType="doi" ValidYN="Y">10.5555/example.e1</ELocationID>
              <ELocationID EIdType="pii" ValidYN="Y">e0312345</ELocationID>
              <AuthorList><Author><LastName>Mori</LastName><Initials>K</Initials></Author></AuthorList>
              <Language>eng</Language><PublicationTypeList><PublicationType>Journal Article</PublicationType></PublicationTypeList>
            </Article></MedlineCitation></PubmedArticle></PubmedArticleSet>
            XML;
        Http::fake([
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi*' => ['esearchresult' => ['idlist' => ['90000009']]],
            'eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi*' => Http::response($xml),
        ]);

        $work = iterator_to_array((new PubMed)->findSince(CarbonImmutable::parse('2026-11-01'), ['esports']), false)[0];

        $this->assertSame('Example Journal, 12(3), e0312345', $work->venue);
    }

    public function test_an_event_that_began_long_ago_and_still_runs_is_coming_up(): void
    {
        Event::create(['title' => 'Old finished event', 'kind' => 'Association', 'date' => now()->subYears(3)->toDateString(), 'timezone' => 'UTC', 'all_day' => true]);
        $running = new Event(['title' => 'Long running school', 'kind' => 'Association', 'date' => now()->subDays(10)->toDateString(), 'timezone' => 'UTC', 'all_day' => false]);
        $running->starts_at = now()->subDays(10);
        $running->ends_at = now()->addDay();
        $running->save();

        $titles = app(EventCalendar::class)->upcoming()->pluck('title')->all();

        $this->assertContains('Long running school', $titles);
        $this->assertNotContains('Old finished event', $titles);
    }

    public function test_a_long_interest_offered_as_a_topic_finds_its_member(): void
    {
        $tag = str_repeat('Esports and long research interests ', 5);
        User::factory()->create(['last_name' => 'Longquist', 'listed_in_directory' => true, 'interests' => $tag.', AI']);
        $topic = Str::limit(trim($tag), 100, '');

        $this->actingAs(User::factory()->create())->get('/members/directory?topic='.urlencode($topic))->assertOk()->assertSee('Longquist');
    }

    public function test_team_positions_get_plain_messages(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->post('/admin/content/people', ['group' => 'board', 'name' => 'Placed Person', 'role_title' => 'Board Member', 'position' => '10000'])
            ->assertSessionHasErrors(['position' => 'Enter a number from 0 to 9999.']);
        $this->actingAs($editor)->post('/admin/content/people', ['group' => 'board', 'name' => 'Placed Person', 'role_title' => 'Board Member', 'position' => '-1'])
            ->assertSessionHasErrors(['position' => 'Enter a number from 0 to 9999.']);
    }

    public function test_the_search_page_has_indexes_for_its_counts(): void
    {
        $indexes = collect(Schema::getIndexes('publications'))->pluck('columns')->map(fn ($c) => implode(',', $c))->all();

        $this->assertContains('status,language', $indexes);
        $this->assertContains('status,checked_at', $indexes);
    }

    public function test_an_ipv4_address_written_as_ipv6_is_its_own_network(): void
    {
        $mapped = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '::ffff:192.0.2.10']);
        $plain = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '192.0.2.10']);
        $other = Request::create('/', 'POST', server: ['REMOTE_ADDR' => '::ffff:198.51.100.7']);

        $key = FortifyServiceProvider::networkKey(...);
        $this->assertSame($key($plain), $key($mapped));
        $this->assertNotSame($key($mapped), $key($other));
    }

    public function test_korean_and_japanese_search_words_stay_whole(): void
    {
        $words = PublicationQuery::fromArray(['q' => '이스포츠 ゲーム Киберспорт'])->words();

        $this->assertSame(['이스포츠', 'ゲーム', 'киберспорт'], $words);
    }

    public function test_coming_up_reads_no_old_events(): void
    {
        Event::create(['title' => 'Old finished event', 'kind' => 'Association', 'date' => now()->subYears(3)->toDateString(), 'timezone' => 'UTC', 'all_day' => true]);

        $read = app(EventCalendar::class)->all(CarbonImmutable::now()->subDays(2))->pluck('title')->all();

        $this->assertNotContains('Old finished event', $read);
    }

    public function test_after_a_failed_send_the_first_field_with_an_error_gets_the_focus(): void
    {
        $html = (string) $this->from('/join')->followingRedirects()->post('/join', ['first_name' => '', 'last_name' => '', 'email' => 'x'])->getContent();

        $this->assertSame(1, substr_count($html, ' autofocus'));
        $this->assertMatchesRegularExpression('/<input[^>]*id="f-first_name"[^>]*autofocus/s', $html);
    }

    public function test_the_answer_to_save_stands_next_to_its_button(): void
    {
        $member = User::factory()->create();
        Publication::factory()->create(['slug' => 'kept-2024']);

        $html = (string) $this->actingAs($member)->from('/database/kept-2024')->followingRedirects()
            ->post('/saved/publications/kept-2024', ['at' => 'page'])->getContent();

        $this->assertMatchesRegularExpression('#</form>\s*<p class="x-small" role="status"[^>]*>Saved to your library\.</p>#', $html);

        // On the Saved page the entry is gone after "Remove", so the answer stands above the list, once.
        $html = (string) $this->actingAs($member)->from('/saved')->followingRedirects()
            ->delete('/saved/publications/kept-2024', ['at' => 'saved'])->getContent();
        $this->assertSame(1, substr_count($html, 'Removed from your library.'));
    }

    public function test_approving_two_people_with_one_name_at_once_gives_a_neutral_message(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $application = MembershipApplication::factory()->create(['first_name' => 'Ada', 'last_name' => 'Example', 'email' => 'ada.two@example.test']);
        // Someone else takes the same address at the very moment the new member is saved.
        User::creating(function (User $user) {
            if (str_starts_with((string) $user->slug, 'ada-example-') && ! User::where('email', 'ada.one@example.test')->exists()) {
                DB::table('users')->insert(['first_name' => 'Ada', 'last_name' => 'Example', 'slug' => $user->slug,
                    'email' => 'ada.one@example.test', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->actingAs($admin)->post('/admin/members/applications/'.$application->id.'/approve', ['kind' => 'ordinary'])
            ->assertSessionHas('status', 'Someone approved another application at the same moment. Please try again.');
        $this->assertSame(MembershipApplication::OPEN, $application->refresh()->status);
    }
}
