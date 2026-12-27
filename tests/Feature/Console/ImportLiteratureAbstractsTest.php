<?php

namespace Tests\Feature\Console;

use App\Atlas\LiteratureAbstractsFile;
use App\Atlas\People;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesLiteratureFiles;
use Tests\Support\WatchesLocks;
use Tests\TestCase;

/** R9-10: ern:import-literature abstracts. Every title and person is invented. */
class ImportLiteratureAbstractsTest extends TestCase
{
    use MakesLiteratureFiles;
    use RefreshDatabase;
    use WatchesLocks;

    private Conference $conference;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 12:00');
        $this->conference = Conference::factory()->create(['slug' => 'ernc91', 'status' => Conference::PAST]);
    }

    /** @param  array<string, mixed>  $change */
    private function talk(array $change = []): ConferenceAbstract
    {
        return ConferenceAbstract::factory()->published()->create($change + ['conference_id' => $this->conference->id, 'title' => 'An invented talk about coaches']);
    }

    private function people(): void
    {
        $this->imported('people', [
            $this->person(['person' => 'p1']),
            $this->person(['person' => 'p2', 'name' => 'Sam B. Sample', 'family_name' => 'Sample']),
        ]);
    }

    public function test_found_by_conference_and_folded_title_and_later_by_id(): void
    {
        $this->people();
        $talk = $this->talk(['title' => 'An Invented Talk: About “Coaches”!']);
        $output = $this->imported('abstracts', [$this->abstractRow(['people' => 'p2; p1'])]);

        $this->assertStringContainsString('ERN abstracts found: 1 (by id 0, by title 1)', $output);
        $this->assertStringContainsString('Of these completed: 1 (topics 1, themes 1, countries 1, people 1, method 1, connection 1), unchanged: 0', $output);
        $this->assertStringContainsString('People connected with abstracts: 2', $output);
        $this->assertStringContainsString('Imported. The file was deleted from the server.', $output);
        $this->assertSame('abstracts: 1 completed', $this->logged());
        $talk->refresh();
        $this->assertSame(['a00001', 'qualitative', ['teams-and-coaching'], ['coaching'], ['DE']],
            [$talk->literature_id, $talk->method, $talk->topicKeys(), $talk->themeKeys(), $talk->countryCodes()]);
        $this->assertSame(['p2', 'p1'], $talk->researchers->pluck('literature_key')->all());

        $talk->forceFill(['title' => 'Quite another title now'])->save();
        $output = $this->imported('abstracts', [$this->abstractRow(['people' => 'p2; p1'])]);
        $this->assertStringContainsString('ERN abstracts found: 1 (by id 1, by title 0)', $output);
        $this->assertStringContainsString('Found by id, but the title is another one (imported, check by hand): 1, rows 2', $output);
        $this->assertStringContainsString('unchanged: 1', $output);
    }

    public function test_no_match_and_an_unknown_conference_are_listed_and_skipped(): void
    {
        $this->talk();
        $before = $this->everything();
        $output = $this->imported('abstracts', [$this->abstractRow(['title' => 'Nobody gave this talk']), $this->abstractRow(['literature_id' => 'a2', 'conference' => 'ernc92'])]);

        $this->assertStringContainsString('No abstract with this conference and title (skipped): 2, rows 2, 3', $output);
        $this->assertSame($before, $this->everything());
    }

    public function test_two_abstracts_with_the_title_are_skipped_also_when_one_has_an_id(): void
    {
        $first = $this->talk();
        $this->talk();
        $words = 'Several abstracts for one row, or several rows for one abstract (skipped, check by hand): 1, rows 2';
        $this->assertStringContainsString($words, $this->imported('abstracts', [$this->abstractRow()]));

        $first->forceFill(['literature_id' => 'a7'])->save();
        $before = $this->everything();
        $this->assertStringContainsString($words, $this->imported('abstracts', [$this->abstractRow()]));
        $this->assertSame($before, $this->everything());
    }

    #[DataProvider('bothOrders')]
    public function test_two_rows_for_one_abstract_are_both_skipped(bool $turned): void
    {
        $this->talk();
        $rows = [$this->abstractRow(), $this->abstractRow(['literature_id' => 'a2', 'title' => 'an invented talk about COACHES'])];
        $before = $this->everything();
        $this->assertStringContainsString('(skipped, check by hand): 2, rows 2, 3', $this->imported('abstracts', $turned ? array_reverse($rows) : $rows));
        $this->assertSame($before, $this->everything());
    }

    /** @return array<string, array{bool}> */
    public static function bothOrders(): array
    {
        return ['as they stand' => [false], 'the other way round' => [true]];
    }

    public function test_an_abstract_with_another_id_is_skipped_and_listed(): void
    {
        $this->talk()->forceFill(['literature_id' => 'a7'])->save();
        $before = $this->everything();
        $this->assertStringContainsString('or the abstract has another id (skipped, check by hand): 1, rows 2', $this->imported('abstracts', [$this->abstractRow()]));
        $this->assertSame($before, $this->everything());
    }

    public function test_ids_that_were_swapped_connect_nobody_with_the_wrong_talk(): void
    {
        $this->people();
        $alpha = $this->talk(['title' => 'Alpha']);
        $beta = $this->talk(['title' => 'Beta']);
        $this->imported('abstracts', [$this->abstractRow(['literature_id' => 'a1', 'title' => 'Alpha']), $this->abstractRow(['literature_id' => 'a2', 'title' => 'Beta'])]);
        $before = $this->everything();
        $output = $this->imported('abstracts', [$this->abstractRow(['literature_id' => 'a2', 'title' => 'Alpha', 'people' => 'p1']), $this->abstractRow(['literature_id' => 'a1', 'title' => 'Beta', 'people' => 'p2'])]);
        $this->assertStringContainsString('The id and the title belong to two abstracts, or the abstract has another id (skipped, check by hand): 2, rows 2, 3', $output);
        $this->assertSame($before, $this->everything());
        $this->assertSame([], [...$alpha->fresh()->researchers, ...$beta->fresh()->researchers]);
    }

    public function test_a_known_id_at_another_conference_is_skipped(): void
    {
        $this->people();
        $this->talk()->forceFill(['literature_id' => 'a1'])->save();
        $before = $this->everything();
        $output = $this->imported('abstracts', [$this->abstractRow(['literature_id' => 'a1', 'conference' => 'ernc55', 'title' => 'Gamma', 'people' => 'p1'])]);
        $this->assertStringContainsString('The id and the title belong to two abstracts, or the abstract has another id (skipped, check by hand): 1, rows 2', $output);
        $this->assertSame($before, $this->everything());
    }

    #[DataProvider('bothOrders')]
    public function test_a_title_that_a_row_with_a_wrong_id_also_claims_is_given_to_nobody(bool $turned): void
    {
        $this->people();
        $this->talk(['title' => 'Alpha'])->forceFill(['literature_id' => 'a1'])->save();
        $this->talk(['title' => 'Beta']);
        $rows = [$this->abstractRow(['literature_id' => 'a1', 'title' => 'Beta', 'people' => 'p1']), $this->abstractRow(['literature_id' => 'a2', 'title' => 'Beta', 'people' => 'p2'])];
        $before = $this->everything();
        $this->assertStringContainsString('ERN abstracts found: 0', $this->imported('abstracts', $turned ? array_reverse($rows) : $rows));
        $this->assertSame($before, $this->everything());
    }

    public function test_somebody_who_objects_while_the_import_runs_is_not_connected(): void
    {
        $this->people();
        $talk = $this->talk();
        $done = false;
        DB::listen(function ($query) use (&$done): void {
            // The first row the import writes: the counts of the plan are made by then.
            if (! $done && preg_match('/^insert into .work_topics./', $query->sql)) {
                $done = true;
                DB::table('researchers')->where('literature_key', 'p1')->update(['state' => Researcher::OBJECTED, 'objected_at' => now()]);
            }
        });
        $this->imported('abstracts', [$this->abstractRow(['people' => 'p1; p2'])]);
        $this->assertTrue($done);
        $this->assertSame(['p2'], $talk->fresh()->researchers->pluck('literature_key')->all());
    }

    public function test_the_same_title_at_another_conference_is_another_abstract(): void
    {
        $here = $this->talk();
        $there = $this->talk(['conference_id' => Conference::factory()->create(['slug' => 'ernc92'])->id]);
        $this->imported('abstracts', [$this->abstractRow(['conference' => 'ernc92'])]);

        $this->assertNull($here->refresh()->literature_id);
        $this->assertSame('a00001', $there->refresh()->literature_id);
    }

    public function test_the_id_of_a_publication_refuses_the_file(): void
    {
        $this->talk();
        foreach ([Publication::PUBLISHED, Publication::MERGED] as $status) {
            Publication::query()->delete();
            Publication::factory()->create()->forceFill(['literature_id' => 'a00001', 'status' => $status])->save();
            $before = $this->everything();
            [$code, $output] = $this->import('abstracts', [$this->abstractRow()]);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Row 2: literature id belongs to a publication', $output);
            $this->assertSame($before, $this->everything());
        }
    }

    /** @param  array<string, string>  $change */
    #[DataProvider('wrongValues')]
    public function test_each_wrong_value_refuses_the_file(array $change, string $word): void
    {
        $this->people();
        $this->talk();
        $before = $this->everything();
        [$code, $output] = $this->import('abstracts', [$this->abstractRow(['literature_id' => 'a9', 'title' => 'Fine']), $this->abstractRow($change)]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString("Problems: 1\nRow 3: ".$word."\n", $output);
        $this->assertStringContainsString('The file is still on the server and holds real names.', $output);
        $this->assertSame($before, $this->everything());
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function wrongValues(): array
    {
        return [
            'no id' => [['literature_id' => ''], 'literature id missing'],
            'id with a capital' => [['literature_id' => 'A1'], 'literature id not in the form'],
            'id twice' => [['literature_id' => 'a9'], 'literature id twice in the file'],
            'no conference' => [['conference' => ''], 'conference missing'],
            'conference by its name' => [['conference' => 'ERNC 91'], 'conference not in the form'],
            'no title' => [['title' => ''], 'title missing'],
            'long title' => [['title' => str_repeat('a', 401)], 'title too long'],
            'title of signs' => [['title' => '?!'], 'title has no letters or digits'],
            'topic' => [['topics' => 'cooking'], 'topic not one of the 20'],
            'theme' => [['themes' => 'cooking'], 'theme not in the list'],
            'method' => [['method' => 'guessing'], 'method not one of the seven'],
            'country' => [['countries' => 'XX'], 'country not in the list'],
            'person not in the form' => [['people' => 'P 1'], 'person id not in the form'],
            'person not there' => [['people' => 'p1; p77'], 'person not in the database (import the people first)'],
        ];
    }

    public function test_a_missing_and_an_unknown_column_stop_the_file(): void
    {
        Storage::disk('local')->put(LiteratureAbstractsFile::PATH, $this->csv([$this->abstractRow()], ['literature_id', 'conference', 'title']));
        $this->assertStringContainsString('The first row must name the 8 columns of the abstracts file', $this->start('abstracts')[1]);
        Storage::disk('local')->put(LiteratureAbstractsFile::PATH, $this->csv([$this->abstractRow()], [...LiteratureAbstractsFile::COLUMNS, 'abstract']));
        $this->assertStringContainsString('(column 9)', $this->start('abstracts')[1]);
    }

    public function test_only_empty_kinds_are_filled_and_nothing_printed_changes(): void
    {
        $this->people();
        $talk = $this->talk();
        $talk->setTopics(['mental-health']);
        $talk->setPeople([$this->p('p2')->id]);
        $talk->setMethod('survey');
        $talk->save();
        $printed = $talk->refresh()->makeHidden(['literature_id', 'method'])->getAttributes();
        unset($printed['literature_id'], $printed['method']);

        $this->travel(3)->days();
        $output = $this->imported('abstracts', [$this->abstractRow(['people' => 'p1'])]);
        $this->assertStringContainsString('(topics 0, themes 1, countries 1, people 0, method 0, connection 1)', $output);
        $talk = $talk->fresh();
        $this->assertSame(['survey', ['mental-health'], ['coaching'], ['p2']], [$talk->method, $talk->topicKeys(), $talk->themeKeys(), $talk->researchers->pluck('literature_key')->all()]);
        $this->assertSame($printed, array_diff_key($talk->getAttributes(), ['literature_id' => true, 'method' => true]), 'Also no date.');
    }

    public function test_a_hidden_abstract_and_a_draft_stay_so_and_no_publication_appears(): void
    {
        foreach ([ConferenceAbstract::HIDDEN => 'a1', ConferenceAbstract::DRAFT => 'a2'] as $status => $id) {
            $talk = $this->talk(['title' => 'Talk '.$id, 'status' => $status]);
            $this->imported('abstracts', [$this->abstractRow(['literature_id' => $id, 'title' => 'Talk '.$id])]);
            $this->assertSame([$status, $id], [$talk->refresh()->status, $talk->literature_id]);
            $address = '/conferences/ernc91/abstracts/'.$talk->id;
            $this->get($address)->assertNotFound();
            $this->actingAs(User::factory()->create())->get($address)->assertNotFound();
        }
        $this->assertSame(0, Publication::query()->count());
    }

    public function test_people_set_by_hand_stay_also_when_empty(): void
    {
        $this->people();
        $talk = $this->talk();
        $talk->forceFill(['people_by_hand' => true])->save();
        $this->assertStringContainsString('People connected with abstracts: 0', $this->imported('abstracts', [$this->abstractRow(['people' => 'p1'])]));
        $this->assertSame([], $talk->fresh()->researchers->all());
        $this->assertTrue($talk->fresh()->people_by_hand);
    }

    public function test_an_objected_person_is_left_out_and_a_held_one_is_not_public(): void
    {
        $this->imported('people', [
            $this->person(['person' => 'p1', 'objected' => 'yes']),
            $this->person(['person' => 'p2', 'name' => 'Sam B. Sample', 'family_name' => 'Sample']),
        ]);
        $this->p('p2')->forceFill(['state' => Researcher::HELD])->save();
        $talk = $this->talk();
        $rows = [$this->abstractRow(['people' => 'p1; p2'])];
        $output = $this->imported('abstracts', $rows);
        $this->assertStringContainsString("People connected with abstracts: 1\nLeft out because somebody objected: 1", $output);
        $this->assertSame(['p2'], $talk->fresh()->researchers->pluck('literature_key')->all());
        $this->assertSame([], People::public()->pluck('literature_key')->all());

        $only = $this->talk(['title' => 'Only somebody who objected']);
        $rows = [$this->abstractRow(['literature_id' => 'a5', 'title' => $only->title, 'people' => 'p1'])];
        $this->imported('abstracts', $rows);
        $this->assertSame([], $only->fresh()->researchers->all());
        $this->assertStringContainsString('Of these completed: 0', $this->imported('abstracts', $rows));
    }

    public function test_a_withheld_talk_gets_topics_and_still_no_recording(): void
    {
        $talk = $this->talk(['title' => WithheldTalks::TITLES[0]]);
        $this->imported('abstracts', [$this->abstractRow(['title' => WithheldTalks::TITLES[0]])]);
        $talk = $talk->fresh();
        $this->assertSame(['teams-and-coaching'], $talk->topicKeys());
        $this->assertNull($talk->recording_id);
        $this->assertFalse($talk->showsRecording());
    }

    public function test_a_withheld_row_with_a_recording_stops_the_import(): void
    {
        $talk = $this->talk(['title' => WithheldTalks::TITLES[0]]);
        DB::table('conference_abstracts')->where('id', $talk->id)->update(['recording_provider' => 'youtube', 'recording_id' => 'abcdefghijk']);
        $before = $this->everything();
        [$code, $output] = $this->import('abstracts', [$this->abstractRow(['title' => WithheldTalks::TITLES[0]])]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused rows 2 to 2 (WithheldTalkException). Nothing was imported.', $output);
        $this->assertSame($before, $this->everything());
    }

    #[DataProvider('meanwhile')]
    public function test_an_abstract_deleted_or_taken_since_the_plan_is_left_alone(string $what): void
    {
        $talk = $this->talk(['title' => 'Talk '.$what]);
        $done = false;
        DB::listen(function ($query) use (&$done, $talk, $what): void {
            // The last thing the plan reads are the people of the abstracts.
            if (! $done && str_contains($query->sql, 'work_researchers') && str_starts_with($query->sql, 'select')) {
                $done = true;
                $row = DB::table('conference_abstracts')->where('id', $talk->id);
                match ($what) {
                    'delete' => $row->delete(),
                    'take' => $row->update(['literature_id' => 'other']),
                    'rename' => $row->update(['title' => 'Quite another talk']),
                };
            }
        });
        $this->imported('abstracts', [$this->abstractRow(['literature_id' => 'a'.$what, 'title' => $talk->title])]);
        $this->assertTrue($done);
        $this->assertSame(0, DB::table('work_topics')->count());
        $this->assertSame(0, ConferenceAbstract::query()->where('literature_id', 'a'.$what)->count());
    }

    /** @return array<string, array{string}> */
    public static function meanwhile(): array
    {
        return ['deleted' => ['delete'], 'taken' => ['take'], 'given another title' => ['rename']];
    }

    public function test_a_second_run_changes_no_row_and_no_date(): void
    {
        $this->people();
        $this->talk();
        $this->imported('abstracts', [$this->abstractRow(['people' => 'p1'])]);
        $before = $this->everything();
        $this->travel(2)->days();
        $this->imported('abstracts', [$this->abstractRow(['people' => 'p1'])]);
        $this->assertSame($before, $this->everything(), 'No line in the log either.');
    }

    public function test_a_failure_in_the_middle_leaves_nothing_and_prints_no_cell(): void
    {
        $rows = [];
        foreach (range(1, 101) as $n) {
            $this->talk(['title' => 'Zebulon '.$n]);
            $rows[] = $this->abstractRow(['literature_id' => 'a'.$n, 'title' => 'Zebulon '.$n]);
        }
        $before = $this->everything();
        $inserts = 0;
        DB::listen(function ($query) use (&$inserts): void {
            if (preg_match('/^insert into .work_topics./', $query->sql) && ++$inserts === 2) {
                throw new RuntimeException('Zebulon');
            }
        });
        [$code, $output] = $this->import('abstracts', $rows);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused rows 102 to 102 (RuntimeException). Nothing was imported.', $output);
        $this->assertStringNotContainsString('Zebulon', $output);
        $this->assertSame($before, $this->everything());
    }

    public function test_the_trial_run_says_what_the_import_does_and_writes_nothing(): void
    {
        $this->people();
        $this->talk();
        $this->talk(['title' => 'Second']);
        $rows = [$this->abstractRow(['people' => 'p1; p2']), $this->abstractRow(['literature_id' => 'a2', 'title' => 'Second', 'method' => '']), $this->abstractRow(['literature_id' => 'a3', 'title' => 'Third'])];
        $before = $this->everything();
        [$code, $trial] = $this->import('abstracts', $rows, dry: true);
        $this->assertSame(0, $code);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists(LiteratureAbstractsFile::PATH);
        $lines = fn (string $text): array => array_values(preg_grep('/^(ERN|Of these|People|Left|No abs)/', explode("\n", $text)));
        $this->assertCount(5, $lines($trial));
        $this->assertSame($lines($trial), $lines($this->imported('abstracts', $rows)));
    }

    public function test_no_cell_in_the_output_or_the_log(): void
    {
        $this->people();
        $this->talk(['title' => 'Zebulon rides']);
        $row = $this->abstractRow(['title' => 'Zebulon rides', 'people' => 'p1']);
        $texts = [$this->import('abstracts', [$row], dry: true)[1], $this->imported('abstracts', [$row]), (string) $this->logged(),
            $this->import('abstracts', [['topics' => 'zebulon'] + $row])[1], $this->imported('abstracts', [['literature_id' => 'a2'] + $row])];
        foreach ($texts as $text) {
            foreach (['Zebulon', 'Alex', 'Example', 'a00001', 'ernc91'] as $word) {
                $this->assertStringNotContainsStringIgnoringCase($word, $text);
            }
        }
    }

    /** R1-93: the trial run lists a row for a check by hand. The correction of one talk must not send the row to the other one. */
    public function test_a_row_never_moves_to_another_talk_after_the_trial_run(): void
    {
        $this->people();
        $right = $this->talk();
        $wrong = $this->talk();
        [$code, $output] = $this->import('abstracts', [$this->abstractRow(['people' => 'p1'])], true);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('(skipped, check by hand): 1, rows 2', $output);
        $right->forceFill(['title' => 'A corrected title'])->save();
        $before = $this->everything();

        // The import alone, with the note of the trial run above.
        $code = Artisan::call('ern:import-literature', ['part' => 'abstracts']);
        $output = Artisan::output();
        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('Since the trial run, something changed on the platform for the rows of this file. This run changed nothing, and the file stays on the server.', $output);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists($this->path('abstracts'));
        $this->assertSame([], $wrong->fresh()->researchers->all());
    }

    /** What the team fills in after the trial run is kept, and it needs no new one. */
    public function test_normal_work_after_the_trial_run_does_not_stop_the_import(): void
    {
        $talk = $this->talk();
        $this->assertSame(0, $this->import('abstracts', [$this->abstractRow()], true)[0]);
        $talk->setMethod('survey');
        $talk->save();
        $this->talk(['title' => 'A talk that is in no row']);
        $this->assertSame(0, Artisan::call('ern:import-literature', ['part' => 'abstracts']), Artisan::output());
        $this->assertSame(['survey', 'a00001'], [$talk->fresh()->method, $talk->fresh()->literature_id]);
    }

    public function test_the_import_locks_the_talks_before_it_looks_at_them(): void
    {
        $this->talk();
        $this->assertLocksFirst(['conference_abstracts'], fn () => $this->imported('abstracts', [$this->abstractRow()]));
    }
}
