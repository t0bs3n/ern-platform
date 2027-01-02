<?php

namespace Tests\Feature\Database;

use App\Database\Citation;
use App\Enums\Role;
use App\Http\Requests\Admin\DatabaseEntryRequest;
use App\Mail\SavedSearchDigest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-06: the abstract of the publication itself. Shown to signed-in members only, searched by everyone, never shown to others. */
class PublicationAbstractTest extends TestCase
{
    // DatabaseMigrations, not RefreshDatabase: MySQL's and MariaDB's full-text index does not see rows of an open
    // transaction (as in SearchTest), and one test searches a word that is only in the abstract.
    use DatabaseMigrations;

    private const FIRST = 'Zebrafish heartbeat findings of the invented sample.';

    private const SECOND = 'A second paragraph about quokka tracking.';

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = Publication::factory()->create([
            'title' => 'Esports psychology and stress', 'authors' => 'Scholz, T. M., & Brandt, L.', 'year' => 2022, 'type' => 'article',
            'venue' => 'Journal of Invented Studies, 3(1)', 'doi' => '10.9999/stress', 'summary' => 'Stress among players.',
            'abstract' => self::FIRST."\n\n".self::SECOND, 'added_at' => '2026-10-26 09:00',
        ]);
    }

    private function nonMember(): User
    {
        $user = User::factory()->create();
        $user->roles()->delete();

        return $user;
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        return $override + [
            'type' => 'article', 'title' => 'Esports psychology and stress', 'authors' => 'Scholz, T. M., & Brandt, L.',
            'year' => '2022', 'venue' => 'Journal of Invented Studies, 3(1)', 'doi' => '10.9999/stress', 'url' => '',
            'language' => 'en', 'topic' => 'Psychology', 'open_access' => '1', 'summary' => 'Stress among players.',
            'abstract' => self::FIRST,
        ];
    }

    public function test_a_member_sees_the_abstract_in_paragraphs_under_its_heading(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/database/scholz-2022')->assertOk()
            ->assertSee('Abstract from the publication')
            ->assertSee('<p>'.self::FIRST.'</p>', false)
            ->assertSee('<p>'.self::SECOND.'</p>', false)
            ->getContent();

        $this->assertLessThan(strpos($html, 'Cite this publication'), strpos($html, 'Abstract from the publication'));
        $this->assertGreaterThan(strpos($html, 'Stress among players.'), strpos($html, 'Abstract from the publication'));
    }

    public function test_the_abstract_is_escaped(): void
    {
        $this->entry->update(['abstract' => 'Text with <b>tags</b> & "quotes"']);

        $this->actingAs(User::factory()->create())->get('/database/scholz-2022')
            ->assertSee('Text with &lt;b&gt;tags&lt;/b&gt; &amp; &quot;quotes&quot;', false)
            ->assertDontSee('<b>tags</b>', false);
    }

    public function test_a_guest_and_a_signed_in_non_member_see_nothing_of_it(): void
    {
        foreach ([null, $this->nonMember()] as $user) {
            $response = $user ? $this->actingAs($user)->get('/database/scholz-2022') : $this->get('/database/scholz-2022');
            $response->assertOk()->assertSee('Stress among players.')
                ->assertDontSee('Abstract from the publication')
                ->assertDontSee('Zebrafish')->assertDontSee('quokka');
        }
    }

    public function test_an_entry_without_an_abstract_has_no_heading_for_a_member(): void
    {
        $this->entry->update(['abstract' => null]);

        $this->actingAs(User::factory()->create())->get('/database/scholz-2022')->assertOk()->assertDontSee('Abstract from the publication');
    }

    public function test_the_abstract_is_in_no_citation_no_description_and_no_data_block(): void
    {
        $html = (string) $this->actingAs(User::factory()->create())->get('/database/scholz-2022')->getContent();

        $this->assertSame(1, substr_count($html, 'Zebrafish'), 'Only the one block of the page holds the abstract.');
        $this->assertDoesNotMatchRegularExpression('/<meta[^>]+description[^>]+Zebrafish/i', $html);
        $this->assertStringNotContainsString('application/ld+json', $html);
        $this->assertStringNotContainsString('Zebrafish', Citation::apa($this->entry));
        $this->assertStringNotContainsString('Zebrafish', Citation::bibtex($this->entry));
    }

    public function test_the_abstract_never_leaves_through_json_or_arrays(): void
    {
        $this->assertArrayNotHasKey('abstract', $this->entry->toArray());
        $this->assertStringNotContainsString('Zebrafish', $this->entry->toJson());
        $this->assertArrayNotHasKey('abstract', Publication::query()->get()->toArray()[0]);
        $this->assertSame(self::FIRST."\n\n".self::SECOND, $this->entry->abstract);
    }

    public function test_the_abstract_is_not_in_the_feed_the_search_page_or_the_list_row(): void
    {
        $this->get('/feed/database.xml')->assertOk()->assertSee('Esports psychology and stress')->assertDontSee('Zebrafish');
        $this->actingAs(User::factory()->create())->get('/database')->assertOk()->assertSee('Esports psychology and stress')->assertDontSee('Zebrafish');
    }

    /** R1-95: the list leads members to the abstract, only where there is one, and tells guests nothing of it. */
    public function test_the_list_has_a_button_to_the_abstract_for_members_only_and_only_where_there_is_one(): void
    {
        Publication::factory()->create(['title' => 'Entry without one (example)', 'abstract' => null]);
        $address = url('/database/'.$this->entry->slug).'#abstract';

        $html = $this->actingAs(User::factory()->create())->get('/database')->assertOk()->assertSee('Entry without one (example)')->getContent();
        $this->assertSame(1, substr_count($html, 'Read the abstract'));
        $this->assertStringContainsString('href="'.$address.'"', $html);
        $this->get('/database/'.$this->entry->slug)->assertOk()->assertSee('id="abstract"', false);

        $this->actingAs($this->nonMember())->get('/database')->assertOk()->assertDontSee('Read the abstract');
        $this->app->make('auth')->forgetGuards();
        $this->get('/database')->assertOk()->assertSee('Esports psychology and stress')->assertDontSee('Read the abstract')->assertDontSee('#abstract');
    }

    public function test_a_reading_list_has_the_button_for_members_only_too(): void
    {
        $list = new ReadingList(['slug' => 'basics', 'name' => 'Basics', 'note' => 'N.', 'order' => ReadingList::NEWEST_FIRST]);
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $list->publications()->attach($this->entry->id);

        $this->actingAs(User::factory()->create())->get('/database/lists/basics')->assertOk()->assertSee('Read the abstract')->assertDontSee('Zebrafish');
        $this->actingAs($this->nonMember())->get('/database/lists/basics')->assertOk()->assertDontSee('Read the abstract');
        $this->app->make('auth')->forgetGuards();
        $this->get('/database/lists/basics')->assertOk()->assertSee('Esports psychology and stress')->assertDontSee('Read the abstract');
    }

    public function test_the_abstract_is_not_in_the_digest_e_mail(): void
    {
        $this->assertStringNotContainsString('abstract', strtolower(File::get(base_path('app/Database/SearchDigestSender.php'))));
        $entry = ['title' => $this->entry->title, 'url' => 'https://ern.test/database/scholz-2022', 'authors' => $this->entry->authors, 'year' => 2022, 'type' => $this->entry->typeLabel()];
        $mail = new SavedSearchDigest(1, [['label' => 'Everything', 'searchUrl' => 'https://ern.test/database', 'entries' => [$entry], 'more' => 0]], 'https://ern.test/stop', 'https://ern.test/saved');

        $this->assertStringNotContainsString('Zebrafish', $mail->render());
        $this->assertStringNotContainsString('Zebrafish', $mail->plain());
    }

    public function test_a_word_only_in_the_abstract_finds_the_entry_for_a_guest_without_showing_it(): void
    {
        Publication::factory()->create(['title' => 'Another invented study', 'summary' => null, 'abstract' => null]);

        $this->get('/database?q=zebrafish')->assertOk()
            ->assertSee('Esports psychology and stress')->assertDontSee('Another invented study')
            ->assertDontSee('Zebrafish')->assertDontSee('<mark>', false);
        $this->get('/database?q=quokka+stress')->assertSee('Esports psychology and stress');
        $this->get('/database?q=nonexistentword')->assertDontSee('Esports psychology and stress');
    }

    public function test_the_database_lead_edits_the_abstract_and_a_line_is_written(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();

        $this->actingAs($lead)->get('/admin/database/entries/'.$this->entry->id)->assertOk()
            ->assertSee('Abstract from the publication')
            ->assertSee('From the publication. Shown to signed-in members only. Plain text, at most 10,000 characters.');
        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => 'A new abstract.']))
            ->assertRedirect('/admin/database/entries/'.$this->entry->id);

        $this->assertSame('A new abstract.', $this->entry->fresh()->abstract);
        $this->assertSame(1, DatabaseLog::where('action', DatabaseLog::EDITED)->where('publication_id', $this->entry->id)->count());
    }

    public function test_an_empty_abstract_is_stored_as_nothing(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();

        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => '']))->assertSessionHasNoErrors();

        $this->assertNull($this->entry->fresh()->abstract);
    }

    public function test_more_than_ten_thousand_characters_are_refused_with_a_message(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();

        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => str_repeat('a', 10001)]))
            ->assertSessionHasErrors(['abstract' => 'Keep the abstract to 10,000 characters.']);
        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => str_repeat('a', 10000)]))
            ->assertSessionHasNoErrors();
    }

    /** @return array<string, array{string}> */
    public static function others(): array
    {
        return ['member' => ['member'], 'editor' => ['editor'], 'reviewer' => ['reviewer']];
    }

    #[DataProvider('others')]
    public function test_other_roles_cannot_post_the_abstract_and_a_guest_is_sent_to_sign_in(string $who): void
    {
        $user = match ($who) {
            'member' => User::factory()->create(),
            'editor' => User::factory()->withRoles(Role::Editor)->create(),
            'reviewer' => User::factory()->withRoles(Role::Reviewer)->create(),
        };

        $this->actingAs($user)->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => 'Changed']))->assertForbidden();
        $this->assertStringContainsString('Zebrafish', (string) $this->entry->fresh()->abstract);

        auth()->logout();
        $this->put('/admin/database/entries/'.$this->entry->id, $this->form(['abstract' => 'Changed']))->assertRedirect('/members/sign-in');
    }

    public function test_the_queue_form_has_no_abstract_field(): void
    {
        $this->assertArrayNotHasKey('abstract', DatabaseEntryRequest::fieldRules(null, false));
        $this->assertArrayHasKey('abstract', DatabaseEntryRequest::fieldRules(null));
    }
}
