<?php

namespace Tests\Feature\Database;

use App\Enums\Role;
use App\Http\Requests\Admin\DatabaseEntryRequest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-27: the keywords of a publication. Shown to everyone, found by the search, changed by the database team. */
class PublicationKeywordsTest extends TestCase
{
    // DatabaseMigrations, not RefreshDatabase: the server's full-text index does not see rows of an open transaction.
    use DatabaseMigrations;

    private Publication $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->entry = Publication::factory()->create([
            'title' => 'Esports psychology and stress', 'authors' => 'Example, A., & Sample, B.', 'year' => 2022, 'type' => 'article',
            'venue' => 'Journal of Invented Studies, 3(1)', 'doi' => '10.9999/stress', 'summary' => 'Stress among players.',
            'keywords' => 'esports; zebrafishmotivation; team play', 'added_at' => '2026-10-26 09:00',
        ]);
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        return $override + [
            'type' => 'article', 'title' => 'Esports psychology and stress', 'authors' => 'Example, A., & Sample, B.',
            'year' => '2022', 'venue' => 'Journal of Invented Studies, 3(1)', 'doi' => '10.9999/stress', 'url' => '',
            'language' => 'en', 'topic' => 'Psychology', 'open_access' => '1', 'summary' => 'Stress among players.',
            'abstract' => '', 'keywords' => 'esports; zebrafishmotivation; team play',
        ];
    }

    private function lead(): User
    {
        return User::factory()->withRoles(Role::DatabaseLead)->create();
    }

    public function test_a_guest_sees_the_keywords_on_the_page(): void
    {
        $html = (string) $this->get('/database/example-2022')->assertOk()
            ->assertSee('<p class="x-small"><strong>Keywords:</strong> esports, zebrafishmotivation, team play</p>', false)
            ->getContent();

        $this->assertGreaterThan(strpos($html, 'x-item-tags'), strpos($html, 'Keywords:'));
        $this->assertLessThan(strpos($html, '<p>Stress among players.</p>'), strpos($html, 'Keywords:'));
    }

    public function test_keywords_are_escaped(): void
    {
        $this->entry->update(['keywords' => '<b>bold</b>; "quoted" & more']);

        $this->get('/database/example-2022')->assertOk()
            ->assertSee('&lt;b&gt;bold&lt;/b&gt;, &quot;quoted&quot; &amp; more', false)
            ->assertDontSee('<b>bold</b>', false);
    }

    public function test_no_keywords_line_without_keywords(): void
    {
        $this->entry->update(['keywords' => null]);

        $this->get('/database/example-2022')->assertOk()->assertDontSee('Keywords:');
    }

    public function test_a_word_from_the_keywords_finds_the_entry_for_a_guest(): void
    {
        Publication::factory()->create(['title' => 'Another invented study', 'summary' => null, 'keywords' => null]);

        $this->get('/database?q=zebrafishmotivation')->assertOk()
            ->assertSee('Esports psychology and stress')->assertDontSee('Another invented study');
    }

    public function test_a_hidden_entry_is_not_found_by_its_keywords(): void
    {
        $this->entry->forceFill(['status' => Publication::HIDDEN])->save();

        $this->get('/database?q=zebrafishmotivation')->assertOk()->assertDontSee('Esports psychology and stress');
    }

    public function test_the_database_lead_and_an_admin_save_keywords_and_a_line_is_written(): void
    {
        $lead = $this->lead();
        $this->actingAs($lead)->get('/admin/database/entries/'.$this->entry->id)->assertOk()
            ->assertSee('Keywords')
            ->assertSee('Separated by semicolons: esports; motivation; team play. At most 12, each at most 60 characters. Shown to everyone.');

        $this->actingAs($lead)->put('/admin/database/entries/'.$this->entry->id, $this->form(['keywords' => ' flow ;  team   play;; Flow ']))
            ->assertSessionHasNoErrors()->assertRedirect('/admin/database/entries/'.$this->entry->id);

        $this->assertSame('flow; team play', $this->entry->fresh()->keywords);
        $this->assertSame(1, DatabaseLog::where('action', DatabaseLog::EDITED)->where('publication_id', $this->entry->id)->count());

        $admin = User::factory()->withRoles(Role::Admin)->create();
        $this->actingAs($admin)->put('/admin/database/entries/'.$this->entry->id, $this->form(['keywords' => '']))->assertSessionHasNoErrors();
        $this->assertNull($this->entry->fresh()->keywords);
    }

    /** @return array<string, array{string, string}> */
    public static function problems(): array
    {
        return [
            'comma' => ['esports, motivation', 'Separate keywords with semicolons, not commas.'],
            'too many' => ['a1;a2;a3;a4;a5;a6;a7;a8;a9;b1;b2;b3;b4', 'Enter at most 12 keywords.'],
            'too long' => [str_repeat('a', 61), 'Keep each keyword to 60 characters.'],
            'no letters' => ['fine; --', 'Each keyword needs letters or digits.'],
            'far too long' => [str_repeat('a;', 1100), 'Keep the keywords to 1,000 characters.'],
        ];
    }

    #[DataProvider('problems')]
    public function test_keyword_problems_are_tied_to_the_field(string $keywords, string $message): void
    {
        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['keywords' => $keywords]))
            ->assertSessionHasErrors(['keywords' => $message]);
        $this->assertSame('esports; zebrafishmotivation; team play', $this->entry->fresh()->keywords);
    }

    public function test_an_array_instead_of_text_is_a_validation_error(): void
    {
        $this->actingAs($this->lead())->put('/admin/database/entries/'.$this->entry->id, $this->form(['keywords' => ['a', 'b']]))
            ->assertSessionHasErrors('keywords');
        $this->assertSame('esports; zebrafishmotivation; team play', $this->entry->fresh()->keywords);
    }

    /** @return array<string, array{string}> */
    public static function others(): array
    {
        return ['member' => ['member'], 'editor' => ['editor'], 'reviewer' => ['reviewer']];
    }

    #[DataProvider('others')]
    public function test_a_member_an_editor_and_a_reviewer_cannot_change_keywords(string $who): void
    {
        $user = match ($who) {
            'member' => User::factory()->create(),
            'editor' => User::factory()->withRoles(Role::Editor)->create(),
            'reviewer' => User::factory()->withRoles(Role::Reviewer)->create(),
        };

        $this->actingAs($user)->put('/admin/database/entries/'.$this->entry->id, $this->form(['keywords' => 'changed']))->assertForbidden();
        $this->assertSame('esports; zebrafishmotivation; team play', $this->entry->fresh()->keywords);
    }

    public function test_a_guest_posting_keywords_is_sent_to_sign_in(): void
    {
        $this->put('/admin/database/entries/'.$this->entry->id, $this->form(['keywords' => 'changed']))->assertRedirect('/members/sign-in');
        $this->assertSame('esports; zebrafishmotivation; team play', $this->entry->fresh()->keywords);
    }

    public function test_the_queue_form_has_no_keywords_field(): void
    {
        $this->assertArrayNotHasKey('keywords', DatabaseEntryRequest::fieldRules(null, false));
        $this->assertArrayHasKey('keywords', DatabaseEntryRequest::fieldRules(null));
    }

    public function test_keywords_are_in_no_feed_no_citation_and_no_search_row(): void
    {
        $this->get('/feed/database.xml')->assertOk()->assertSee(e($this->entry->title), false)->assertDontSee('zebrafishmotivation');
        $this->get('/database?q=zebrafishmotivation')->assertOk()->assertDontSee('team play');
    }
}
