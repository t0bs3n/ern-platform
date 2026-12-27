<?php

namespace Tests\Feature\Console;

use App\Atlas\LiteratureWorksFile;
use App\Atlas\Objection;
use App\Atlas\People;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use App\Search\PublicationQuery;
use App\Search\PublicationSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesLiteratureFiles;
use Tests\Support\WatchesLocks;
use Tests\TestCase;

/** R9-09: ern:import-literature works. Every title and person is invented. */
class ImportLiteratureWorksTest extends TestCase
{
    use MakesLiteratureFiles;
    use RefreshDatabase;
    use WatchesLocks;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 12:00');
    }

    private function people(): void
    {
        $this->imported('people', [
            $this->person(['person' => 'p1']),
            $this->person(['person' => 'p2', 'name' => 'Sam B. Sample', 'family_name' => 'Sample']),
            $this->person(['person' => 'p3', 'name' => 'Kim Test', 'family_name' => 'Test']),
        ]);
    }

    /** @param  array<string, mixed>  $change */
    private function entry(array $change = []): Publication
    {
        return Publication::factory()->create($change + [
            'title' => 'An invented study of tired players', 'authors' => 'Example, A., & Sample, S. B.', 'year' => 2025, 'doi' => null, 'url' => null,
            'keywords' => null, 'venue' => 'Kept Journal (example)', 'language' => 'de', 'type' => 'report',
        ]);
    }

    public function test_two_parts_come_in_one_after_the_other(): void
    {
        $this->people();
        $output = $this->imported('works', [
            $this->work(['people' => 'p2; p1; p2', 'doi' => '10.1234/Invented.One']),
            $this->work(['literature_id' => 'w00002', 'title' => 'Rules for an invented league', 'authors' => 'Test, K.', 'year' => '2021', 'type' => 'thesis', 'venue' => 'Thesis, University of Example (example)',
                'language' => 'uk', 'open_access' => '', 'keywords' => '', 'topics' => '', 'themes' => '', 'method' => '', 'countries' => '', 'citations' => '', 'citations_on' => '', 'review' => 'reviewed']),
        ]);
        $this->assertStringContainsString('New works: 2 (public and reviewed 1, public and not reviewed yet 1, hidden 0)', $output);
        $this->assertStringContainsString('People connected with works: 2', $output);
        $this->assertSame('works: 2 new', $this->logged());
        Storage::disk('local')->assertMissing(LiteratureWorksFile::PATH);

        $this->imported('works', [$this->work(['literature_id' => 'w00003', 'title' => 'A report nobody can place', 'authors' => 'Example Esports Federation (example)', 'venue' => '', 'review' => 'unclear'])]);
        $this->assertSame(3, Publication::count());

        $one = $this->w('w00001');
        $this->assertSame(['example-2025', '10.1234/invented.one', 'published', 'open', 'literature', 'survey', 12, '2026-12-20', 'sleep; fatigue', true, 'en'],
            [$one->slug, $one->doi, $one->status, $one->review, $one->source, $one->method, $one->citations, $one->citations_on->toDateString(), $one->keywords, $one->open_access, $one->language]);
        $this->assertNull($one->added_at);
        $this->assertNull($one->checked_at);
        $this->assertNotNull($one->created_at);
        $this->assertEqualsCanonicalizing(['health-and-exercise', 'is-it-a-sport'], $one->topicKeys());
        $this->assertEqualsCanonicalizing(['physical-activity', 'sportification'], $one->themeKeys());
        $this->assertSame(['DE', 'SE'], $one->countryCodes());
        $this->assertSame([['Sam B. Sample', 1], ['Alex Example', 2]], $one->researchers->map(fn ($p) => [$p->name, (int) $p->pivot->position])->all());

        $two = $this->w('w00002');
        $this->assertSame(['reviewed', 'published', null, null, null], [$two->review, $two->status, $two->reviewed_by, $two->reviewed_at, $two->citations]);
        $this->assertNotNull($two->checked_at);
        $this->assertSame(['', 'hidden', 'unclear'], [$this->w('w00003')->venue, $this->w('w00003')->status, $this->w('w00003')->review]);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function wrong(): array
    {
        return [
            'no id' => [['literature_id' => ''], 'literature id missing'],
            'id with a capital' => [['literature_id' => 'W1'], 'literature id not in the form'],
            'no title' => [['title' => ''], 'title missing'],
            'authors' => [['authors' => 'Alex Example and others;'], 'authors not in APA form'],
            'year' => [['year' => ''], 'year not four digits'],
            'type' => [['type' => 'song'], 'type not one of the ten'],
            'thesis venue' => [['type' => 'thesis', 'venue' => 'University of Example (example)'], 'thesis venue not in the form Doctoral dissertation, Institution'],
            'doi' => [['doi' => 'https://doi.org/10.1234/a'], 'DOI not in the form 10.xxxx/...'],
            'http' => [['url' => 'http://example.org/a'], 'address not https'],
            'both' => [['url' => 'https://example.org/a', 'doi' => '10.1234/a'], 'address and DOI both given'],
            'no language' => [['language' => ''], 'language missing'],
            'language' => [['language' => 'xx'], 'language not a known two-letter code'],
            'open access' => [['open_access' => 'maybe'], 'open access not yes, no or empty'],
            'keywords' => [['keywords' => 'a, b'], 'comma in keywords (use semicolons)'],
            'topic' => [['topics' => 'Health-and-exercise'], 'topic not one of the 20'],
            'four topics' => [['topics' => 'is-it-a-sport; health-and-exercise; mental-health; teams-and-coaching'], 'more than 3 topics'],
            'theme' => [['themes' => 'physical activity'], 'theme not in the list'],
            'method' => [['method' => 'Survey'], 'method not one of the seven'],
            'country' => [['countries' => 'de'], 'country not in the list'],
            'person' => [['people' => 'P1'], 'person id not in the form'],
            'too many people' => [['people' => 'MANY'], 'more than 200 people'],
            'unknown person' => [['people' => 'p404'], 'person not in the database (import the people first)'],
            'citations' => [['citations' => '1.5'], 'citations not a whole number'],
            'no day' => [['citations_on' => ''], 'citations without a day'],
            'only a day' => [['citations' => ''], 'day without citations'],
            'day' => [['citations_on' => '2026-02-30'], 'day of the citations not YYYY-MM-DD'],
            'day to come' => [['citations_on' => '2027-02-01'], 'day of the citations in the future'],
            'review' => [['review' => 'out'], 'review not reviewed, open or unclear'],
            'html' => [['title' => 'An <i>invented</i> title'], 'HTML in title'],
            'line break' => [['venue' => "One\nTwo"], 'line break in venue'],
        ];
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('wrong')]
    public function test_each_wrong_value_refuses_the_file(array $change, string $word): void
    {
        if (($change['people'] ?? '') === 'MANY') {
            $change['people'] = implode(';', array_map(fn (int $n) => 'p'.$n, range(1, 201)));
        }
        [$code, $output] = $this->import('works', [$this->work(['literature_id' => 'w9', 'title' => 'Another title']), $this->work($change)]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Problems: 1\nRow 3: ".$word."\n", $output);
        $this->assertSame(0, Publication::count());
        $this->assertNull($this->logged());
        Storage::disk('local')->assertExists(LiteratureWorksFile::PATH);
    }

    public function test_an_id_or_doi_twice_and_the_id_of_an_abstract_refuse_the_file(): void
    {
        $abstract = ConferenceAbstract::factory()->create();
        DB::table('conference_abstracts')->where('id', $abstract->id)->update(['literature_id' => 'a1']);
        [, $output] = $this->import('works', [$this->work(['doi' => '10.1234/a']), $this->work(), $this->work(['literature_id' => 'w2', 'doi' => '10.1234/A']), $this->work(['literature_id' => 'a1'])]);
        $this->assertStringContainsString("Row 3: literature id twice in the file\nRow 4: DOI twice in the file\nRow 5: literature id belongs to an ERN abstract\n", $output);
    }

    public function test_a_second_run_changes_no_row_and_no_date(): void
    {
        $this->people();
        $this->entry();
        $kept = $this->entry(['title' => 'Kept', 'doi' => '10.1234/kept']);
        $gone = $this->entry(['title' => 'Gone', 'doi' => '10.1234/gone']);
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $file = [
            $this->work(['people' => 'p1; p2']),
            $this->work(['literature_id' => 'w2', 'title' => 'Kept', 'doi' => '10.1234/kept', 'people' => 'p3']),
            $this->work(['literature_id' => 'w3', 'title' => 'Gone', 'doi' => '10.1234/gone', 'citations' => '99']),
            $this->work(['literature_id' => 'w4', 'title' => 'New', 'people' => 'p3']),
            $this->work(['literature_id' => 'w5', 'title' => 'New']),
            $this->work(['literature_id' => 'w6', 'title' => 'Nobody can say', 'review' => 'unclear']),
        ];
        $this->imported('works', $file);
        $this->assertSame(6, Publication::count());
        // A decision and an objection in between.
        $this->w('w6')->forceFill(['review' => 'out', 'reviewed_at' => now()])->save();
        Objection::store($this->p('p3'));
        $before = $this->everything();

        $this->travelTo('2026-12-30 12:00');
        $output = $this->imported('works', $file);

        $this->assertSame($before, $this->everything());
        $this->assertStringContainsString('New works: 0 ', $output);
        $this->assertStringContainsString('unchanged: 5', $output);
    }

    public function test_found_by_id_then_doi_then_title_and_year(): void
    {
        $byId = $this->entry(['title' => 'One', 'doi' => '10.1234/other']);
        DB::table('publications')->where('id', $byId->id)->update(['literature_id' => 'w1']);
        $byDoi = $this->entry(['title' => 'Two', 'doi' => '10.1234/two', 'status' => 'hidden']);
        $byTitle = $this->entry(['title' => 'Three: a  STUDY']);

        // The title row stands first and must not take the entry of a later DOI row.
        $output = $this->imported('works', [
            $this->work(['literature_id' => 'w9', 'title' => 'Two', 'doi' => '']),
            $this->work(['literature_id' => 'w3', 'title' => 'Three - a study', 'doi' => '10.1234/three']),
            $this->work(['literature_id' => 'w2', 'title' => 'Quite another title', 'doi' => '10.1234/two']),
            $this->work(['literature_id' => 'w1', 'title' => 'One', 'doi' => '10.1234/new']),
        ]);

        $this->assertStringContainsString('Already in the database: 3 (found by id 1, by DOI 1, by title 1)', $output);
        $this->assertStringContainsString('imported as its own, see Duplicates): rows 2', $output);
        $this->assertSame(['w1', 'w2', 'w3'], [$byId->refresh()->literature_id, $byDoi->refresh()->literature_id, $byTitle->refresh()->literature_id]);
        $this->assertSame(['10.1234/other', 'hidden', null], [$byId->doi, $byDoi->status, $byTitle->doi]);
        $this->assertSame('literature', $this->w('w9')->source);
    }

    public function test_another_doi_or_another_first_author_is_another_work(): void
    {
        $this->entry(['title' => 'Editorial', 'doi' => '10.1234/a']);
        $output = $this->imported('works', [
            $this->work(['literature_id' => 'w1', 'title' => 'Editorial', 'doi' => '10.1234/b']),
            $this->work(['literature_id' => 'w2', 'title' => 'Editorial', 'authors' => 'Test, K.']),
        ]);
        $this->assertSame(3, Publication::count());
        $this->assertStringContainsString('Same title and year as another work (imported as its own, see Duplicates): rows 2, 3', $output);
    }

    /** The merged entry has no DOI of its own: the one of the kept entry decides. */
    public function test_another_doi_than_the_kept_entry_is_another_work(): void
    {
        $this->people();
        $kept = $this->entry(['title' => 'Editorial', 'doi' => '10.1234/aa']);
        $gone = $this->entry(['title' => 'Editorial']);
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $other = $this->work(['literature_id' => 'w1', 'title' => 'Editorial', 'doi' => '10.1234/other', 'people' => 'p2']);

        $this->imported('works', [$other]);
        $this->assertSame([null, 0], [$kept->refresh()->literature_id, $kept->researchers()->count()]);
        $this->assertSame('10.1234/other', $this->w('w1')->doi);

        $this->imported('works', [$this->work(['literature_id' => 'w2', 'title' => 'Editorial', 'doi' => '10.1234/bb', 'people' => 'p2']), $this->work(['literature_id' => 'w3', 'title' => 'Editorial', 'doi' => '10.1234/aa', 'people' => 'p1'])]);
        $this->assertSame('w3', $kept->refresh()->literature_id);
        $this->assertSame('10.1234/bb', $this->w('w2')->doi);
        $this->assertNull($gone->refresh()->literature_id);
    }

    /** @return array<string, array{bool}> */
    public static function orders(): array
    {
        return ['the right one last' => [false], 'the right one first' => [true]];
    }

    #[DataProvider('orders')]
    public function test_of_several_rows_for_one_entry_the_same_author_line_wins(bool $turned): void
    {
        $this->people();
        $entry = $this->entry(['title' => 'Editorial']);
        $rows = [
            $this->work(['literature_id' => 'w1', 'title' => 'Editorial', 'authors' => 'Example, A., & Third, C.', 'people' => 'p3']),
            $this->work(['literature_id' => 'w2', 'title' => 'Editorial', 'people' => 'p1']),
        ];
        $this->imported('works', $turned ? array_reverse($rows) : $rows);

        $this->assertSame('w2', $entry->refresh()->literature_id);
        $this->assertSame(['p1'], $entry->researchers->pluck('literature_key')->all());
        $this->assertSame(['p3'], $this->w('w1')->researchers->pluck('literature_key')->all());
    }

    #[DataProvider('orders')]
    public function test_several_rows_for_one_entry_without_the_same_author_line_are_listed(bool $turned): void
    {
        $this->entry(['title' => 'Editorial', 'authors' => 'Example, A. B.']);
        $rows = [$this->work(['literature_id' => 'w1', 'title' => 'Editorial']), $this->work(['literature_id' => 'w2', 'title' => 'Editorial', 'authors' => 'Example, A. C.'])];
        $before = $this->everything();

        $output = $this->imported('works', $turned ? array_reverse($rows) : $rows);
        $this->assertStringContainsString('several rows for one entry (skipped, check by hand): rows 2, 3', $output);
        $this->assertSame($before, $this->everything());
    }

    /** Namesakes: the family name alone does not make two works one. Nor does the merged entry of somebody else. */
    public function test_another_initial_of_the_first_author_is_another_work(): void
    {
        $this->people();
        $row = $this->work(['literature_id' => 'w1', 'title' => 'Editorial', 'authors' => 'Example, K.', 'people' => 'p3']);
        $entry = $this->entry(['title' => 'Editorial']);
        $this->imported('works', [$row]);
        $this->assertSame([null, 0], [$entry->refresh()->literature_id, $entry->researchers()->count()]);
        $this->assertSame('Example, K.', $this->w('w1')->authors);
        // The right one comes in a later part.
        $this->imported('works', [$this->work(['literature_id' => 'w2', 'title' => 'Editorial', 'people' => 'p1'])]);
        $this->assertSame('w2', $entry->refresh()->literature_id);

        $kept = $this->entry(['title' => 'Preface', 'literature_id' => 'w50']);
        $gone = $this->entry(['title' => 'Preface']);
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $this->imported('works', [['literature_id' => 'w3', 'title' => 'Preface'] + $row]);
        $this->assertNull($gone->refresh()->literature_id);
        $this->assertSame('Example, K.', $this->w('w3')->authors);
    }

    public function test_initials_are_compared_without_accents_and_a_line_without_one_fits(): void
    {
        $pairs = [['Example, Özge', 'Example, O.'], ['Example, Kim', 'Example, K. L.'], ['Example', 'Example, A.'], ['Council of Players (example)', 'Council of Players (example)']];
        $rows = [];
        foreach ($pairs as $i => [$stored, $file]) {
            $this->entry(['title' => 'Work '.$i, 'authors' => $stored]);
            $rows[] = $this->work(['literature_id' => 'w'.$i, 'title' => 'Work '.$i, 'authors' => $file]);
        }
        $this->imported('works', $rows);
        $this->assertSame(count($pairs), Publication::count());
    }

    /** The row belongs to the merged entry by its author line: it must not get the kept one through it. */
    #[DataProvider('orders')]
    public function test_a_row_barred_from_the_kept_entry_does_not_reach_it_through_a_merged_one(bool $turned): void
    {
        $this->people();
        $kept = $this->entry(['title' => 'Editorial']);
        $gone = $this->entry(['title' => 'Editorial', 'authors' => 'Example, A., & Third, C.']);
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $rows = [
            $this->work(['literature_id' => 'w1', 'title' => 'Editorial', 'authors' => 'Example, A., & Third, C.', 'people' => 'p3', 'citations' => '99']),
            $this->work(['literature_id' => 'w2', 'title' => 'Editorial', 'people' => 'p1']),
        ];
        $rows = $turned ? array_reverse($rows) : $rows;
        $this->imported('works', $rows);

        $this->assertSame(['w2', 12, ['p1']], [$kept->refresh()->literature_id, $kept->citations, $kept->researchers->pluck('literature_key')->all()]);
        $this->assertSame(['w1', 0], [$gone->refresh()->literature_id, $gone->researchers()->count()]);
        $this->assertSame(2, Publication::count());

        $before = $this->everything();
        $this->imported('works', $rows);
        $this->assertSame($before, $this->everything());
    }

    #[DataProvider('orders')]
    public function test_of_two_merged_entries_of_one_kept_entry_the_older_one_counts(bool $turned): void
    {
        $this->people();
        foreach ([false, true] as $byDoi) {
            $n = $byDoi ? 'd' : 't';
            $kept = $this->entry(['title' => 'Kept '.$n]);
            foreach (['one', 'two'] as $i => $word) {
                $gone[$i] = $this->entry(['title' => 'Gone '.$n.$word, 'doi' => $byDoi ? '10.1234/'.$word : null]);
                $gone[$i]->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
                $rows[$i] = $this->work(['literature_id' => $n.$i, 'title' => 'Gone '.$n.$word, 'doi' => $byDoi ? '10.1234/'.$word : '', 'people' => $i === 0 ? 'p1' : 'p3']);
            }
            $this->imported('works', $turned ? array_reverse($rows) : $rows);
            $this->assertSame([$n.'0', ['p1']], [$kept->refresh()->literature_id, $kept->researchers->pluck('literature_key')->all()]);
            $this->assertSame($n.'1', $gone[1]->refresh()->literature_id);
        }
    }

    public function test_two_entries_with_the_title_are_skipped_and_listed(): void
    {
        $this->entry();
        $this->entry();
        $before = $this->everything();
        $this->assertStringContainsString('several rows for one entry (skipped, check by hand): rows 2', $this->imported('works', [$this->work()]));
        $this->assertSame($before, $this->everything());
    }

    public function test_a_doi_of_an_entry_with_another_id_is_skipped_and_listed(): void
    {
        $this->imported('works', [$this->work(['doi' => '10.1234/a'])]);
        $output = $this->imported('works', [$this->work(['literature_id' => 'w2', 'doi' => '10.1234/a'])]);
        $this->assertStringContainsString('belongs to an entry with another id (skipped, check by hand): rows 2', $output);
        $this->assertSame(1, Publication::count());
    }

    public function test_a_merged_entry_leads_to_the_kept_one(): void
    {
        $kept = $this->entry(['title' => 'Kept title']);
        $middle = $this->entry(['title' => 'Middle']);
        $gone = $this->entry(['title' => 'Gone', 'doi' => '10.1234/gone']);
        $middle->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $middle->id])->save();

        $this->imported('works', [$this->work(['title' => 'Gone', 'doi' => '10.1234/gone'])]);

        $this->assertSame(['w00001', 12], [$kept->refresh()->literature_id, $kept->citations]);
        $this->assertSame([null, null], [$gone->refresh()->literature_id, $gone->citations]);
        $this->assertSame(3, Publication::count());
    }

    public function test_two_ids_on_one_kept_entry_do_not_swap_citations(): void
    {
        $kept = $this->entry(['title' => 'Kept title', 'doi' => '10.1234/kept']);
        $gone = $this->entry(['title' => 'Gone', 'doi' => '10.1234/gone']);
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $file = [$this->work(['title' => 'Gone', 'doi' => '10.1234/gone', 'citations' => '99']), $this->work(['literature_id' => 'w2', 'title' => 'Kept title', 'doi' => '10.1234/kept'])];

        foreach ([1, 2] as $run) {
            $this->imported('works', $file);
            $counts = Publication::query()->orderBy('id')->pluck('citations', 'literature_id')->all();
            $this->assertCount(2, $counts, 'run '.$run);
        }
        // The row that names the kept entry itself counts, wherever it stands. The other id stays at the merged entry for the links.
        $this->assertSame(['w2', 12], [$kept->refresh()->literature_id, $kept->citations]);
        $this->assertSame(['w00001', null], [$gone->refresh()->literature_id, $gone->citations]);
    }

    public function test_by_title_too_the_kept_entry_comes_before_the_merged_one(): void
    {
        $kept = $this->entry(['title' => 'Kept title']);
        $gone = $this->entry(['title' => 'Gone']);
        $gone->forceFill(['status' => 'merged', 'merged_into_id' => $kept->id])->save();
        $this->imported('works', [$this->work(['title' => 'Gone']), $this->work(['literature_id' => 'w2', 'title' => 'Kept title'])]);

        $this->assertSame(['w2', 'w00001', 2], [$kept->refresh()->literature_id, $gone->refresh()->literature_id, Publication::count()]);
    }

    public function test_an_entry_keeps_every_filled_field_and_its_review(): void
    {
        $lead = User::factory()->create();
        $entry = $this->entry(['keywords' => 'kept', 'summary' => 'Kept.', 'open_access' => false]);
        $entry->forceFill(['review' => 'reviewed', 'reviewed_by' => $lead->id, 'reviewed_at' => '2026-12-01 10:00:00', 'method' => 'review', 'citations' => 5, 'citations_on' => '2026-12-22', 'topic' => 'business'])->save();
        $entry->setTopics(['mental-health']);
        $entry->setCountries(['FR']);
        DB::table('publications')->where('id', $entry->id)->update(['updated_at' => '2026-12-01 10:00:00']);
        $before = (array) DB::table('publications')->find($entry->id);

        $output = $this->imported('works', [$this->work(['url' => 'https://example.org/a', 'review' => 'unclear'])]);

        $this->assertSame(['literature_id' => 'w00001'] + $before, ['literature_id' => 'w00001'] + (array) DB::table('publications')->find($entry->id));
        $entry->refresh();
        $this->assertSame([['mental-health'], ['FR']], [$entry->topicKeys(), $entry->countryCodes()]);
        // Only the empty kind.
        $this->assertCount(2, $entry->themeKeys());
        $this->assertStringContainsString('Of these completed: 1 (topics 0, themes 1, countries 0, people 0, method 0, keywords 0, venue 0, connection 1, citations 0)', $output);
        $this->assertSame('works: 1 completed', $this->logged());
    }

    public function test_empty_kinds_are_filled_whole(): void
    {
        $this->people();
        $entry = $this->entry(['venue' => '']);
        $this->imported('works', [$this->work(['people' => 'p2;p1'])]);

        $entry->refresh();
        $this->assertSame(['survey', 'sleep; fatigue', 'Journal of Invented Studies (example), 3(1)', 12], [$entry->method, $entry->keywords, $entry->venue, $entry->citations]);
        $this->assertCount(2, $entry->topicKeys());
        $this->assertSame(['p2', 'p1'], $entry->researchers->pluck('literature_key')->all());
    }

    public function test_citations_follow_the_newer_day(): void
    {
        $this->imported('works', [$this->work()]);
        foreach ([['20', '2026-12-10', 12], ['15', '2026-12-20', 15], ['14', '2026-12-23', 14], ['', '', 14], ['0', '2026-12-24', 0]] as [$number, $day, $expected]) {
            $this->imported('works', [$this->work(['citations' => $number, 'citations_on' => $day])]);
            $this->assertSame($expected, $this->w('w00001')->citations);
        }
    }

    public function test_open_is_public_and_unclear_answers_404_to_guest_and_member(): void
    {
        $this->imported('works', [$this->work(), $this->work(['literature_id' => 'w2', 'title' => 'Unclear', 'review' => 'unclear'])]);
        foreach ([null, User::factory()->create()] as $user) {
            $user === null ?: $this->actingAs($user);
            $this->get('/database/'.$this->w('w00001')->slug)->assertOk()->assertSee('Not reviewed yet');
            $this->get('/database/'.$this->w('w2')->slug)->assertNotFound();
        }
    }

    /** @return array<string, array{mixed}> */
    public static function closed(): array
    {
        return ['off' => [false], 'missing' => [null], 'a text' => ['true']];
    }

    #[DataProvider('closed')]
    public function test_with_the_switch_off_nothing_unreviewed_gets_public(mixed $value): void
    {
        config(['ern.literature_first_import' => $value]);
        $entry = $this->entry();
        $output = $this->imported('works', [$this->work(), $this->work(['literature_id' => 'w2', 'title' => 'Open']), $this->work(['literature_id' => 'w3', 'title' => 'Reviewed', 'review' => 'reviewed'])]);

        $this->assertStringContainsString('they wait in the review list', $output);
        $this->assertSame(['hidden', 'unclear'], [$this->w('w2')->status, $this->w('w2')->review]);
        $this->assertSame(['published', 'reviewed'], [$this->w('w3')->status, $this->w('w3')->review]);
        $this->assertSame(['published', 'w00001'], [$entry->refresh()->status, $entry->literature_id]);
    }

    public function test_the_switch_is_on_until_the_first_import_is_over(): void
    {
        $this->assertTrue(config('ern.literature_first_import'));
    }

    public function test_a_work_sorted_out_stays_out(): void
    {
        $this->imported('works', [$this->work()]);
        $this->w('w00001')->forceFill(['review' => 'out', 'status' => 'hidden'])->save();
        $this->imported('works', [$this->work(['review' => 'reviewed'])]);
        $this->assertSame(['out', 'hidden'], [$this->w('w00001')->review, $this->w('w00001')->status]);
    }

    public function test_people_set_by_hand_stay_also_when_empty(): void
    {
        $this->people();
        $entry = $this->entry();
        $entry->forceFill(['people_by_hand' => true])->save();
        $this->imported('works', [$this->work(['people' => 'p1'])]);
        $this->assertSame(0, $entry->researchers()->count());
        $this->assertTrue($entry->refresh()->people_by_hand);
    }

    public function test_an_objected_person_is_left_out_and_a_held_one_is_not_public(): void
    {
        $this->people();
        Objection::store($this->p('p1'));
        $this->p('p2')->forceFill(['state' => Researcher::HELD])->save();
        $output = $this->imported('works', [$this->work(['people' => 'p1; p2; p3'])]);

        $work = $this->w('w00001');
        $this->assertSame([['p2', 1], ['p3', 2]], $work->researchers->map(fn ($p) => [$p->literature_key, (int) $p->pivot->position])->all());
        $this->assertFalse(People::isPublic($this->p('p2')));
        $this->assertSame('Example, A., & Sample, S. B.', $work->authors);
        $this->assertStringContainsString("People connected with works: 2\nLeft out because somebody objected: 1", $output);
    }

    public function test_works_are_in_no_feed_no_new_filter_and_no_digest(): void
    {
        $this->imported('works', [$this->work()]);
        $this->assertNull($this->w('w00001')->added_at);
        $this->get('/feed/database.xml')->assertOk()->assertDontSee('<item>', false);
        $search = app(PublicationSearch::class);
        $this->assertSame(0, $search->count(PublicationQuery::fromArray(['new' => '1'], member: true)));
        $this->assertSame(1, $search->count(PublicationQuery::fromArray([])));
        $this->assertCount(0, $search->addedBetween(PublicationQuery::fromArray([]), now()->subYear(), now()->addDay(), 50));
    }

    public function test_a_failure_in_the_middle_leaves_nothing_and_prints_no_cell(): void
    {
        $this->people();
        $before = $this->everything();
        $rows = array_map(fn (int $n) => $this->work(['literature_id' => 'w'.$n, 'title' => 'Zebulon '.$n, 'doi' => '10.1234/zebulon.'.$n, 'people' => 'p1']), range(1, 250));
        $inserts = 0;
        DB::listen(function ($query) use (&$inserts): void {
            if (preg_match('/^insert into .publications./', $query->sql) && ++$inserts === 2) {
                throw new RuntimeException('Zebulon');
            }
        });
        [$code, $output] = $this->import('works', $rows);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused rows 202 to 251 (RuntimeException). Nothing was imported.', $output);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists(LiteratureWorksFile::PATH);
        foreach (['Zebulon', '10.1234', 'Example,', 'w250'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, $output);
        }
    }

    public function test_no_cell_in_the_output_of_a_run(): void
    {
        $this->people();
        $row = $this->work(['title' => 'Zebulon rides', 'authors' => 'Quarkfield, Z.', 'venue' => 'Moonbase Journal', 'doi' => '10.1234/zebulon', 'keywords' => 'moondust', 'people' => 'p1']);
        $texts = [$this->import('works', [$row], dry: true)[1], $this->imported('works', [$row]), $this->imported('works', [$row]), (string) $this->logged(),
            $this->import('works', [['language' => 'xx', 'literature_id' => 'w2'] + $row])[1]];
        foreach ($texts as $text) {
            foreach (['Zebulon', 'Quarkfield', 'Moonbase', '10.1234', 'moondust', 'Alex', 'w00001'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $text);
            }
        }
    }

    public function test_the_trial_run_says_what_the_import_does_and_writes_nothing(): void
    {
        $this->people();
        $this->entry();
        $rows = [$this->work(['people' => 'p1']), $this->work(['literature_id' => 'w2', 'title' => 'New', 'people' => 'p2; p3'])];
        $before = $this->everything();
        [$code, $trial] = $this->import('works', $rows, dry: true);
        $this->assertSame(0, $code);
        $this->assertSame($before, $this->everything());
        $lines = fn (string $text): array => preg_grep('/^(New|By type|Already|Of these|People|Left)/', explode("\n", $text));

        $this->assertSame(array_values($lines($trial)), array_values($lines($this->imported('works', $rows))));
    }

    public function test_an_entry_merged_since_the_plan_is_left_alone(): void
    {
        $entry = $this->entry();
        $kept = $this->entry(['title' => 'Kept']);
        $done = false;
        DB::listen(function ($query) use ($entry, $kept, &$done): void {
            // Right after the plan has read the entries for the matching.
            if (! $done && str_contains($query->sql, '"literature_id" is not null') || ! $done && str_contains($query->sql, '`literature_id` is not null')) {
                $done = true;
                DB::table('publications')->where('id', $entry->id)->update(['status' => 'merged', 'merged_into_id' => $kept->id]);
            }
        });
        $this->imported('works', [$this->work()]);

        $this->assertTrue($done);
        $this->assertNull($entry->refresh()->citations);
        $this->assertNull($entry->literature_id);
    }

    public function test_the_number_of_queries_does_not_grow_with_every_row(): void
    {
        $this->people();
        $count = function (int $from, int $to): int {
            $rows = array_map(fn (int $n) => $this->work(['literature_id' => 'w'.$n, 'title' => 'Title '.$n, 'people' => 'p1; p2']), range($from, $to));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->imported('works', $rows);

            return count(DB::getQueryLog());
        };
        $few = $count(1, 5);
        $this->assertLessThanOrEqual($few + 2, $count(1001, 1180));
    }

    public function test_five_thousand_rows_on_mariadb(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Only the database of the server says something about the time.');
        }
        $this->people();
        $rows = array_map(fn (int $n) => $this->work(['literature_id' => 'w'.$n, 'title' => 'Title '.$n, 'doi' => '10.1234/n'.$n, 'people' => 'p1; p2; p3']), range(1, 5000));
        $start = microtime(true);
        $this->imported('works', $rows);
        $this->imported('works', $rows);

        $this->assertSame(5000, Publication::count());
        $this->assertSame(15000, DB::table('work_researchers')->count());
        $this->assertLessThan(120, microtime(true) - $start);
    }

    public function test_the_53_languages(): void
    {
        $this->assertCount(53, Publication::LANGUAGES);
        $this->assertCount(53, array_unique(Publication::LANGUAGES));
        $rows = [];
        foreach (array_keys(Publication::LANGUAGES) as $n => $code) {
            $rows[] = $this->work(['literature_id' => 'w'.$n, 'title' => 'Title '.$n, 'language' => $code]);
        }
        $this->imported('works', $rows);
        $this->assertSame(53, Publication::query()->distinct()->count('language'));
    }

    /** R1-93: a corrected title sends the row to another entry, or makes a second one of a work that is there. */
    #[DataProvider('correctedEntries')]
    public function test_a_row_never_moves_to_another_entry_after_the_trial_run(int $entries, string $shown): void
    {
        $this->people();
        $all = array_map(fn () => $this->entry(), range(1, $entries));
        [$code, $output] = $this->import('works', [$this->work(['people' => 'p1'])], true);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString($shown, $output);
        $all[0]->forceFill(['title' => 'A corrected title'])->save();
        $before = $this->everything();

        // The import alone, with the note of the trial run above.
        $code = Artisan::call('ern:import-literature', ['part' => 'works']);
        $output = Artisan::output();
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Since the trial run, something changed on the platform for the rows of this file. This run changed nothing, and the file stays on the server.', $output);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists($this->path('works'));
    }

    /** @return array<string, array{int, string}> */
    public static function correctedEntries(): array
    {
        return ['one of two entries' => [2, '(skipped, check by hand): rows 2'], 'the only entry' => [1, 'New works: 0']];
    }

    /** The DOI that the team adds after the trial run finds the same entry, so the import needs no new one. */
    public function test_a_doi_added_after_the_trial_run_does_not_stop_the_import(): void
    {
        $this->entry(['title' => 'The first invented study']);
        $second = $this->entry(['title' => 'The second invented study']);
        $rows = [$this->work(['literature_id' => 'w1', 'title' => 'The first invented study', 'doi' => '10.1234/first']),
            $this->work(['literature_id' => 'w2', 'title' => 'The second invented study', 'doi' => '10.1234/second'])];
        [$code, $output] = $this->import('works', $rows, true);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('by DOI 0, by title 2', $output);
        $second->forceFill(['doi' => '10.1234/second'])->save();
        $this->assertSame(0, Artisan::call('ern:import-literature', ['part' => 'works']), Artisan::output());
        $this->assertSame($second->id, $this->w('w2')->id);
        $this->assertSame(2, Publication::count());
    }

    /** Otherwise an entry corrected in between would get the people and the id of another work, and keep them. */
    public function test_the_import_locks_the_entries_before_it_looks_at_them(): void
    {
        $this->entry();
        $this->assertSame(0, $this->import('works', [$this->work()], true)[0]);

        $this->assertLocksFirst(['publications'], fn () => $this->imported('works', [$this->work()]));
    }
}
