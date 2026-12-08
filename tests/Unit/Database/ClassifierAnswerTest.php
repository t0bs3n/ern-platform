<?php

namespace Tests\Unit\Database;

use App\Database\Classifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R2-18: which answers of the article check are accepted. No request is made. */
class ClassifierAnswerTest extends TestCase
{
    public function test_a_valid_answer_is_accepted(): void
    {
        $this->assertSame(
            ['esports' => true, 'topic' => 'Psychology', 'reason' => 'About player stress.'],
            Classifier::parse('{"esports": true, "topic": "Psychology", "reason": "About player stress."}'),
        );
    }

    public function test_a_code_fence_is_removed(): void
    {
        $this->assertSame(true, Classifier::parse("```json\n{\"esports\": true, \"topic\": null, \"reason\": \"x\"}\n```")['esports']);
        $this->assertSame(false, Classifier::parse("```\n{\"esports\": false, \"topic\": null, \"reason\": \"x\"}\n```")['esports']);
    }

    public function test_the_topic_is_matched_in_any_case_and_stored_in_canonical_spelling(): void
    {
        $this->assertSame('Law and governance', Classifier::parse('{"esports": true, "topic": " law AND governance ", "reason": "x"}')['topic']);
    }

    public function test_an_unknown_topic_becomes_null(): void
    {
        $this->assertNull(Classifier::parse('{"esports": true, "topic": "Cooking", "reason": "x"}')['topic']);
    }

    public function test_a_topic_is_dropped_when_the_article_is_not_esports(): void
    {
        $this->assertNull(Classifier::parse('{"esports": false, "topic": "Psychology", "reason": "x"}')['topic']);
    }

    public function test_the_reason_is_cut_to_20_words_and_cleaned(): void
    {
        $words = implode(' ', array_map(fn ($n) => 'w'.$n, range(1, 30)));
        $answer = Classifier::parse(json_encode(['esports' => true, 'topic' => null, 'reason' => "  line\none\t\x07 ".$words]));
        $this->assertSame('line one w1 w2 w3 w4 w5 w6 w7 w8 w9 w10 w11 w12 w13 w14 w15 w16 w17 w18', $answer['reason']);
        $this->assertNull(Classifier::parse('{"esports": true, "topic": null, "reason": "   "}')['reason']);
    }

    /** @return array<string, array{string}> */
    public static function wrongShapes(): array
    {
        return [
            'not json' => ['Yes, this is about esports.'],
            'empty' => [''],
            'list' => ['[true, null, "x"]'],
            'empty object' => ['{}'],
            'extra key' => ['{"esports": true, "topic": null, "reason": "x", "confidence": 1}'],
            'missing key' => ['{"esports": true, "reason": "x"}'],
            'esports as string' => ['{"esports": "true", "topic": null, "reason": "x"}'],
            'topic as number' => ['{"esports": true, "topic": 3, "reason": "x"}'],
            'reason as null' => ['{"esports": true, "topic": null, "reason": null}'],
            'text around json' => ['Here: {"esports": true, "topic": null, "reason": "x"}'],
        ];
    }

    #[DataProvider('wrongShapes')]
    public function test_a_wrong_shape_is_refused(string $text): void
    {
        $this->assertNull(Classifier::parse($text));
    }
}
