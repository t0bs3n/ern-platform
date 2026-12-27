<?php

namespace Tests\Feature\Console;

use App\Atlas\LiteratureLinksFile;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesLiteratureFiles;
use Tests\TestCase;

/** R9-10: ern:import-literature links. Every work is invented. */
class ImportLiteratureLinksTest extends TestCase
{
    use MakesLiteratureFiles;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 12:00');
        foreach (['w1', 'w2', 'w3'] as $id) {
            $this->entry($id);
        }
    }

    private function entry(string $id, string $status = Publication::PUBLISHED): void
    {
        Publication::factory()->create()->forceFill(['literature_id' => $id, 'status' => $status])->save();
    }

    /** @return array<string, string> */
    private function link(string $from, string $to, string $kind = 'cites'): array
    {
        return ['from' => $from, 'to' => $to, 'kind' => $kind];
    }

    /** @return list<string> */
    private function stored(): array
    {
        return DB::table('work_links')->get()->map(fn ($row) => $row->from_id.' '.$row->to_id.' '.$row->kind)->sort()->values()->all();
    }

    public function test_the_file_replaces_all_old_links(): void
    {
        $this->imported('links', [$this->link('w1', 'w2'), $this->link('w1', 'w3', 'similar')]);
        $output = $this->imported('links', [$this->link('w2', 'w3'), $this->link('w1', 'w2'), $this->link('w3', 'w2', 'similar')]);

        $this->assertSame(['w1 w2 cites', 'w2 w3 cites', 'w3 w2 similar'], $this->stored());
        $this->assertStringContainsString("Links to store: 3 (cites 2, similar 1)\nThe same link twice (kept once): 0\nLeft out, because an id is not in the database: 0\nLinks stored until now: 2\n", $output);
        $this->assertSame('links: 3 stored', $this->logged());
        Storage::disk('local')->assertMissing(LiteratureLinksFile::PATH);
    }

    public function test_a_failure_after_the_delete_leaves_the_old_links(): void
    {
        $this->imported('links', [$this->link('w1', 'w2')]);
        $before = $this->everything();
        DB::listen(function ($query): void {
            if (preg_match('/^insert into .work_links./', $query->sql)) {
                throw new RuntimeException('w3');
            }
        });
        [$code, $output] = $this->import('links', [$this->link('w2', 'w3')]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The database refused rows 2 to 2 (RuntimeException). Nothing was imported.', $output);
        $this->assertStringContainsString('The file is still on the server. Delete it', $output);
        $this->assertStringNotContainsString('real names', $output);
        $this->assertSame($before, $this->everything());
    }

    public function test_the_refused_rows_are_named_by_the_numbers_of_the_file(): void
    {
        DB::listen(function ($query): void {
            if (preg_match('/^insert into .work_links./', $query->sql)) {
                throw new RuntimeException;
            }
        });
        $empty = ['from' => '', 'to' => '', 'kind' => ''];
        $output = $this->import('links', [$empty, $this->link('w1', 'w2'), $this->link('w1', 'w2'), $empty, $this->link('w2', 'w3')])[1];
        $this->assertStringContainsString('refused rows 3 to 6 ', $output);
    }

    public function test_works_and_abstracts_can_be_linked_both_ways(): void
    {
        ConferenceAbstract::factory()->create(['conference_id' => Conference::factory()])->forceFill(['literature_id' => 'a1'])->save();
        $this->imported('links', [$this->link('w1', 'a1'), $this->link('a1', 'w1'), $this->link('a1', 'w1', 'similar')]);
        $this->assertSame(['a1 w1 cites', 'a1 w1 similar', 'w1 a1 cites'], $this->stored());
    }

    public function test_ids_of_hidden_and_merged_entries_count_as_known_and_others_are_left_out(): void
    {
        $this->entry('h1', Publication::HIDDEN);
        $this->entry('m1', Publication::MERGED);
        $output = $this->imported('links', [$this->link('w1', 'h1'), $this->link('m1', 'w1'), $this->link('w1', 'x1'), $this->link('x1', 'w1')]);
        $this->assertSame(['m1 w1 cites', 'w1 h1 cites'], $this->stored());
        $this->assertStringContainsString('Left out, because an id is not in the database: 2', $output);
    }

    public function test_a_file_without_a_known_link_leaves_the_old_ones(): void
    {
        $this->imported('links', [$this->link('w1', 'w2')]);
        $before = $this->everything();
        foreach ([true, false] as $dry) {
            [$code, $output] = $this->import('links', [$this->link('x1', 'x2')], $dry);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('No link connects two works that are in the database.', $output);
        }
        Storage::disk('local')->put(LiteratureLinksFile::PATH, "from,to,kind\n");
        $this->assertSame(1, $this->start('links')[0]);
        $this->assertSame($before, $this->everything());
    }

    #[DataProvider('wrongValues')]
    public function test_each_wrong_value_refuses_the_file(string $from, string $to, string $kind, string $word): void
    {
        $this->imported('links', [$this->link('w3', 'w1')]);
        $before = $this->everything();
        [$code, $output] = $this->import('links', [$this->link('w1', 'w2'), $this->link($from, $to, $kind)]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString("Problems: 1\nRow 3: ".$word."\n", $output);
        $this->assertSame($before, $this->everything());
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function wrongValues(): array
    {
        return [
            'no from' => ['', 'w2', 'cites', 'from missing'],
            'no to' => ['w1', '', 'cites', 'to missing'],
            'from' => ['W 1', 'w2', 'cites', 'from not in the form'],
            'to' => ['w1', 'w_2', 'cites', 'to not in the form'],
            'no kind' => ['w1', 'w2', '', 'kind not cites or similar'],
            'another kind' => ['w1', 'w2', 'likes', 'kind not cites or similar'],
            'kind with a capital' => ['w1', 'w2', 'Cites', 'kind not cites or similar'],
            'itself' => ['w1', 'w1', 'cites', 'from and to are the same'],
        ];
    }

    public function test_the_ninth_similar_work_is_refused_and_a_repeat_does_not_count(): void
    {
        $rows = array_map(fn (int $n) => $this->link('w1', 's'.$n, 'similar'), range(1, 8));
        $rows[] = $this->link('w1', 's8', 'similar');
        $rows[] = $this->link('w1', 'w2', 'cites');
        $this->entry('s8');
        $output = $this->imported('links', $rows);
        $this->assertStringContainsString('The same link twice (kept once): 1', $output);
        $this->assertSame(['w1 s8 similar', 'w1 w2 cites'], $this->stored());

        $rows[] = $this->link('w1', 's9', 'similar');
        $this->assertStringContainsString('Row 12: more than 8 similar', $this->import('links', $rows)[1]);
    }

    public function test_a_second_run_changes_nothing_and_logs_nothing(): void
    {
        $rows = [$this->link('w1', 'w2'), $this->link('w2', 'w1')];
        $this->imported('links', $rows);
        $before = $this->everything();
        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $writes += preg_match('/^(insert|delete|update)(?!.*system_values)/', $query->sql); // Not the note of the trial run.
        });
        $this->assertStringContainsString('The links are the same as before: nothing to change.', $this->imported('links', array_reverse($rows)));
        $this->assertSame([0, $before], [$writes, $this->everything()]);
    }

    public function test_the_trial_run_writes_nothing(): void
    {
        $before = $this->everything();
        [$code, $output] = $this->import('links', [$this->link('w1', 'w2')], dry: true);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Links to store: 1', $output);
        $this->assertSame($before, $this->everything());
        Storage::disk('local')->assertExists(LiteratureLinksFile::PATH);
    }

    public function test_more_than_150000_rows_or_5_mb_are_refused(): void
    {
        Storage::disk('local')->put(LiteratureLinksFile::PATH, "from,to,kind\n".str_repeat("w1,w2,cites\n", 150001));
        $this->assertStringContainsString('The file has more than 150000 rows.', $this->start('links')[1]);
        Storage::disk('local')->put(LiteratureLinksFile::PATH, "from,to,kind\n".str_repeat(' ', 5 * 1024 * 1024));
        $this->assertStringContainsString('The file is larger than 5 MB.', $this->start('links')[1]);
    }

    public function test_no_id_in_the_output_or_the_log(): void
    {
        $this->entry('zebulon1');
        $texts = [$this->imported('links', [$this->link('zebulon1', 'w2'), $this->link('zebulon1', 'zebulon2')]), (string) $this->logged(), $this->import('links', [$this->link('zebulon1', 'zebulon1')])[1]];
        $this->assertStringNotContainsString('zebulon', implode($texts));
    }

    /** R1-92: the links of a file replace all links, so only the file that the trial run has shown may do it. */
    public function test_replacing_a_trial_file_cannot_silently_replace_the_graph(): void
    {
        $full = [$this->link('w1', 'w2'), $this->link('w2', 'w3')];
        $this->assertSame(0, $this->import('links', $full, true)[0]);
        $this->imported('links', $full);
        $before = $this->stored();
        $this->assertCount(2, $before);
        $this->assertSame(0, $this->import('links', $full, true)[0]);
        $place = fn (array $rows) => Storage::disk('local')->put(LiteratureLinksFile::PATH, $this->csv($rows, LiteratureLinksFile::COLUMNS));
        $only = fn (): int => Artisan::call('ern:import-literature', ['part' => 'links']);

        $place([$this->link('w1', 'w2')]);
        $this->assertSame(1, $only());
        $this->assertStringContainsString('There is no green trial run for exactly this file. This run changed nothing, and the file stays on the server.', Artisan::output());
        $this->assertSame($before, $this->stored());
        Storage::disk('local')->assertExists(LiteratureLinksFile::PATH);

        // A trial run of the smaller file shows its numbers. Then it is somebody's decision.
        $this->assertSame(0, $this->start('links', true)[0]);
        $this->assertSame(0, $only());
        $this->assertSame(['w1 w2 cites'], $this->stored());
    }
}
