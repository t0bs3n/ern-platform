<?php

namespace Tests\Feature\Database;

use App\Atlas\Topics;
use App\Database\Citation;
use App\Models\Publication;
use Database\Seeders\PublicationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R2-01: publications, their example data and their citations. */
class PublicationsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_the_47_mockup_publications_with_unique_addresses(): void
    {
        $this->seed(PublicationSeeder::class);

        $this->assertSame(47, Publication::count());
        $this->assertSame(47, Publication::distinct()->count('slug'));
        $this->assertSame(47, Publication::published()->count());
        $this->assertSame(47, Publication::where('review', Publication::REVIEWED)->count());
        $this->assertTrue(Publication::where('slug', 'thillier-2026')->exists());
        $this->assertTrue(Publication::where('slug', 'yalciner-2026')->exists());
        $this->assertTrue(Publication::where('slug', 'van-ruysevelt-2026')->exists());

        $this->seed(PublicationSeeder::class);
        $this->assertSame(47, Publication::count(), 'Seeding twice creates no duplicates.');
    }

    public function test_every_field_of_the_mockup_arrives(): void
    {
        $this->seed(PublicationSeeder::class);
        $pubs = json_decode((string) file_get_contents(base_path('docs/mockup/data.json')), true)['pubs'];

        $this->assertEqualsCanonicalizing(array_keys(Topics::EARLIER), array_values(array_unique(array_column($pubs, 'field'))));
        $this->assertSame(0, Publication::whereNull('topic')->count());
        foreach ($pubs as $pub) {
            $publication = Publication::where('title', $pub['t'])->sole();
            $this->assertSame($pub['field'], $publication->topic);
            $this->assertSame((bool) $pub['oa'], $publication->open_access);
            $this->assertSame($pub['sum'] ?: null, $publication->summary);
            $this->assertSame($pub['added'] ?: null, $publication->added_at?->toDateString());
            $this->assertSame($pub['type'], $publication->type);
        }
    }

    public function test_the_seeder_refuses_on_the_server(): void
    {
        $this->app['env'] = 'staging';

        $this->expectExceptionMessage('never in production or on staging');
        $this->seed(PublicationSeeder::class);
    }

    public function test_every_citation_matches_the_mockup_character_for_character(): void
    {
        $this->seed(PublicationSeeder::class);
        // Written by the mockup's own apa(), bibtex() and surnames() (js/30-db.js) from data.json.
        $expected = json_decode((string) file_get_contents(base_path('tests/fixtures/mockup-citations.json')), true);

        $this->assertCount(47, $expected);
        $questions = 0;
        foreach ($expected as $entry) {
            $publication = Publication::where('title', $entry['t'])->sole();
            // DOIs are stored in small letters (docs/DATA_MODEL.md); DOIs ignore case, so the
            // mockup's capitals in a DOI are the only accepted difference.
            $lowerDoi = fn (string $text) => $publication->doi === null ? $text : str_ireplace($publication->doi, $publication->doi, $text);
            $this->assertSame($lowerDoi($entry['apa']), Citation::apa($publication), $entry['t']);
            $this->assertSame($lowerDoi($entry['bib']), Citation::bibtex($publication), $entry['t']);
            $this->assertSame($entry['sur'], Citation::surnames($publication), $entry['t']);
            $questions += (int) str_ends_with($entry['t'], '?');
        }
        $this->assertGreaterThan(0, $questions, 'A title ending in "?" is among them.');
    }

    public function test_a_second_entry_of_the_same_author_and_year_gets_b_then_c(): void
    {
        $first = Publication::factory()->create(['authors' => 'Müller-Lüdenscheidt, A., & Other, B.', 'year' => 2025]);
        $second = Publication::factory()->create(['authors' => 'Müller-Lüdenscheidt, C.', 'year' => 2025]);
        $third = Publication::factory()->create(['authors' => 'Müller-Lüdenscheidt, D.', 'year' => 2025]);

        $this->assertSame(['muller-ludenscheidt-2025', 'muller-ludenscheidt-2025-b', 'muller-ludenscheidt-2025-c'], [$first->slug, $second->slug, $third->slug]);
    }

    public function test_after_z_the_addresses_go_on_with_numbers(): void
    {
        $slugs = [];
        foreach (range(1, 28) as $i) {
            $slugs[] = Publication::factory()->create(['authors' => 'Lee, A.', 'year' => 2020])->slug;
        }

        $this->assertSame('lee-2020', $slugs[0]);
        $this->assertSame('lee-2020-b', $slugs[1]);
        $this->assertSame('lee-2020-z', $slugs[25]);
        $this->assertSame(['lee-2020-27', 'lee-2020-28'], array_slice($slugs, 26));
    }

    public function test_unusual_names_still_get_a_tidy_address(): void
    {
        $this->assertSame('entry-2021', Publication::factory()->create(['authors' => ', A.', 'year' => 2021])->slug);
        $this->assertSame('entry-2022', Publication::factory()->create(['authors' => '王, L.', 'year' => 2022])->slug);
        $long = Publication::factory()->create(['authors' => str_repeat('Abcdefghij', 15).', A.', 'year' => 2023])->slug;
        $this->assertLessThanOrEqual(120, strlen($long));
        $this->assertStringNotContainsString('--', $long);
    }

    public function test_a_clash_at_the_same_moment_is_retried_instead_of_failing(): void
    {
        $taken = Publication::factory()->create(['authors' => 'Clash, A.', 'year' => 2024]);
        // As if another create took this address between the check and the insert.
        $attributes = Publication::factory()->raw(['authors' => 'Clash, B.', 'year' => 2024]);
        Publication::creating(function (Publication $p) use ($taken) {
            if ($p->slug === 'clash-2024-b' && ! Publication::where('slug', 'clash-2024-b')->exists()) {
                Publication::query()->whereKey($taken->id)->update(['slug' => 'clash-2024-b']);
                Publication::query()->insert(['slug' => 'clash-2024', 'type' => 'article', 'title' => 'x', 'authors' => 'Clash, C.', 'year' => 2024, 'venue' => 'v', 'source' => 'manual', 'status' => 'published']);
            }
        });

        $created = Publication::createWithUniqueSlug($attributes);

        $this->assertStringStartsWith('clash-2024', $created->slug);
        $this->assertSame(3, Publication::where('slug', 'like', 'clash-2024%')->distinct()->count('slug'));
    }

    public function test_the_address_never_changes_when_the_authors_are_corrected(): void
    {
        $publication = Publication::factory()->create(['authors' => 'Smith, A.', 'year' => 2024]);
        $publication->update(['authors' => 'Smyth, A.']);

        $this->assertSame('smith-2024', $publication->fresh()->slug);
    }

    public function test_only_published_entries_count_as_public(): void
    {
        Publication::factory()->create(['title' => 'Public']);
        Publication::factory()->hidden()->create(['title' => 'Hidden']);
        $kept = Publication::factory()->create(['title' => 'Kept']);
        $merged = Publication::factory()->create(['title' => 'Merged']);
        $merged->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $kept->id])->save();

        $this->assertSame(['Kept', 'Public'], Publication::published()->orderBy('title')->pluck('title')->all());
        $this->assertTrue($merged->fresh()->mergedInto->is($kept));
    }

    public function test_a_doi_is_stored_in_small_letters_without_the_web_address(): void
    {
        $publication = Publication::factory()->create(['doi' => 'https://doi.org/10.1186/S40798-026-01134-6']);
        $this->assertSame('10.1186/s40798-026-01134-6', $publication->doi);

        $this->assertNull(Publication::factory()->create(['doi' => '  '])->doi);
        foreach (['doi:10.1/AbC', 'https://dx.doi.org/10.1/abc', 'https://www.doi.org/10.1/abc', 'http://doi.org/10.1/ABC'] as $i => $form) {
            $this->assertSame('10.1/abc', (new Publication)->fill(['doi' => $form])->doi, $form);
        }
    }

    public function test_status_cannot_be_set_through_mass_assignment(): void
    {
        $publication = Publication::factory()->create();
        $publication->fill(['status' => Publication::HIDDEN, 'merged_into_id' => 1, 'slug' => 'changed']);

        $this->assertSame(Publication::PUBLISHED, $publication->status);
        $this->assertNotSame('changed', $publication->slug);
    }

    public function test_a_title_ending_in_a_question_mark_before_a_line_break_is_cited_like_the_mockup(): void
    {
        $publication = Publication::factory()->make(['authors' => 'Ann, A.', 'year' => 2020, 'title' => "Why?\n", 'venue' => 'V', 'doi' => null]);

        $this->assertSame("Ann, A. (2020). Why?\n. V.", Citation::apa($publication));
    }

    public function test_each_type_has_its_mockup_label(): void
    {
        // js/00-core.js, TYPE
        $this->assertSame(['article' => 'Journal article', 'book' => 'Book', 'chapter' => 'Book chapter', 'report' => 'Report', 'proceedings' => 'Conference paper', 'thesis' => 'Thesis', 'working_paper' => 'Working paper', 'preprint' => 'Preprint', 'abstract' => 'Conference abstract', 'other' => 'Other'], Publication::TYPES);
        $this->assertSame('Conference paper', Publication::factory()->make(['type' => 'proceedings'])->typeLabel());
    }
}
