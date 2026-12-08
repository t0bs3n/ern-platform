<?php

namespace Tests\Feature\Teaching;

use App\Models\TeachingLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

/** R3-01: the teaching log holds ids and action words only. */
class TeachingLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_action_word_is_at_most_20_characters_of_small_letters_and_underscores(): void
    {
        $this->assertCount(24, TeachingLog::ACTIONS);
        $this->assertSame(TeachingLog::ACTIONS, array_values(array_unique(TeachingLog::ACTIONS)));
        foreach (TeachingLog::ACTIONS as $word) {
            $this->assertMatchesRegularExpression('/^[a-z_]{1,20}$/', $word);
        }
    }

    public function test_a_line_can_be_written_for_every_action_word(): void
    {
        foreach (TeachingLog::ACTIONS as $word) {
            TeachingLog::write($word, null, 5, 6, '1.3');
        }
        $this->assertSame(24, TeachingLog::count());
        $line = TeachingLog::first();
        $this->assertSame(5, $line->teaching_unit_id);
        $this->assertSame(6, $line->lecture_proposal_id);
        $this->assertNotNull($line->created_at);
    }

    public function test_an_unknown_action_word_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TeachingLog::write('free_text', null);
    }

    public function test_detail_is_cut_to_60_characters(): void
    {
        TeachingLog::write(TeachingLog::STEP, null, null, null, str_repeat('x', 100));
        $this->assertSame(60, mb_strlen(TeachingLog::first()->detail));
    }

    public function test_a_line_has_no_updated_at(): void
    {
        $this->assertFalse(Schema::hasColumn('teaching_log', 'updated_at'));
        $this->assertNull(TeachingLog::UPDATED_AT);
    }
}
