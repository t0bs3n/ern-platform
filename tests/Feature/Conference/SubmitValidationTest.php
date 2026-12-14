<?php

namespace Tests\Feature\Conference;

use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/** R5-03: what the Submit tab accepts and refuses, in the words of the mockup. Invented data only. */
class SubmitValidationTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
        Mail::fake();
    }

    /** @return array<string, array{string, string}> */
    public static function requiredFields(): array
    {
        $need = 'This field is needed.';
        $section = 'Every abstract has this section.';

        return [
            'title' => ['sub_title', $need], 'format' => ['sub_format', 'Please choose one.'], 'strand' => ['sub_strand', 'Please choose one.'],
            'name' => ['sub_name', $need], 'email' => ['sub_email', 'Enter an e-mail address, for example you@university.edu.'], 'affiliation' => ['sub_affiliation', $need],
            'introduction' => ['sub_s0', $section], 'purpose' => ['sub_s1', $section], 'methods' => ['sub_s2', $section],
            'results' => ['sub_s3', $section], 'implications' => ['sub_s4', $section], 'conclusion' => ['sub_s5', $section],
            'keywords' => ['sub_keywords', 'Enter three to five keywords, separated by commas.'],
            'registration box' => ['sub_registration', 'Please confirm this.'], 'agreement box' => ['sub_agreed', 'Please confirm this.'],
        ];
    }

    #[DataProvider('requiredFields')]
    public function test_each_required_field(string $field, string $message): void
    {
        foreach (['missing', 'empty', 'spaces'] as $how) {
            $data = $this->valid();
            if ($how === 'missing') {
                unset($data[$field]);
            } else {
                $data[$field] = $how === 'empty' ? '' : "  \n ";
            }

            $page = $this->send($data)->assertStatus(422)->assertSee($message, false);
            $this->assertStringContainsString('id="f-'.$field.'-err"', $page->getContent(), $how);
            $page->assertSee('Not sent.')->assertSee($field === 'sub_s1' ? 'An invented introduction.' : 'An invented purpose.', false)->assertSee('Please check the marked field.')->assertDontSee('Thank you, your abstract is submitted');
        }
        $this->assertSame(0, Submission::count());
        Mail::assertNothingSent();
    }

    public function test_the_references_and_co_authors_are_optional(): void
    {
        $this->send($this->valid(['sub_references' => '', 'sub_coauthors' => '', 'sub_days' => []]))->assertOk()->assertSee('Thank you, your abstract is submitted');
        $row = Submission::sole();
        $this->assertNull($row->reference_list);
        $this->assertNull($row->coauthors);
        $this->assertNull($row->unavailable_days);
    }

    /** @return array<string, array{string, int, string}> */
    public static function lengths(): array
    {
        return [
            'title' => ['sub_title', 300, 'This is too long.'], 'name' => ['sub_name', 120, 'This is too long.'],
            'affiliation' => ['sub_affiliation', 150, 'This is too long.'], 'section' => ['sub_s2', 6000, 'This is too long.'],
            'co-authors' => ['sub_coauthors', 650, 'This is too long.'], 'keywords' => ['sub_keywords', 400, 'This is too long.'],
        ];
    }

    #[DataProvider('lengths')]
    public function test_each_length_limit_at_the_limit_and_one_above(string $field, int $limit, string $message): void
    {
        // Every word is one letter long, so a section of 6,000 characters is far above the word limit: lift it for this test.
        $this->conference->forceFill(['submission_word_limit' => 2000])->save();
        $text = fn (int $n) => $field === 'sub_keywords' ? $this->keywordsOf($n) : ($field === 'sub_coauthors' ? 'Bo, '.str_repeat('u', $n - 4) : str_repeat('x', $n));

        // The section is one long word, so the count is one word: the limit of words does not interfere.
        $this->send($this->valid([$field => $text($limit)]))->assertOk()->assertSee('Thank you, your abstract is submitted');
        $this->assertSame(1, Submission::count());

        $this->send($this->valid([$field => $text($limit + 1)]))->assertStatus(422)->assertSee($message);
        $this->assertSame(1, Submission::count());
    }

    /** Three to five keywords with exactly $length characters in all, each at most 60. */
    private function keywordsOf(int $length): string
    {
        $pieces = [str_repeat('a', 59), str_repeat('b', 59), str_repeat('c', 59), str_repeat('d', 59), str_repeat('e', 59), str_repeat('f', 59), str_repeat('g', 59)];
        $text = implode(', ', array_slice($pieces, 0, 5));
        // 5 x 59 + 4 x 2 = 303; pad the first keyword to reach the length: the keywords are too many characters, not too many pieces.
        $pad = $length - strlen($text);

        return str_repeat('a', 59 + min($pad, 1)).($pad > 1 ? str_repeat(' ', $pad - 1) : '').', '.implode(', ', array_slice($pieces, 1, 4));
    }

    public function test_a_crlf_text_at_the_browser_limit_is_accepted(): void
    {
        $this->conference->forceFill(['submission_word_limit' => 2000])->save();
        // 650 characters counted with one character per line break, as the browser counts for maxlength; sent with two.
        $lines = array_fill(0, 9, str_repeat('c', 60));
        $coauthors = implode("\n", $lines);
        $coauthors .= "\n".str_repeat('v', 650 - strlen($coauthors) - 1);
        $this->assertSame(650, strlen($coauthors));
        $crlf = str_replace("\n", "\r\n", $coauthors);
        $this->assertGreaterThan(650, strlen($crlf));

        $section = implode("\n", array_fill(0, 99, str_repeat('x', 59)));
        $section .= str_repeat('y', 6000 - strlen($section));
        $this->assertSame(6000, strlen($section));
        $sectionCrlf = str_replace("\n", "\r\n", $section);
        $this->assertGreaterThan(6000, strlen($sectionCrlf));

        $this->send($this->valid(['sub_coauthors' => $crlf, 'sub_s1' => $sectionCrlf]))->assertOk()->assertSee('Thank you, your abstract is submitted');
        $row = Submission::sole();
        $this->assertStringNotContainsString("\r", (string) $row->coauthors);
        $this->assertStringNotContainsString("\r", $row->sectionText('Purpose'));
        $this->assertSame(6000, mb_strlen($row->sectionText('Purpose')));
    }

    public function test_the_name_of_a_guest_is_at_most_120_characters_and_the_column_is_not_the_limit(): void
    {
        $this->send($this->valid(['sub_name' => str_repeat('n', 120)]))->assertOk();
        $this->send($this->valid(['sub_name' => str_repeat('n', 121)]))->assertStatus(422)->assertSee('This is too long.');
        $this->assertSame(1, Submission::count());
    }

    public function test_the_address_must_be_valid_and_at_most_255_characters(): void
    {
        foreach (['not-an-address', 'two@@example.test', 'x@'.str_repeat('a', 250).'.test', 'a b@example.test'] as $bad) {
            $this->send($this->valid(['sub_email' => $bad]))->assertStatus(422)->assertSee('Enter an e-mail address, for example you@university.edu.');
        }
        $this->assertSame(0, Submission::count());
    }

    /** @return array<string, array{string, bool}> */
    public static function keywordCases(): array
    {
        return [
            'two' => ['one, two', false], 'three' => ['one, two, three', true], 'five' => ['one, two, three, four, five', true],
            'six' => ['one, two, three, four, five, six', false], 'empty pieces dropped' => ['one,, two, ,three,', true],
            'empty pieces do not count' => ['one, two,, ,', false], 'phrases' => ['esports research, game design, teams', true],
        ];
    }

    #[DataProvider('keywordCases')]
    public function test_keywords_two_and_six_are_refused_three_and_five_pass(string $keywords, bool $passes): void
    {
        $response = $this->send($this->valid(['sub_keywords' => $keywords]));

        if ($passes) {
            $response->assertOk()->assertSee('Thank you, your abstract is submitted');
            $this->assertSame(1, Submission::count());
        } else {
            $response->assertStatus(422)->assertSee('Enter three to five keywords, separated by commas.');
            $this->assertSame(0, Submission::count());
        }
    }

    public function test_keywords_are_stored_trimmed_without_empty_pieces(): void
    {
        $this->send($this->valid(['sub_keywords' => ' one ,, two,three , ']))->assertOk();

        $this->assertSame('one, two, three', Submission::sole()->keywords);
    }

    public function test_a_long_keyword_and_a_long_coauthor_name_are_refused(): void
    {
        $this->send($this->valid(['sub_keywords' => 'one, two, '.str_repeat('k', 61)]))->assertStatus(422)->assertSee('Each keyword can have at most 60 characters.');
        $this->send($this->valid(['sub_keywords' => 'one, two, '.str_repeat('k', 60)]))->assertOk();

        $this->send($this->valid(['sub_coauthors' => str_repeat('n', 121).', Example University (example)']))->assertStatus(422)->assertSee('Each name can have at most 120 characters.');
        $this->send($this->valid(['sub_coauthors' => str_repeat('n', 121)]))->assertStatus(422)->assertSee('Each name can have at most 120 characters.');
        $this->send($this->valid(['sub_coauthors' => str_repeat('n', 120).', '.str_repeat('u', 100)]))->assertOk();
    }

    public function test_co_authors_at_most_29_lines(): void
    {
        $lines = fn (int $n) => implode("\n", array_map(fn (int $i) => 'A'.$i.', U', range(1, $n)));

        $this->send($this->valid(['sub_coauthors' => $lines(29)]))->assertOk();
        $this->send($this->valid(['sub_coauthors' => $lines(30)]))->assertStatus(422)->assertSee('Use at most 29 lines.');
        // Blank lines do not count as lines.
        $this->send($this->valid(['sub_coauthors' => "A1, U\n\n\nA2, U"]))->assertOk();
        $this->assertSame(2, Submission::count());
    }

    public function test_references_at_most_80_lines_of_1000_characters(): void
    {
        $this->conference->forceFill(['submission_word_limit' => 2000])->save();
        $lines = fn (int $n) => implode("\n", array_fill(0, $n, 'R.'));

        $this->send($this->valid(['sub_references' => $lines(80)]))->assertOk();
        $this->send($this->valid(['sub_references' => $lines(81)]))->assertStatus(422)->assertSee('Use at most 80 lines.');
        $this->send($this->valid(['sub_references' => str_repeat('r', 1000)]))->assertOk();
        $this->send($this->valid(['sub_references' => str_repeat('r', 1001)]))->assertStatus(422)->assertSee('Each reference can have at most 1,000 characters.');
        $this->assertSame(2, Submission::count());
    }

    /** One long section of $n words, the other five sections one word each, no references. */
    private function wordsOf(int $n): array
    {
        return $this->valid([
            'sub_s0' => trim(str_repeat('word ', $n - 5)), 'sub_s1' => 'a', 'sub_s2' => 'b', 'sub_s3' => 'c', 'sub_s4' => 'd', 'sub_s5' => 'e', 'sub_references' => '',
        ]);
    }

    public function test_the_word_limit_at_the_limit_passes_and_one_above_is_refused_with_the_count(): void
    {
        $this->send($this->wordsOf(500))->assertOk()->assertSee('Thank you, your abstract is submitted');
        $this->assertSame(1, Submission::count());

        $page = $this->send($this->wordsOf(503))->assertStatus(422)
            ->assertSee('The abstract has 503 words. The limit is 500, including references.')
            ->assertSee('<strong>503</strong> of 500 words, 3 too many', false)->assertSee('Not sent.');
        $this->assertMatchesRegularExpression('#<p class="x-small x-over" id="sub-count"#', $page->getContent());
        $this->assertSame(1, Submission::count());
    }

    public function test_the_references_count_towards_the_limit(): void
    {
        $data = $this->wordsOf(500);
        $data['sub_references'] = 'one more';

        $this->send($data)->assertStatus(422)->assertSee('The abstract has 502 words. The limit is 500, including references.');
    }

    public function test_the_limit_of_the_conference_is_used(): void
    {
        $this->conference->forceFill(['submission_word_limit' => 100])->save();

        $this->send($this->wordsOf(101))->assertStatus(422)->assertSee('The abstract has 101 words. The limit is 100, including references.');
        $this->send($this->wordsOf(100))->assertOk();
    }

    public function test_the_server_count_matches_the_mockup_rule_with_tabs_and_line_breaks(): void
    {
        $data = $this->valid([
            'sub_s0' => "one\ttwo  three\r\nfour\n\nfive", 'sub_s1' => "  six\u{00A0}seven  ", 'sub_s2' => 'x', 'sub_s3' => 'eight', 'sub_s4' => 'nine', 'sub_s5' => 'ten',
            'sub_references' => "eleven twelve\r\n\r\nthirteen",
        ]);

        $this->send($data, 'preview')->assertOk()->assertSee('14 of 500 words');
    }

    public function test_an_unknown_strand_format_or_day_is_refused(): void
    {
        $this->send($this->valid(['sub_strand' => 'Invented strand']))->assertStatus(422)->assertSee('Please choose one.');
        $this->send($this->valid(['sub_format' => 'keynote']))->assertStatus(422)->assertSee('Please choose one.');
        $this->send($this->valid(['sub_days' => ['2027-11-12']]))->assertStatus(422)->assertSee('Please choose one.');
        $this->send($this->valid(['sub_days' => ['2027-11-10', '2027-11-10']]))->assertStatus(422)->assertSee('Please choose one.');
        $this->send($this->valid(['sub_days' => 'tomorrow']))->assertStatus(422)->assertSee('Please choose one.');
        $this->send($this->valid(['sub_days' => [['x']]]))->assertStatus(422);
        $this->assertSame(0, Submission::count());
    }

    public function test_a_forged_list_gives_a_field_error(): void
    {
        foreach (['sub_title', 'sub_s0', 'sub_keywords', 'sub_affiliation', 'sub_format', 'sub_registration', 'sub_references'] as $field) {
            $response = $this->send($this->valid([$field => ['injected']]));
            $this->assertContains($response->getStatusCode(), $field === 'sub_references' ? [200] : [422], $field);
        }
        $this->send($this->valid(['sub_title' => ['injected']]))->assertStatus(422)->assertSee('This field is needed.');
        $this->send(['do' => 'x', 'sub_title' => ['a' => ['b']]] + $this->valid(), 'preview')->assertStatus(422);
    }

    public function test_posted_internal_fields_are_ignored(): void
    {
        $this->send($this->valid(['status' => 'accepted', 'reference' => 'HACK-999', 'user_id' => 999, 'token_hash' => str_repeat('a', 64), 'conference_id' => 999, 'submitted_at' => '2001-01-01', 'editor_conflict' => '1']))->assertOk();

        $row = Submission::sole();
        $this->assertSame(Submission::SUBMITTED, $row->status);
        $this->assertSame('EXNEXT-001', $row->reference);
        $this->assertNull($row->user_id);
        $this->assertNotSame(str_repeat('a', 64), $row->token_hash);
        $this->assertSame($this->conference->id, $row->conference_id);
        $this->assertFalse((bool) $row->editor_conflict);
        $this->assertTrue($row->submitted_at->isSameDay(now()));
    }

    public function test_errors_keep_the_text_without_the_session(): void
    {
        $marker = 'zq7marker';
        $data = $this->valid(['sub_title' => $marker.' title', 'sub_s0' => $marker.' introduction', 'sub_name' => $marker.' name', 'sub_email' => $marker.'@example.test', 'sub_keywords' => $marker]);

        /** @var TestResponse $response */
        $response = $this->send($data)->assertStatus(422)->assertSee($marker.' title')->assertSee($marker.' introduction')->assertSee($marker.' name')->assertSessionHasNoErrors();

        $this->assertStringNotContainsString($marker, json_encode(session()->all()));
        $this->assertStringNotContainsString($marker, (string) json_encode(\DB::table('sessions')->get()));
        $this->assertSame([], session()->get('_old_input', []));
        $this->assertSame(0, Submission::count());
        $this->assertNotNull($response);
    }

    public function test_the_first_refused_field_gets_the_focus(): void
    {
        $page = $this->send($this->valid(['sub_affiliation' => '', 'sub_s0' => '']))->assertStatus(422)->getContent();

        $this->assertMatchesRegularExpression('#id="f-sub_affiliation"[^>]* autofocus#', $page);
        $this->assertDoesNotMatchRegularExpression('#id="f-sub_s0"[^>]* autofocus#', $page);
    }

    public function test_the_longest_accepted_references_are_stored(): void
    {
        // 80 lines of 4-byte characters, 16,000 characters in all: 64,000 bytes, which a text column holds.
        $line = str_repeat("\u{1F600}", 199);
        $references = implode("\n", array_fill(0, 79, $line))."\n".str_repeat("\u{1F600}", 16000 - 79 * 200);
        $this->assertSame(16000, mb_strlen($references));

        $this->send($this->valid(['sub_references' => $references]))->assertOk()->assertSee('Thank you, your abstract is submitted');
        $this->assertSame($references, Submission::sole()->reference_list);

        $this->send($this->valid(['sub_references' => $references.'x']))->assertStatus(422)->assertSee('This is too long.');
        $this->assertSame(1, Submission::count());
    }

    public function test_text_that_is_not_valid_utf8_counts_as_empty(): void
    {
        $this->send($this->valid(['sub_s2' => "bad \xff text"]))->assertStatus(422)->assertSee('Every abstract has this section.');
        $this->send($this->valid(['sub_title' => "bad \xff title"]))->assertStatus(422)->assertSee('This field is needed.');
        $this->send($this->valid(['sub_days' => ["2027-11-10\xff"]]), 'preview')->assertOk();
        $this->assertSame(0, Submission::count());
    }
}
