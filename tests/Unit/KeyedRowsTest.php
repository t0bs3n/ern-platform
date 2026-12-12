<?php

namespace Tests\Unit;

use App\Casts\KeyedRows;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

class KeyedRowsTest extends TestCase
{
    private function model(): Model
    {
        return new class extends Model {};
    }

    public function test_rows_read_back_in_the_given_key_order_as_mysql_sorts_json_keys(): void
    {
        $cast = new KeyedRows('heading', 'text');
        // MySQL's JSON type returns {"text": ..., "heading": ...} for a row saved as {heading, text}.
        $stored = '[{"text": "One", "heading": "Intro"}, {"text": "Two", "heading": ""}]';

        $this->assertSame(
            [['heading' => 'Intro', 'text' => 'One'], ['heading' => '', 'text' => 'Two']],
            $cast->get($this->model(), 'sections', $stored, []),
        );
    }

    public function test_other_keys_follow_and_plain_values_pass_through(): void
    {
        $cast = new KeyedRows('label', 'text');

        $this->assertSame(
            [['label' => 'A', 'text' => 'B', 'extra' => 1], 'plain'],
            $cast->get($this->model(), 'facts', '[{"extra": 1, "text": "B", "label": "A"}, "plain"]', []),
        );
    }

    public function test_null_and_broken_values(): void
    {
        $cast = new KeyedRows('label', 'text');

        $this->assertNull($cast->get($this->model(), 'facts', null, []));
        $this->assertNull($cast->get($this->model(), 'facts', 'not json', []));
        $this->assertNull($cast->set($this->model(), 'facts', null, []));
        $this->assertSame('[{"label":"A","text":"B"}]', $cast->set($this->model(), 'facts', [['label' => 'A', 'text' => 'B']], []));
    }
}
