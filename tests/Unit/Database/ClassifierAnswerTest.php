<?php

namespace Tests\Unit\Database;

use App\Atlas\Topics;
use App\Database\Classifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R2-18: which answers of the article check are accepted. No request is made. */
class ClassifierAnswerTest extends TestCase
{
    /** @return list<string>|null */
    private function topics(string $topics, string $esports = 'true'): ?array
    {
        return Classifier::parse('{"esports": '.$esports.', "topics": '.$topics.', "reason": "x"}')['topics'] ?? null;
    }

    public function test_a_valid_answer_is_accepted(): void
    {
        $this->assertSame(
            ['esports' => true, 'topics' => ['mental-health', 'toxicity'], 'reason' => 'About player stress.'],
            Classifier::parse('{"esports": true, "topics": ["mental-health", "toxicity"], "reason": "About player stress."}'),
        );
    }

    public function test_a_code_fence_is_removed(): void
    {
        $this->assertSame(true, Classifier::parse("```json\n{\"esports\": true, \"topics\": [], \"reason\": \"x\"}\n```")['esports']);
        $this->assertSame(false, Classifier::parse("```\n{\"esports\": false, \"topics\": [], \"reason\": \"x\"}\n```")['esports']);
    }

    public function test_the_first_three_known_topics_stay_in_their_order(): void
    {
        $this->assertSame(['toxicity', 'education', 'integrity'], $this->topics('["toxicity", "education", "integrity", "mental-health"]'));
        // Unknown ones and repeats do not take a place; an earlier topic is unknown.
        $this->assertSame(['toxicity', 'education'], $this->topics('["cooking", "Psychology", " Toxicity ", "toxicity", "education"]'));
        $this->assertSame([], $this->topics('["cooking"]'));
    }

    public function test_topics_are_dropped_when_the_article_is_not_esports(): void
    {
        $this->assertSame([], $this->topics('["mental-health"]', 'false'));
    }

    public function test_the_prompt_names_every_topic_with_its_sentence(): void
    {
        $this->assertCount(20, Topics::keys());
        foreach (Topics::keys() as $key) {
            $this->assertStringContainsString("\n".$key.': '.Topics::label($key).'. '.Topics::about($key)."\n", Classifier::system());
        }
        $this->assertStringNotContainsString('{topics}', Classifier::system());
        $this->assertStringNotContainsString('Law and governance', Classifier::system());
    }

    public function test_the_three_longest_keys_fit_the_column(): void
    {
        $lengths = array_map(strlen(...), Topics::keys());
        rsort($lengths);
        $this->assertLessThanOrEqual(130, array_sum(array_slice($lengths, 0, Topics::MAX_PER_WORK)) + 2);
    }

    public function test_the_reason_is_cut_to_20_words_and_cleaned(): void
    {
        $words = implode(' ', array_map(fn ($n) => 'w'.$n, range(1, 30)));
        $answer = Classifier::parse(json_encode(['esports' => true, 'topics' => [], 'reason' => "  line\none\t\x07 ".$words]));
        $this->assertSame('line one w1 w2 w3 w4 w5 w6 w7 w8 w9 w10 w11 w12 w13 w14 w15 w16 w17 w18', $answer['reason']);
        $this->assertNull(Classifier::parse('{"esports": true, "topics": [], "reason": "   "}')['reason']);
    }

    /** @return array<string, array{string}> */
    public static function wrongShapes(): array
    {
        return [
            'not json' => ['Yes, this is about esports.'],
            'empty' => [''],
            'list' => ['[true, null, "x"]'],
            'empty object' => ['{}'],
            'extra key' => ['{"esports": true, "topics": [], "reason": "x", "confidence": 1}'],
            'missing key' => ['{"esports": true, "reason": "x"}'],
            'esports as string' => ['{"esports": "true", "topics": [], "reason": "x"}'],
            'topics as text' => ['{"esports": true, "topics": "toxicity", "reason": "x"}'],
            'topics as null' => ['{"esports": true, "topics": null, "reason": "x"}'],
            'topics as object' => ['{"esports": true, "topics": {"a": "toxicity"}, "reason": "x"}'],
            'a number among the topics' => ['{"esports": true, "topics": ["toxicity", 3], "reason": "x"}'],
            'a list among the topics' => ['{"esports": true, "topics": [["toxicity"]], "reason": "x"}'],
            'the form with one topic' => ['{"esports": true, "topic": "Psychology", "reason": "x"}'],
            'reason as null' => ['{"esports": true, "topics": [], "reason": null}'],
            'text around json' => ['Here: {"esports": true, "topics": [], "reason": "x"}'],
        ];
    }

    #[DataProvider('wrongShapes')]
    public function test_a_wrong_shape_is_refused(string $text): void
    {
        $this->assertNull(Classifier::parse($text));
    }
}
