<?php

namespace Tests\Feature\Atlas;

use App\Models\Publication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-15: the links between works in links.json. */
class WorkLinksTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** @param  list<string>  $to */
    private function link(string $from, array $to, string $kind = 'cites'): void
    {
        DB::table('work_links')->insert(array_map(fn (string $id) => ['from_id' => $from, 'to_id' => $id, 'kind' => $kind], $to));
    }

    private function entry(string $id, array $guarded = []): Publication
    {
        return $this->publication([], ['literature_id' => $id, ...$guarded]);
    }

    public function test_links_follow_merges_over_several_steps(): void
    {
        $a = $this->entry('a');
        $kept = $this->entry('kept');
        $middle = $this->entry('middle', ['status' => Publication::MERGED, 'merged_into_id' => $kept->id]);
        $this->entry('gone', ['status' => Publication::MERGED, 'merged_into_id' => $middle->id]);
        $this->link('a', ['gone']);
        $this->link('gone', ['a']);

        $this->built();
        $this->assertSame([[[1], []], [[0], []]], $this->file('links'));
    }

    public function test_self_links_and_doubles_are_dropped(): void
    {
        $kept = $this->entry('kept');
        $this->entry('b');
        $this->entry('gone', ['status' => Publication::MERGED, 'merged_into_id' => $kept->id]);
        $this->link('kept', ['kept', 'gone', 'b']);
        $this->link('gone', ['kept', 'b']);
        $this->link('kept', ['gone', 'b'], 'similar');

        $this->built();
        $this->assertSame([[[1], [1]], [[], []]], $this->file('links'));
    }

    public function test_at_most_eight_similar_own_links_first_then_the_more_cited(): void
    {
        $kept = $this->entry('kept');
        foreach (range(1, 9) as $n) {
            $this->entry('w'.$n, ['citations' => $n]);
        }
        $this->entry('gone', ['status' => Publication::MERGED, 'merged_into_id' => $kept->id]);
        $this->link('kept', ['w1', 'w2'], 'similar');
        $this->link('gone', ['w1', 'w3', 'w4', 'w5', 'w6', 'w7', 'w8', 'w9'], 'similar');

        $this->built();
        $this->assertSame([2, 1, 9, 8, 7, 6, 5, 4], $this->file('links')[0][1]);
    }

    public function test_a_hidden_end_an_unknown_id_and_a_circle_of_merges_drop_the_link(): void
    {
        $this->entry('a');
        $this->entry('hidden', ['status' => Publication::HIDDEN]);
        $one = $this->entry('one');
        $two = $this->entry('two', ['status' => Publication::MERGED, 'merged_into_id' => $one->id]);
        $one->forceFill(['status' => Publication::MERGED, 'merged_into_id' => $two->id])->save();
        $this->link('a', ['hidden', 'one', 'nobody']);
        $this->link('hidden', ['a']);

        $this->built();
        $this->assertSame([[[], []]], $this->file('links'));
    }
}
