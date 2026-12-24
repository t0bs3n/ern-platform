<?php

namespace Tests\Feature\Admin;

use App\Atlas\Countries;
use App\Atlas\Topics;
use App\Enums\Role;
use App\Http\Controllers\Admin\DatabaseAdminController;
use App\Models\Publication;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/** R9-05: topics, themes, method and countries of an entry in the Database tab. */
class DatabaseTopicsTest extends TestCase
{
    use RefreshDatabase;

    private const FORM = [
        'type' => 'article', 'title' => 'An invented study', 'authors' => 'Example, A.', 'year' => '2024', 'venue' => 'Invented Journal (example)',
        'doi' => '', 'url' => '', 'language' => 'en', 'open_access' => '0', 'summary' => '', 'abstract' => '', 'keywords' => '',
    ];

    private const SORTED = ['topics' => ['', 'mental-health', 'toxicity'], 'themes' => ['', 'burnout', 'dota-2'], 'method' => 'survey', 'countries' => 'kr, DE; de'];

    private User $lead;

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $this->entry = Publication::factory()->create(['title' => 'An invented study']);
    }

    /** @param  array<string, mixed>  $data */
    private function saveForm(array $data)
    {
        return $this->actingAs($this->lead)->from($this->url())->put($this->url(), $data + self::FORM);
    }

    private function url(): string
    {
        return '/admin/database/entries/'.$this->entry->id;
    }

    /** @return array<mixed> */
    private function sorted(?Publication $entry = null): array
    {
        $entry = ($entry ?? $this->entry)->fresh();
        $themes = $entry->themeKeys();
        $codes = $entry->countryCodes();
        sort($themes);
        sort($codes);

        return [$entry->topicKeys(), $themes, $entry->method, $codes];
    }

    public function test_the_editor_saves_all_four_kinds_and_shows_the_country_names(): void
    {
        $this->saveForm(self::SORTED)->assertSessionHasNoErrors();

        $this->assertSame([['mental-health', 'toxicity'], ['burnout', 'dota-2'], 'survey', ['DE', 'KR']], $this->sorted());
        $page = (string) $this->get($this->url())->assertOk()->assertSee('Topics (up to three)')->assertSee('Themes (up to twelve)')
            ->assertSee('Germany')->assertSee('South Korea')->assertSee('Games and genres (1 chosen)')->getContent();
        $this->assertSame(1, preg_match('/id="f-topic-mental-health"[^>]* checked/', $page));
        $this->assertSame(1, preg_match('/id="f-theme-burnout"[^>]* checked/', $page));
        $this->assertSame(4, substr_count($page, ' checked>'));
        $this->assertSame(20, substr_count($page, 'id="f-topic-'));
        $this->assertSame(count(Topics::themeKeys()), substr_count($page, 'id="f-theme-'));
    }

    public function test_adding_an_entry_saves_all_four_kinds(): void
    {
        $this->actingAs($this->lead)->get('/admin/database/entries/new')->assertOk()->assertSee('id="f-topic-mental-health"', false);
        $this->post(route('admin.database.store'), ['title' => 'Another invented study'] + self::SORTED + self::FORM)->assertSessionHasNoErrors();

        $this->assertSame([['mental-health', 'toxicity'], ['burnout', 'dota-2'], 'survey', ['DE', 'KR']], $this->sorted(Publication::where('title', 'Another invented study')->sole()));
    }

    public function test_unticking_everything_empties_and_a_form_without_the_fields_leaves_them_alone(): void
    {
        $this->saveForm(self::SORTED);
        $before = $this->sorted();
        $this->saveForm([])->assertSessionHasNoErrors();
        $this->assertSame($before, $this->sorted());

        $this->saveForm(['topics' => [''], 'themes' => [''], 'method' => '', 'countries' => ''])->assertSessionHasNoErrors();
        $this->assertSame([[], [], null, []], $this->sorted());
    }

    public function test_too_many_are_refused(): void
    {
        $this->saveForm(['topics' => array_slice(Topics::keys(), 0, 4)])->assertSessionHasErrors(['topics' => 'Choose at most three topics.']);
        $this->saveForm(['themes' => array_slice(Topics::themeKeys(), 0, 13)])->assertSessionHasErrors(['themes' => 'Choose at most twelve themes.']);
        $this->saveForm(['countries' => implode(',', array_slice(Countries::codes(), 0, 21))])->assertSessionHasErrors(['countries' => 'Enter at most 20 countries.']);
        $this->saveForm(['countries' => str_repeat('DE, ', 60)])->assertSessionHasErrors(['countries' => 'This is too long.']);
        $this->assertSame([[], [], null, []], $this->sorted());
    }

    public function test_unknown_keys_an_earlier_name_and_forged_lists_are_refused_without_an_error_page(): void
    {
        foreach (['topics', 'themes'] as $field) {
            foreach ([['nothing'], ['Psychology'], ['Mental-Health'], [['mental-health']], ['a' => ['b' => 'c'], 'x' => 'burnout'], 'mental-health', [7]] as $value) {
                $this->saveForm([$field => $value])->assertSessionHasErrors([$field => 'Please choose from the list.']);
                $this->followingRedirects();
                $this->saveForm([$field => $value])->assertOk()->assertSee('Please choose from the list.');
            }
        }
        $this->saveForm(['method' => 'guessing'])->assertSessionHasErrors(['method' => 'Please choose one.']);
        $this->saveForm(['method' => ['survey']])->assertSessionHasErrors('method');
        $this->followingRedirects();
        $this->saveForm(['countries' => ['DE'], 'method' => ['survey']])->assertOk();
        $this->saveForm(['countries' => 'DE, UK, <b>'])->assertSessionHasErrors(['countries' => 'Not a country code: UK, <B>. Use two-letter codes, for example DE, KR, US.']);
        $this->followingRedirects();
        $this->saveForm(['countries' => 'UK, <b>'])->assertOk()->assertSee('Not a country code: UK, &lt;B&gt;', false)->assertDontSee('<B>', false);
        $this->assertSame([[], [], null, []], $this->sorted());
    }

    public function test_broken_bytes_in_the_countries_are_refused_and_keep_the_saved_ones(): void
    {
        $this->entry->setCountries(['DE', 'KR']);
        $this->saveForm(['countries' => "DE, KR\xff"])->assertSessionHasErrors('countries');
        $this->assertSame(['DE', 'KR'], $this->sorted()[3]);
    }

    public function test_an_empty_venue_is_refused_when_a_colleague_filled_it_meanwhile(): void
    {
        $this->entry->forceFill(['venue' => ''])->save();
        // Between the check of the form and the lock.
        Event::listen(TransactionBeginning::class, fn () => DB::table('publications')->where('id', $this->entry->id)->update(['venue' => 'Filled meanwhile (example)']));

        $this->saveForm(['venue' => '', 'title' => 'Not saved'])->assertSessionHasErrors(['venue' => 'Enter the journal, publisher or book.']);
        $this->assertSame('An invented study', $this->entry->fresh()->title);
    }

    public function test_a_refused_save_keeps_the_ticks_and_opens_their_themes(): void
    {
        $this->followingRedirects();
        $page = (string) $this->saveForm(['title' => ''] + self::SORTED)->assertOk()->assertSee('Enter the title.')->getContent();

        $this->assertSame(1, preg_match('/id="f-topic-toxicity"[^>]* checked/', $page));
        $this->assertSame(1, preg_match('/id="f-theme-burnout"[^>]* checked/', $page));
        $this->assertSame(2, preg_match_all('/<details class="x-details" +open/', $page));
        $this->assertSame([[], [], null, []], $this->sorted());
    }

    public function test_an_old_page_is_refused_after_only_the_sorting_changed(): void
    {
        foreach (['setTopics' => ['education'], 'setThemes' => ['burnout'], 'setCountries' => ['US'], 'setMethod' => 'survey'] as $set => $value) {
            $entry = $this->entry->fresh();
            $seen = SeenStamp::of($entry, DatabaseAdminController::FORM_COLUMNS, $entry->atlasStamp());
            $entry->{$set}($value);
            $entry->save();
            $this->saveForm(['seen' => $seen, 'topics' => ['mental-health']])->assertSessionHasErrors(['seen' => SeenStamp::STALE]);
        }
        $this->assertSame([['education'], ['burnout'], 'survey', ['US']], $this->sorted());

        // The page as it is now saves.
        preg_match('/name="seen" value="([0-9a-f]{64})"/', (string) $this->flushSession()->actingAs($this->lead)->get($this->url())->getContent(), $m);
        $this->saveForm(['seen' => $m[1], 'topics' => ['mental-health']])->assertSessionHasNoErrors();
        $this->assertSame(['mental-health'], $this->sorted()[0]);
    }

    /** Nine other forms use the mark without these values: open pages must stay valid over an upload. */
    public function test_the_mark_without_extra_values_is_unchanged(): void
    {
        $row = (new User)->setRawAttributes(['a' => 'First', 'b' => null, 'c' => 2027], true);

        $this->assertSame('b2d7dc07e70a69f0b663464f164ee44289fc441d00834143b7d62e42b2b15e16', SeenStamp::of($row, ['a', 'b', 'c']));
        $this->assertNotSame(SeenStamp::of($row, ['a']), SeenStamp::of($row, ['a'], [[], [], []]));
    }

    public function test_an_empty_venue_stays_allowed_only_when_it_is_empty_already(): void
    {
        $this->saveForm(['venue' => ''])->assertSessionHasErrors(['venue' => 'Enter the journal, publisher or book.']);
        $this->entry->forceFill(['venue' => ''])->save();
        $this->saveForm(['venue' => '', 'title' => 'Corrected'])->assertSessionHasNoErrors();
        $this->assertSame(['', 'Corrected'], [$this->entry->fresh()->venue, $this->entry->fresh()->title]);
    }

    public function test_the_form_cannot_set_the_earlier_topic_the_review_or_what_comes_from_the_literature_database(): void
    {
        $this->entry->forceFill(['review' => Publication::OPEN])->save();
        $this->saveForm(['topic' => 'Psychology', 'review' => 'reviewed', 'reviewed_by' => $this->lead->id, 'literature_id' => 'w1', 'citations' => 9] + self::SORTED)->assertSessionHasNoErrors();

        $entry = $this->entry->fresh();
        $this->assertSame([null, 'open', null, null, null], [$entry->topic, $entry->review, $entry->reviewed_by, $entry->literature_id, $entry->citations]);
    }

    public function test_a_guest_and_every_wrong_role_change_no_topic(): void
    {
        $this->put($this->url(), self::SORTED + self::FORM)->assertRedirect('/members/sign-in');
        foreach ([Role::Member, Role::Editor, Role::Reviewer, Role::FinalEditor, Role::LectureTeam, Role::ConferenceTeam] as $role) {
            $this->actingAs(User::factory()->withRoles($role)->create());
            $this->put($this->url(), self::SORTED + self::FORM)->assertForbidden();
            $this->post(route('admin.database.store'), self::SORTED + self::FORM)->assertForbidden();
            $this->get($this->url())->assertForbidden();
        }
        foreach (['work_topics', 'work_themes', 'work_countries'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }
}
