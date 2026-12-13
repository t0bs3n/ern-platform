<?php

namespace Tests\Feature\Conference;

use App\Conference\AbstractLists;
use App\Conference\AuthorClaims;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\Publication;
use App\Teaching\WithheldTalks;
use Database\Seeders\ConferenceSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\MemberSeeder;
use Database\Seeders\PublicationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/** R4-03: the invented example abstracts. */
class ConferenceSeederTest extends TestCase
{
    use RefreshDatabase;

    private function seedAll(): void
    {
        $this->seed(ContentSeeder::class);
        $this->seed(PublicationSeeder::class);
        $this->seed(ConferenceSeeder::class);
    }

    /** @return Collection<int, ConferenceAbstract> */
    private function rows(string $slug)
    {
        return ConferenceAbstract::whereHas('conference', fn ($q) => $q->where('slug', $slug))->orderBy('position')->get();
    }

    /** @return array<string, mixed> */
    private function mockup(): array
    {
        return json_decode((string) file_get_contents(base_path('docs/mockup/data.json')), true);
    }

    public function test_the_seeder_makes_24_abstracts_for_ernc26_and_12_for_ernc27(): void
    {
        $this->seedAll();

        $this->assertSame(24, $this->rows('ernc26')->count());
        $this->assertSame(12, $this->rows('ernc27')->count());
        $this->assertSame(range(1, 24), $this->rows('ernc26')->pluck('position')->all());
        $this->assertSame(7, $this->rows('ernc26')->first()->book_page);
        $pages = $this->rows('ernc26')->pluck('book_page')->all();
        $sorted = $pages;
        sort($sorted);
        $this->assertSame($sorted, $pages);
        $this->assertSame([null], $this->rows('ernc27')->pluck('book_page')->unique()->values()->all());
        $this->assertSame(36, ConferenceAbstract::distinct()->count('title'));
    }

    public function test_the_status_and_format_mix(): void
    {
        $this->seedAll();
        $a = $this->rows('ernc26');
        $b = $this->rows('ernc27');

        $this->assertSame(['talk' => 20, 'online' => 3, 'panel' => 1], $a->countBy('format')->all());
        $this->assertSame(['published' => 22, 'draft' => 1, 'hidden' => 1], $a->countBy('status')->all());
        $this->assertSame(['talk' => 10, 'online' => 1, 'poster' => 1], $b->countBy('format')->all());
        $this->assertSame(['published' => 8, 'draft' => 4], $b->countBy('status')->all());
        foreach (ConferenceAbstract::all() as $row) {
            $this->assertArrayHasKey($row->format, ConferenceAbstract::FORMATS);
        }
    }

    public function test_two_abstracts_carry_exactly_the_withheld_titles_and_nothing_recorded(): void
    {
        $this->seedAll();
        $withheld = ConferenceAbstract::all()->filter->isWithheld();

        $this->assertSame(2, $withheld->count());
        $this->assertEqualsCanonicalizing(WithheldTalks::TITLES, $withheld->pluck('title')->all());
        foreach ($withheld as $row) {
            $this->assertSame('ernc26', $row->conference->slug);
            $this->assertSame('published', $row->status);
            $this->assertTrue($row->isPublic());
        }
        foreach (ConferenceAbstract::all() as $row) {
            foreach (ConferenceAbstract::RECORDING_FIELDS as $field) {
                $this->assertEmpty($row->{$field}, $row->ref.' '.$field);
            }
            $this->assertNull($row->recording_minutes, $row->ref);
            $this->assertFalse($row->showsRecording());
        }
    }

    public function test_no_seeded_title_author_byline_or_text_comes_from_the_mockup(): void
    {
        $this->seedAll();
        $data = $this->mockup();

        $titles = [];
        foreach (array_merge(array_column($data['abstracts'], 'title'), array_column($data['pubs'], 't')) as $title) {
            $folded = WithheldTalks::fold((string) $title);
            if ($folded !== '') {
                $titles[] = $folded;
            }
        }
        $names = [];
        foreach ($data['abstracts'] as $abstract) {
            $names[] = $abstract['aus'];
            array_push($names, ...$abstract['au']);
        }
        foreach ($data['people'] as $person) {
            $names[] = is_array($person) ? ($person['n'] ?? $person['name'] ?? '') : $person;
        }
        $names = array_values(array_filter(array_unique(array_map('trim', $names)), fn ($n) => mb_strlen($n) > 3));
        $bylines = array_values(array_filter(array_map(fn ($a) => mb_substr((string) $a['by'], 0, 25), $data['abstracts']), fn ($b) => $b !== ''));
        $sectionTexts = [];
        foreach ($data['abstracts'] as $abstract) {
            foreach ($abstract['sec'] as $section) {
                if (mb_strlen((string) ($section['t'] ?? '')) >= 60) {
                    $sectionTexts[] = mb_substr((string) $section['t'], 0, 60);
                }
            }
        }
        $this->assertNotEmpty($names);
        $this->assertNotEmpty($sectionTexts);

        foreach (ConferenceAbstract::all() as $row) {
            $where = 'seeded row '.$row->ref;
            if (! in_array($row->title, WithheldTalks::TITLES, true)) {
                $folded = WithheldTalks::fold($row->title);
                foreach ($titles as $other) {
                    $this->assertFalse(str_contains($folded, $other) || str_contains($other, $folded), $where.': title matches the mockup');
                }
            }
            $own = implode(' | ', [...$row->authors, $row->byline]);
            foreach ($names as $name) {
                $this->assertFalse(mb_stripos($own, $name) !== false, $where.': a name matches the mockup');
            }
            foreach ($bylines as $by) {
                $this->assertFalse(str_contains($row->byline, $by), $where.': byline matches the mockup');
            }
            $text = implode("\n", array_column($row->sections, 'text'));
            foreach ($sectionTexts as $start) {
                $this->assertFalse(str_contains($text, $start), $where.': text matches the mockup');
            }
        }
    }

    public function test_every_byline_ends_with_example_and_names_each_author(): void
    {
        $this->seedAll();

        foreach (ConferenceAbstract::all() as $row) {
            $this->assertStringEndsWith('(example)', $row->byline, $row->ref);
            $this->assertGreaterThanOrEqual(1, count($row->authors), $row->ref);
            $this->assertLessThanOrEqual(4, count($row->authors), $row->ref);
            foreach ($row->authors as $author) {
                $this->assertStringContainsString($author, $row->byline, $row->ref);
            }
        }
        $this->assertSame([1, 2, 3, 4], ConferenceAbstract::all()->map(fn ($r) => count($r->authors))->unique()->sort()->values()->all());
    }

    public function test_seeded_headings_are_the_six_of_the_mockup(): void
    {
        $this->seedAll();
        $six = ['Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion'];
        $withoutHeading = 0;
        $withParagraphs = 0;

        foreach (ConferenceAbstract::all() as $row) {
            $headings = array_column($row->sections, 'heading');
            $this->assertSame($six, array_values(array_filter($headings, fn ($h) => $h !== '')), $row->ref);
            $withoutHeading += in_array('', $headings, true) ? 1 : 0;
            $withParagraphs += collect($row->sections)->contains(fn ($s) => str_contains($s['text'], "\n\n")) ? 1 : 0;
            foreach ($row->keywords as $keyword) {
                $this->assertNotSame('', $keyword);
            }
            $this->assertGreaterThanOrEqual(2, count($row->keywords), $row->ref);
            $this->assertLessThanOrEqual(4, count($row->keywords), $row->ref);
        }
        $this->assertSame(1, $withoutHeading);
        $this->assertSame(1, $withParagraphs);
    }

    public function test_seeded_references_and_their_dois_point_to_seeded_publications(): void
    {
        $this->seedAll();
        $dois = Publication::published()->whereNotNull('doi')->get()->keyBy('doi');
        $this->assertNotEmpty($dois);
        $withDoi = 0;

        foreach (ConferenceAbstract::all() as $row) {
            $this->assertContains(count($row->references), [2, 3], $row->ref);
            foreach ($row->references as $line) {
                if (! str_contains($line, 'https://doi.org/')) {
                    $this->assertDoesNotMatchRegularExpression('/doi/i', $line);

                    continue;
                }
                $withDoi++;
                $doi = substr($line, strpos($line, 'https://doi.org/') + strlen('https://doi.org/'));
                $this->assertTrue($dois->has($doi), $row->ref.' points to an unknown DOI');
                $this->assertSame($dois[$doi]->title.' ('.$dois[$doi]->year.'). https://doi.org/'.$doi, $line);
            }
        }
        // About a third of the abstracts.
        $this->assertGreaterThanOrEqual(10, $withDoi);
        $this->assertLessThanOrEqual(14, $withDoi);
    }

    public function test_seeded_lists_fit_the_limits(): void
    {
        $this->seedAll();

        foreach (ConferenceAbstract::all() as $row) {
            $this->assertLessThanOrEqual(ConferenceAbstract::TITLE_MAX, mb_strlen($row->title), $row->ref);
            $this->assertLessThanOrEqual(ConferenceAbstract::BYLINE_MAX, mb_strlen($row->byline), $row->ref);
            $this->assertTrue(AbstractLists::sectionsFit($row->sections), $row->ref);
            $this->assertTrue(AbstractLists::namesFit($row->authors), $row->ref);
            $this->assertTrue(AbstractLists::keywordsFit($row->keywords), $row->ref);
            $this->assertTrue(AbstractLists::referencesFit($row->references), $row->ref);
            $this->assertSame($row->sections, AbstractLists::sections($row->sections), $row->ref);
        }
    }

    public function test_seeded_texts_use_us_spelling_and_no_em_dash(): void
    {
        $this->seedAll();

        foreach (ConferenceAbstract::all() as $row) {
            $text = implode("\n", [$row->title, $row->byline, ...array_column($row->sections, 'text'), ...$row->keywords]);
            $this->assertDoesNotMatchRegularExpression('/behaviour|recognis|programme|analys[ei]|organis|labour|colour|centre|favour|honour/i', $text, $row->ref);
            $this->assertStringNotContainsString("\u{2014}", $text.implode("\n", $row->references));
        }
    }

    public function test_seeding_twice_makes_no_duplicates(): void
    {
        $this->seedAll();
        $before = ConferenceAbstract::orderBy('id')->get()->map->getAttributes()->all();
        $this->seed(ConferenceSeeder::class);

        $this->assertSame(36, ConferenceAbstract::count());
        $this->assertSame($before, ConferenceAbstract::orderBy('id')->get()->map->getAttributes()->all());
        $this->assertSame(36, ConferenceAbstract::distinct()->count('ref'));
    }

    public function test_the_content_seeder_makes_no_abstract(): void
    {
        $this->seed(ContentSeeder::class);

        $this->assertSame(0, ConferenceAbstract::count());
    }

    public function test_a_missing_conference_is_skipped(): void
    {
        $this->seed(ConferenceSeeder::class);
        $this->assertSame(0, ConferenceAbstract::count());

        Conference::factory()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
        $this->seed(ConferenceSeeder::class);

        $this->assertSame(12, ConferenceAbstract::count());
        $this->assertSame(0, $this->rows('ernc26')->count());
    }

    public function test_the_seeder_works_without_seeded_publications(): void
    {
        $this->seed(ContentSeeder::class);
        $this->seed(ConferenceSeeder::class);

        $this->assertSame(36, ConferenceAbstract::count());
        foreach (ConferenceAbstract::all() as $row) {
            $this->assertCount(2, $row->references);
        }
    }

    public function test_seeded_claims_belong_to_invented_members_and_invented_abstracts(): void
    {
        $this->seed(MemberSeeder::class);
        $this->seedAll();
        $this->seed(ConferenceSeeder::class);

        $claims = ConferenceAbstractClaim::with(['member', 'conferenceAbstract'])->orderBy('id')->get();
        $this->assertCount(2, $claims);
        $this->assertSame(['confirmed', 'open'], $claims->pluck('status')->all());
        foreach ($claims as $claim) {
            $this->assertStringEndsWith('(example)', (string) $claim->member->institution);
            $this->assertStringStartsWith('EX2', (string) $claim->conferenceAbstract->ref);
            $this->assertSame($claim->conferenceAbstract->authors[$claim->author_position], $claim->author_name);
        }
        // The confirmed one makes a link and an entry on the researcher page.
        $confirmed = $claims[0];
        $this->assertSame([0], array_keys(AuthorClaims::links($confirmed->conferenceAbstract)));
        $this->assertCount(1, AuthorClaims::confirmedFor($confirmed->member));
    }

    public function test_without_the_invented_members_no_claim_is_made(): void
    {
        $this->seedAll();

        $this->assertSame(0, ConferenceAbstractClaim::count());
    }
}
