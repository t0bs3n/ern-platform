<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\User;
use App\Support\SeenStamp;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-04: the conference team adds, changes, publishes, hides and (admins) deletes abstracts. Invented abstracts only. */
class ConferenceAbstractAdminTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/admin/conference/ernc26/abstracts';

    private const WITHHELD = 'Equality Work in Esports';

    private Conference $conference;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc26', 'name' => 'ERNC26']);
        $this->team = User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @return array<string, mixed> */
    private static function payload(array $override = []): array
    {
        return $override + [
            'title' => 'An invented title about nothing real', 'byline' => 'Invented Author, Example University (example)',
            'author_names' => "Invented Author\nSecond Invented", 'format' => 'talk', 'book_page' => '12', 'position' => '5',
            'sections' => [['heading' => 'Introduction', 'text' => 'An invented sentence.']],
            'keywords' => 'invented, example', 'references' => "An invented reference (example).\nAnother invented reference (example).",
        ];
    }

    private function make(array $attributes = []): ConferenceAbstract
    {
        return ConferenceAbstract::factory()->for($this->conference)->create($attributes);
    }

    private function team(): static
    {
        return $this->actingAs($this->team);
    }

    private function admin(): static
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs(User::factory()->withRoles(Role::Admin)->create());
    }

    /** Gives a row a recording past the model, as a bad import or a hand edit could. */
    private function recordPastTheModel(ConferenceAbstract $abstract): void
    {
        DB::table('conference_abstracts')->where('id', $abstract->id)->update([
            'recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk', 'recording_agreed' => true,
            'recording_agreed_source' => 'writing', 'recording_agreed_on' => '2026-12-01', 'transcript' => 'An invented line.',
        ]);
    }

    /** @return list<string> */
    private function log(): array
    {
        return ContentLog::orderBy('id')->get()->map(fn ($l) => $l->kind.':'.$l->action.':'.$l->item_id)->all();
    }

    public function test_the_list_shows_every_abstract_of_the_conference_in_book_order_with_counts(): void
    {
        $this->make(['title' => 'Third invented title', 'position' => 3, 'status' => 'published']);
        $this->make(['title' => 'First invented title', 'position' => 1]);
        $this->make(['title' => 'Second invented title', 'position' => 2, 'status' => 'hidden']);

        $this->team()->get(self::BASE)->assertOk()
            ->assertSeeInOrder(['First invented title', 'Second invented title', 'Third invented title'])
            ->assertSeeInOrder(['3 abstracts', '1 published', '1 draft', '1 hidden'])
            ->assertSee('Abstracts of ERNC26')
            ->assertSee('Publish all drafts')
            ->assertSee('Add an abstract')
            ->assertSee('Presentation');
    }

    public function test_the_list_shows_no_abstract_of_another_conference(): void
    {
        $this->make(['title' => 'Ours invented']);
        ConferenceAbstract::factory()->for(Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']))->create(['title' => 'Theirs invented']);

        $this->team()->get(self::BASE)->assertSee('Ours invented')->assertDontSee('Theirs invented');
    }

    public function test_the_list_offers_no_publish_button_without_drafts(): void
    {
        $this->make(['status' => 'published']);

        $this->team()->get(self::BASE)->assertOk()->assertDontSee('Publish all drafts');
    }

    public function test_the_recording_column_says_shown_agreed_no_link_yet_or_none(): void
    {
        ConferenceAbstract::factory()->for($this->conference)->withRecording()->agreed()->create(['position' => 1]);
        ConferenceAbstract::factory()->for($this->conference)->agreed()->create(['position' => 2]);
        $this->make(['position' => 3]);

        $this->team()->get(self::BASE)->assertSeeInOrder(['Shown', 'Agreed, no link yet', 'None']);
    }

    public function test_the_search_finds_titles_case_insensitively_and_treats_percent_and_underscore_as_text(): void
    {
        $this->make(['title' => 'Invented 100% fun']);
        $this->make(['title' => 'Invented a_b mix']);
        $this->make(['title' => 'Invented axb mix']);

        $this->team()->get(self::BASE.'?q=INVENTED+A_B')->assertSee('Invented a_b mix')->assertDontSee('Invented axb mix')->assertDontSee('100% fun');
        $this->team()->get(self::BASE.'?q=%25+fun')->assertSee('100% fun')->assertDontSee('a_b mix')->assertDontSee('axb mix')
            ->assertSee('1 of 3 abstracts')->assertSee('Clear the filters');
        $this->team()->get(self::BASE.'?q=%25%25')->assertSee('No abstract matches.');
    }

    public function test_the_status_filter_and_unknown_filter_values_are_ignored(): void
    {
        $this->make(['title' => 'Draft invented']);
        $this->make(['title' => 'Published invented', 'status' => 'published']);
        $this->make(['title' => 'Hidden invented', 'status' => 'hidden']);

        $this->team()->get(self::BASE.'?status=hidden')->assertSee('Hidden invented')->assertDontSee('Draft invented')->assertDontSee('Published invented');
        foreach (['?status=bogus', '?status[]=hidden', '?q[]=x', '?q='.str_repeat('a', 201), '?q=++'] as $query) {
            $this->team()->get(self::BASE.$query)->assertOk()
                ->assertSee('Draft invented')->assertSee('Published invented')->assertSee('Hidden invented')->assertDontSee('Clear the filters');
        }
    }

    public function test_the_tab_list_shows_abstract_and_draft_counts_and_links_to_abstracts(): void
    {
        $this->make();
        $this->make();
        $this->make(['status' => 'published']);

        $this->team()->get('/admin/conference')->assertOk()
            ->assertSee('3 abstracts, 2 drafts')
            ->assertSee('href="'.url(self::BASE).'"', false);
    }

    public function test_the_list_of_a_draft_conference_says_published_abstracts_wait_for_the_conference(): void
    {
        Conference::factory()->draft()->create(['slug' => 'ernc28', 'name' => 'ERNC28']);

        $this->team()->get('/admin/conference/ernc28/abstracts')->assertOk()
            ->assertSee('ERNC28 is a draft. Published abstracts show once the conference is published.');
        $this->team()->get(self::BASE)->assertDontSee('is a draft. Published abstracts');
    }

    public function test_adding_an_abstract_stores_a_draft_with_cleaned_lists_and_logs_created(): void
    {
        $response = $this->team()->post(self::BASE.'/new', self::payload([
            'author_names' => "  Invented One \r\n\r\nInvented Two\n", 'keywords' => 'Alpha, alpha,  beta ,, gamma',
            'references' => "First reference (example).\n\n  Second reference (example).  \n",
        ]));

        $abstract = ConferenceAbstract::firstOrFail();
        $response->assertRedirect(self::BASE.'/'.$abstract->id)->assertSessionHas('status', 'Added as a draft.');
        $this->assertSame('draft', $abstract->status);
        $this->assertSame($this->conference->id, $abstract->conference_id);
        $this->assertSame(['Invented One', 'Invented Two'], $abstract->authors);
        $this->assertSame(['Alpha', 'beta', 'gamma'], $abstract->keywords);
        $this->assertSame(['First reference (example).', 'Second reference (example).'], $abstract->references);
        $this->assertSame(12, $abstract->book_page);
        $this->assertSame(5, $abstract->position);
        $this->assertNull($abstract->ref);
        $this->assertSame(['abstract:created:'.$abstract->id], $this->log());
        $this->assertSame($this->team->id, ContentLog::first()->actor_id);
    }

    public function test_the_new_form_suggests_the_next_position(): void
    {
        $this->team()->get(self::BASE.'/new')->assertOk()->assertSee('name="position"', false)->assertSee('value="1"', false);
        $this->make(['position' => 7]);
        $this->make(['position' => 3]);

        $this->team()->get(self::BASE.'/new')->assertSee('value="8"', false)
            ->assertSee('Add as a draft')->assertSee('The byline with institutions, as in the book.')->assertSee('The order in the book.')
            ->assertSee('Separated by commas.')->assertSee('A section without a heading is added to the one before it as a new paragraph.');
    }

    public function test_editing_saves_the_fields_keeps_ref_status_and_recording_fields_and_logs_edited(): void
    {
        $abstract = ConferenceAbstract::factory()->for($this->conference)->published()->withRecording()->agreed()->withTranscript()->create(['ref' => 'import-key-1']);
        $recording = $abstract->only(ConferenceAbstract::RECORDING_FIELDS);

        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload(['title' => 'A new invented title']))
            ->assertRedirect(self::BASE.'/'.$abstract->id)->assertSessionHas('status', 'Saved.');

        $fresh = $abstract->fresh();
        $this->assertSame('A new invented title', $fresh->title);
        $this->assertSame('import-key-1', $fresh->ref);
        $this->assertSame('published', $fresh->status);
        $this->assertEquals($recording, $fresh->only(ConferenceAbstract::RECORDING_FIELDS));
        $this->assertSame(['abstract:edited:'.$abstract->id], $this->log());
        // Pressing Save without a change writes a line too.
        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload(['title' => 'A new invented title']));
        $this->assertCount(2, $this->log());
    }

    public function test_the_edit_form_shows_the_stored_values(): void
    {
        $abstract = $this->make(['title' => 'Stored invented title', 'authors' => ['One Invented', 'Two Invented'], 'keywords' => ['a', 'b'], 'book_page' => 9]);

        $this->team()->get(self::BASE.'/'.$abstract->id)->assertOk()
            ->assertSee('Stored invented title')->assertSee('One Invented')->assertSee('value="a, b"', false)->assertSee('value="9"', false)
            ->assertSee('Introduction')->assertSee('Publish')->assertSee('Hide')
            ->assertDontSee('Delete this abstract');
        $this->admin()->get(self::BASE.'/'.$abstract->id)->assertSee('Delete this abstract');
    }

    public function test_a_section_without_heading_is_joined_to_the_one_before(): void
    {
        $this->team()->post(self::BASE.'/new', self::payload(['sections' => [
            ['heading' => 'Intro', 'text' => 'First paragraph.'], ['heading' => '', 'text' => 'Second paragraph.'],
            ['heading' => 'Methods', 'text' => 'Third.'], ['heading' => 'Skipped', 'text' => ''],
        ]]))->assertSessionHasNoErrors();

        $this->assertSame([['heading' => 'Intro', 'text' => "First paragraph.\n\nSecond paragraph."], ['heading' => 'Methods', 'text' => 'Third.']], ConferenceAbstract::firstOrFail()->sections);
    }

    public function test_required_fields_are_refused_with_errors_on_their_fields(): void
    {
        $this->team()->from(self::BASE.'/new')->post(self::BASE.'/new', ['sections' => [['heading' => 'H', 'text' => '']]])
            ->assertRedirect(self::BASE.'/new')
            ->assertSessionHasErrors(['title', 'byline', 'format', 'position', 'sections.0.text']);

        $this->assertSame(0, ConferenceAbstract::count());
        $this->assertSame([], $this->log());
        $this->team()->get(self::BASE.'/new')->assertOk();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function tooLong(): array
    {
        $names = fn (int $n, int $len = 5) => implode("\n", array_map(fn ($i) => str_pad((string) $i, $len, 'n'), range(1, $n)));
        $keywords = fn (int $n) => implode(',', array_map(fn ($i) => 'kw'.$i, range(1, $n)));
        $sections = fn (int $n) => array_map(fn ($i) => ['heading' => 'Heading '.$i, 'text' => 'Text '.$i], range(1, $n));

        return [
            'title 401' => [['title' => str_repeat('t', 401)], 'title'],
            'byline 1001' => [['byline' => str_repeat('b', 1001)], 'byline'],
            '31 names' => [['author_names' => $names(31)], 'author_names'],
            'a name of 121' => [['author_names' => str_repeat('n', 121)], 'author_names'],
            '11 keywords' => [['keywords' => $keywords(11)], 'keywords'],
            'a keyword of 61' => [['keywords' => str_repeat('k', 61)], 'keywords'],
            '81 references' => [['references' => $names(81)], 'references'],
            'a reference of 1001' => [['references' => str_repeat('r', 1001)], 'references'],
            '11 sections' => [['sections' => $sections(11)], 'sections'],
            'heading 121' => [['sections' => [['heading' => str_repeat('h', 121), 'text' => 'Text']]], 'sections.0.heading'],
            'text 6001' => [['sections' => [['heading' => 'H', 'text' => str_repeat('x', 6001)]]], 'sections.0.text'],
            'joined text over 6000' => [['sections' => [['heading' => 'H', 'text' => str_repeat('x', 4000)], ['heading' => '', 'text' => str_repeat('y', 3000)]]], 'sections'],
            'unknown format' => [['format' => 'keynote'], 'format'],
            'page 0' => [['book_page' => '0'], 'book_page'],
            'page 2001' => [['book_page' => '2001'], 'book_page'],
            'page text' => [['book_page' => 'abc'], 'book_page'],
            'negative position' => [['position' => '-1'], 'position'],
            'position 100001' => [['position' => '100001'], 'position'],
            'position text' => [['position' => 'abc'], 'position'],
        ];
    }

    /** @param  array<string, mixed>  $override */
    #[DataProvider('tooLong')]
    public function test_field_limits_are_refused(array $override, string $field): void
    {
        $abstract = $this->make(['title' => 'Untouched invented title']);

        $this->team()->post(self::BASE.'/new', self::payload($override))->assertSessionHasErrors($field);
        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload($override))->assertSessionHasErrors($field);

        $this->assertSame(1, ConferenceAbstract::count());
        $this->assertSame('Untouched invented title', $abstract->fresh()->title);
        $this->assertSame([], $this->log());
    }

    public function test_values_at_the_limits_are_accepted(): void
    {
        $names = implode("\n", array_map(fn ($i) => str_pad((string) $i, 120, 'n'), range(1, 30)));
        $references = implode("\n", array_map(fn ($i) => str_pad((string) $i, 1000, 'r'), range(1, 80)));
        $keywords = implode(',', array_map(fn ($i) => str_pad((string) $i, 60, 'k'), range(1, 10)));
        $sections = array_map(fn ($i) => ['heading' => str_pad((string) $i, 120, 'h'), 'text' => str_repeat('x', 6000)], range(1, 10));

        $this->team()->post(self::BASE.'/new', self::payload([
            'title' => str_repeat('t', 400), 'byline' => str_repeat('b', 1000), 'author_names' => $names, 'references' => $references,
            'keywords' => $keywords, 'sections' => $sections, 'book_page' => '2000', 'position' => '100000',
        ]))->assertSessionHasNoErrors();

        $abstract = ConferenceAbstract::firstOrFail();
        $this->assertCount(30, $abstract->authors);
        $this->assertCount(80, $abstract->references);
        $this->assertCount(10, $abstract->keywords);
        $this->assertCount(10, $abstract->sections);
        $this->assertSame(2000, $abstract->book_page);
    }

    public function test_status_and_recording_fields_cannot_be_set_through_the_form(): void
    {
        $other = Conference::factory()->upcoming()->create(['slug' => 'ernc27']);
        $abstract = $this->make(['ref' => 'import-key-2']);

        $extra = ['status' => 'published', 'recording_id' => 'abcdefghijk', 'recording_provider' => 'youtube', 'recording_agreed' => '1', 'ref' => 'changed', 'conference_id' => $other->id, 'id' => 999];
        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload($extra))->assertSessionHasNoErrors();
        $this->team()->post(self::BASE.'/new', self::payload($extra))->assertSessionHasNoErrors();

        $fresh = $abstract->fresh();
        $this->assertSame('draft', $fresh->status);
        $this->assertSame('import-key-2', $fresh->ref);
        $this->assertSame($this->conference->id, $fresh->conference_id);
        $this->assertNull($fresh->recording_id);
        $this->assertFalse($fresh->recording_agreed);
        $new = ConferenceAbstract::where('id', '!=', $abstract->id)->firstOrFail();
        $this->assertSame('draft', $new->status);
        $this->assertSame($this->conference->id, $new->conference_id);
        $this->assertNull($new->ref);
        $this->assertNull($new->recording_id);
        $this->assertNotSame(999, $new->id);
    }

    public function test_renaming_a_recorded_abstract_to_a_withheld_title_is_refused_on_the_title_field(): void
    {
        $abstract = ConferenceAbstract::factory()->for($this->conference)->withRecording()->agreed()->create(['title' => 'A recorded invented talk']);

        $this->team()->from(self::BASE.'/'.$abstract->id)->put(self::BASE.'/'.$abstract->id, self::payload(['title' => self::WITHHELD]))
            ->assertRedirect(self::BASE.'/'.$abstract->id)
            ->assertSessionHasErrors(['title' => WithheldTalks::RECORDING_MESSAGE]);

        $this->assertSame('A recorded invented talk', $abstract->fresh()->title);
        $this->assertSame([], $this->log());
    }

    public function test_a_withheld_title_without_recording_is_added_edited_and_published(): void
    {
        $this->team()->post(self::BASE.'/new', self::payload(['title' => self::WITHHELD.': an invented subtitle']))->assertSessionHasNoErrors();
        $abstract = ConferenceAbstract::firstOrFail();

        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload(['title' => self::WITHHELD, 'byline' => 'Changed Invented (example)']))->assertSessionHasNoErrors();
        $this->team()->post(self::BASE.'/'.$abstract->id.'/publish')->assertSessionHasNoErrors()->assertSessionHas('status', 'Published.');

        $this->assertTrue($abstract->fresh()->isPublic());
        $this->assertCount(3, $this->log());
    }

    public function test_publishing_a_draft_or_hidden_abstract_makes_it_public_and_logs_published(): void
    {
        $draft = $this->make();
        $hidden = $this->make(['status' => 'hidden']);

        $this->team()->post(self::BASE.'/'.$draft->id.'/publish')->assertRedirect(self::BASE.'/'.$draft->id)->assertSessionHas('status', 'Published.');
        $this->team()->post(self::BASE.'/'.$hidden->id.'/publish')->assertRedirect();

        $this->assertSame(2, ConferenceAbstract::public()->count());
        $this->assertSame(['abstract:published:'.$draft->id, 'abstract:published:'.$hidden->id], $this->log());
    }

    public function test_publishing_twice_changes_nothing_and_logs_once(): void
    {
        $abstract = $this->make();

        $this->team()->post(self::BASE.'/'.$abstract->id.'/publish');
        $this->team()->post(self::BASE.'/'.$abstract->id.'/publish')->assertSessionHas('status', 'This abstract is public already.');

        $this->assertCount(1, $this->log());
    }

    public function test_publishing_a_withheld_row_written_past_the_model_with_a_recording_is_refused_with_the_message(): void
    {
        $abstract = $this->make(['title' => self::WITHHELD]);
        $this->recordPastTheModel($abstract);

        $this->team()->post(self::BASE.'/'.$abstract->id.'/publish')
            ->assertRedirect(self::BASE.'/'.$abstract->id)
            ->assertSessionHasErrors(['title' => WithheldTalks::RECORDING_MESSAGE]);

        $this->assertSame('draft', $abstract->fresh()->status);
        $this->assertSame([], $this->log());
    }

    public function test_hiding_takes_the_abstract_out_of_public_at_once_and_logs_hidden(): void
    {
        $abstract = $this->make(['status' => 'published']);
        $this->assertTrue($abstract->fresh()->isPublic());

        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide')->assertRedirect()
            ->assertSessionHas('status', 'Hidden. The abstract is no longer on the conference pages.');

        $fresh = $abstract->fresh();
        $this->assertSame('hidden', $fresh->status);
        $this->assertFalse($fresh->isPublic());
        $this->assertSame(0, ConferenceAbstract::public()->count());
        $this->assertSame(['abstract:hidden:'.$abstract->id], $this->log());
        $again = $this->make(['status' => 'published']);
        $this->team()->get(self::BASE.'/'.$again->id)->assertOk()->assertSee('The abstract disappears from the conference pages at once. Nothing is deleted.', false);
    }

    public function test_hiding_twice_changes_nothing_and_logs_once(): void
    {
        $abstract = $this->make(['status' => 'published']);

        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide');
        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide')->assertSessionHas('status', 'This abstract is hidden already.');

        $this->assertCount(1, $this->log());
    }

    public function test_hiding_a_draft_works(): void
    {
        $abstract = $this->make();

        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide');

        $this->assertSame('hidden', $abstract->fresh()->status);
    }

    public function test_hiding_a_withheld_row_written_past_the_model_succeeds_and_clears_its_recording_fields(): void
    {
        $abstract = $this->make(['title' => self::WITHHELD, 'status' => 'published']);
        $this->recordPastTheModel($abstract);

        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide')->assertSessionHasNoErrors();

        $fresh = $abstract->fresh();
        $this->assertSame('hidden', $fresh->status);
        foreach (ConferenceAbstract::RECORDING_FIELDS as $field) {
            $this->assertEmpty($fresh->{$field}, $field);
        }
        $this->assertSame(['abstract:hidden:'.$abstract->id], $this->log());
    }

    public function test_publish_all_drafts_confirmation_names_the_count_and_without_drafts_offers_no_button(): void
    {
        $this->team()->get(self::BASE.'/publish-drafts')->assertOk()->assertSee('There are no drafts to publish.')->assertDontSee('name="count"', false);

        $this->make();
        $this->make();
        $this->make(['status' => 'hidden']);

        $this->team()->get(self::BASE.'/publish-drafts')->assertOk()
            ->assertSee('Publish all 2 drafts of ERNC26?')
            ->assertSee('They show on the conference pages at once. Hidden abstracts stay hidden.')
            ->assertSee('name="count" value="2"', false)
            ->assertSee('Publish 2 drafts');
    }

    public function test_publish_all_drafts_publishes_only_drafts_of_this_conference_and_never_hidden_ones(): void
    {
        $a = $this->make();
        $b = $this->make();
        $hidden = $this->make(['status' => 'hidden']);
        $published = $this->make(['status' => 'published']);
        $foreign = ConferenceAbstract::factory()->for(Conference::factory()->upcoming()->create(['slug' => 'ernc27']))->create();

        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 2])->assertRedirect(self::BASE)->assertSessionHas('status', 'Published 2 abstracts.');

        $this->assertSame('published', $a->fresh()->status);
        $this->assertSame('published', $b->fresh()->status);
        $this->assertSame('hidden', $hidden->fresh()->status);
        $this->assertSame('published', $published->fresh()->status);
        $this->assertSame('draft', $foreign->fresh()->status);
        $this->assertSame(['abstract:published:'.$a->id, 'abstract:published:'.$b->id], $this->log());
    }

    public function test_publish_all_drafts_saves_each_abstract_through_the_model(): void
    {
        $this->make();
        $this->make();
        $this->make();
        $saves = 0;
        Event::listen('eloquent.saving: '.ConferenceAbstract::class, function () use (&$saves): void {
            $saves++;
        });

        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 3])->assertSessionHas('status', 'Published 3 abstracts.');

        $this->assertSame(3, $saves);
        $this->assertCount(3, $this->log());
    }

    public function test_publish_all_drafts_is_refused_when_the_count_changed(): void
    {
        $a = $this->make();
        $this->make();

        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 1])->assertRedirect(self::BASE)
            ->assertSessionHas('status', 'The number of drafts changed since you opened the page. Check the list and try again.');
        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 5]);
        $this->team()->post(self::BASE.'/publish-drafts')->assertSessionHasErrors('count');
        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 'abc'])->assertSessionHasErrors('count');

        $this->assertSame('draft', $a->fresh()->status);
        $this->assertSame(0, ConferenceAbstract::where('status', 'published')->count());
        $this->assertSame([], $this->log());
    }

    public function test_publish_all_drafts_with_no_drafts_says_so(): void
    {
        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 0])->assertSessionHas('status', 'There are no drafts to publish.');
        $this->assertSame([], $this->log());
    }

    public function test_publish_all_drafts_skips_a_withheld_row_with_a_recording_and_says_so(): void
    {
        $ok = $this->make();
        $bad = $this->make(['title' => self::WITHHELD]);
        $this->recordPastTheModel($bad);

        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 2])
            ->assertSessionHas('status', 'Published 1 abstract. 1 could not be published: '.WithheldTalks::RECORDING_MESSAGE);

        $this->assertSame('published', $ok->fresh()->status);
        $this->assertSame('draft', $bad->fresh()->status);
        $this->assertSame(['abstract:published:'.$ok->id], $this->log());
    }

    public function test_the_delete_page_shows_the_warning_text(): void
    {
        $abstract = $this->make(['title' => 'An invented <b>title</b>']);

        $this->admin()->get(self::BASE.'/'.$abstract->id.'/delete')->assertOk()
            ->assertSee('Delete this abstract?')
            ->assertSee('An invented &lt;b&gt;title&lt;/b&gt;', false)
            ->assertSee('Its page, its place in the program and its recording link are removed. Members who had it in their agenda lose it. Author claims and their links go with it. This cannot be undone.');
    }

    public function test_deleting_removes_the_abstract_and_logs_deleted(): void
    {
        $abstract = $this->make();
        $keep = $this->make();

        $this->admin()->delete(self::BASE.'/'.$abstract->id)->assertRedirect(self::BASE)->assertSessionHas('status', 'The abstract is deleted.');

        $this->assertDatabaseMissing('conference_abstracts', ['id' => $abstract->id]);
        $this->assertDatabaseHas('conference_abstracts', ['id' => $keep->id]);
        $this->assertSame(['abstract:deleted:'.$abstract->id], $this->log());
    }

    public function test_a_withheld_row_written_past_the_model_can_be_deleted(): void
    {
        $abstract = $this->make(['title' => self::WITHHELD]);
        $this->recordPastTheModel($abstract);

        $this->admin()->delete(self::BASE.'/'.$abstract->id)->assertRedirect(self::BASE);

        $this->assertDatabaseMissing('conference_abstracts', ['id' => $abstract->id]);
    }

    public function test_every_log_line_holds_ids_only(): void
    {
        $this->team()->post(self::BASE.'/new', self::payload(['title' => 'A secret invented title', 'byline' => 'A secret invented byline', 'author_names' => 'Secret Invented Name']));
        $abstract = ConferenceAbstract::firstOrFail();
        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload(['title' => 'A secret invented title', 'byline' => 'A secret invented byline']));
        $this->team()->post(self::BASE.'/'.$abstract->id.'/publish');
        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide');
        $this->admin()->delete(self::BASE.'/'.$abstract->id);

        $dump = json_encode(ContentLog::all()->toArray());
        $this->assertCount(5, ContentLog::all());
        foreach (['secret', 'Secret', 'invented'] as $word) {
            $this->assertStringNotContainsString($word, $dump);
        }
        $lines = ContentLog::orderBy('id')->get()->map(fn ($row) => LogLines::describe('content', $row))->all();
        $id = $abstract->id;
        $this->assertSame(['Created abstract '.$id, 'Edited abstract '.$id, 'Published abstract '.$id, 'Hid abstract '.$id, 'Deleted abstract '.$id], $lines);
    }

    public function test_text_with_markup_shows_as_text_in_the_list_and_the_form(): void
    {
        $abstract = $this->make([
            'title' => '<script>alert("title")</script>', 'byline' => '<img src=x onerror=alert(1)> (example)',
            'authors' => ['<b>Name</b>'], 'keywords' => ['<i>kw</i>'], 'book_page' => null,
            'sections' => [['heading' => '<u>H</u>', 'text' => '<script>alert("text")</script>']],
        ]);

        foreach ([self::BASE, self::BASE.'/'.$abstract->id] as $address) {
            $body = $this->team()->get($address)->assertOk()->getContent();
            $this->assertStringNotContainsString('<script>alert(', $body);
            $this->assertStringNotContainsString('<img src=x', $body);
            $this->assertStringNotContainsString('<b>Name</b>', $body);
            $this->assertStringContainsString('&lt;script&gt;alert(&quot;title&quot;)&lt;/script&gt;', $body);
        }
    }

    public function test_the_flash_messages_hold_no_title(): void
    {
        $title = 'A flashy invented title';
        $this->team()->post(self::BASE.'/new', self::payload(['title' => $title]))->assertSessionMissing('errors');
        $abstract = ConferenceAbstract::firstOrFail();
        $flash = [session('status')];
        $this->team()->put(self::BASE.'/'.$abstract->id, self::payload(['title' => $title]));
        $flash[] = session('status');
        $this->team()->post(self::BASE.'/'.$abstract->id.'/publish');
        $flash[] = session('status');
        $this->team()->post(self::BASE.'/'.$abstract->id.'/hide');
        $flash[] = session('status');
        $this->team()->post(self::BASE.'/publish-drafts', ['count' => 0]);
        $flash[] = session('status');
        $this->admin()->delete(self::BASE.'/'.$abstract->id);
        $flash[] = session('status');

        $this->assertCount(6, array_filter($flash));
        foreach ($flash as $text) {
            $this->assertStringNotContainsString('flashy', $text);
        }
    }

    public function test_the_sub_navigation_shows_details_and_abstracts(): void
    {
        $abstract = $this->make();

        $this->team()->get('/admin/conference/ernc26')->assertOk()
            ->assertSee('aria-label="Conference ERNC26"', false)->assertSee('Details')->assertSee('Abstracts (1)');
        $this->team()->get(self::BASE)->assertSee('aria-current="page">Abstracts (1)', false);
        $this->team()->get(self::BASE.'/'.$abstract->id)->assertSee('Abstracts (1)');
    }

    /** R4-40: a page from before somebody else saved cannot write the old text back, also not on the second press. */
    public function test_an_old_page_is_refused_and_changes_nothing(): void
    {
        $abstract = $this->make();
        $url = self::BASE.'/'.$abstract->id;
        $page = $this->team()->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{64})"/', $page, $m));
        $this->team()->put($url, self::payload(['title' => 'Corrected by a colleague', 'seen' => $m[1]]))->assertSessionHasNoErrors();

        $old = self::payload(['title' => 'The old text', 'seen' => $m[1]]);
        $again = $this->team()->from($url)->followingRedirects()->put($url, $old)->assertOk()
            ->assertSee(SeenStamp::STALE)->assertSee('The old text')->getContent();
        $this->assertStringContainsString('name="seen" value="'.$m[1].'"', $again);
        $this->team()->put($url, $old)->assertSessionHasErrors('seen');
        $this->team()->put($url, self::payload(['seen' => ['x']]))->assertSessionHasErrors('seen');

        $this->assertSame('Corrected by a colleague', $abstract->fresh()->title);
        $this->assertSame(1, ContentLog::where('action', ContentLog::EDITED)->count());
    }
}
