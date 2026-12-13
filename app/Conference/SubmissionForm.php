<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use App\Support\Input;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The form of the Submit tab (R5-03): the field names, what is typed, the rules and their words, the word count and the
 * way a typed abstract becomes a row. One place, so that the draft (R5-04: lengths only) and the revision (R5-12) use the
 * same names and limits. The typed values are plain view data of one answer: they never go into the session.
 *
 * Every field name carries the prefix `sub_`, so that `dontFlash` cannot touch another form.
 */
final class SubmissionForm
{
    /** The name of the hidden field for spam robots. */
    public const HONEYPOT = 'website';

    /** The corresponding author's name: the form is stricter than the column (150), decided in R5-02. */
    public const NAME = 120;

    public const EMAIL = 255;

    /** The references in all: the column is `text` (65,535 bytes), and 16,000 characters are at most 64,000 bytes. */
    public const REFERENCES_TOTAL = 16000;

    public const MIN_KEYWORDS = 3;

    public const MAX_KEYWORDS = 5;

    /** The most days a conference lists as boxes. */
    private const MAX_DAYS = 31;

    /** @return list<string> the names of the text fields that carry one value */
    public static function textFields(): array
    {
        return ['sub_title', 'sub_format', 'sub_strand', 'sub_name', 'sub_email', 'sub_affiliation', 'sub_coauthors',
            'sub_s0', 'sub_s1', 'sub_s2', 'sub_s3', 'sub_s4', 'sub_s5', 'sub_references', 'sub_keywords'];
    }

    /** Every name of the form, for `dontFlash`. */
    public static function allFields(): array
    {
        return [...self::textFields(), 'sub_days', 'sub_registration', 'sub_agreed', self::HONEYPOT];
    }

    /**
     * What was typed, as plain strings: a forged list becomes an empty string, a line break is made "\n" before any check
     * (a browser sends "\r\n" and counts one character), and a day list holds strings only. A member's name and address
     * are the account's: a posted `sub_name` or `sub_email` is ignored. Without a request every value is empty.
     *
     * @return array<string, mixed>
     */
    public static function typed(?Request $request, ?User $member = null): array
    {
        $typed = [];
        foreach (self::textFields() as $field) {
            $typed[$field] = str_replace(["\r\n", "\r"], "\n", self::clean(Input::text($request?->input($field))));
        }

        $days = $request?->input('sub_days');
        $days = is_array($days) ? $days : (is_string($days) ? [$days] : []);
        // An empty value is no choice and is dropped; a forged value (a nested list) stays as a word no day has, so that it is refused.
        $days = array_map(fn ($day) => is_array($day) ? 'forged' : self::clean(Input::text($day)), $days);
        $typed['sub_days'] = array_slice(array_values(array_filter($days, fn (string $day) => $day !== '')), 0, self::MAX_DAYS + 1);
        $typed['sub_registration'] = self::boxed($request?->input('sub_registration'));
        $typed['sub_agreed'] = self::boxed($request?->input('sub_agreed'));

        if ($member !== null) {
            $typed['sub_name'] = mb_substr((string) $member->full_name, 0, self::NAME);
            $typed['sub_email'] = Str::lower(trim((string) $member->email));
        }

        return $typed;
    }

    /** Text that is not valid UTF-8 counts as empty: the database would refuse it, and no author typed it. */
    private static function clean(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : '';
    }

    /** A ticked box is "1". Anything else is empty. */
    private static function boxed(mixed $value): string
    {
        return in_array(Input::text($value), ['1', 'on', 'true', 'yes'], true) ? '1' : '';
    }

    /** The conference's strands, as typed in the settings. @return list<string> */
    public static function strands(Conference $conference): array
    {
        return array_values(array_filter((array) $conference->submission_strands, 'is_string'));
    }

    /**
     * One box per day of the conference: Y-m-d => "Tuesday 9 November". Empty without dates.
     *
     * @return array<string, string>
     */
    public static function days(Conference $conference): array
    {
        if ($conference->start_date === null || $conference->end_date === null) {
            return [];
        }
        $days = [];
        $day = CarbonImmutable::parse($conference->start_date->toDateString());
        $last = CarbonImmutable::parse($conference->end_date->toDateString());
        while ($day->lessThanOrEqualTo($last) && count($days) < self::MAX_DAYS) {
            $days[$day->toDateString()] = $day->format('l j F');
            $day = $day->addDay();
        }

        return $days;
    }

    /** The words of the six sections and the references. @param array<string, mixed> $typed */
    public static function wordCount(array $typed): int
    {
        return WordCount::of(array_map(fn (int $n) => (string) $typed['sub_s'.$n], range(0, 5)), (string) $typed['sub_references']);
    }

    /**
     * The rules. A member has no name and address field.
     *
     * @return array<string, mixed>
     */
    public static function rules(Conference $conference, bool $member): array
    {
        $rules = [
            'sub_title' => ['required', 'string', 'max:'.Submission::TITLE],
            'sub_format' => ['required', 'string', Rule::in(array_keys(SubmissionWindow::FORMATS))],
            'sub_strand' => ['required', 'string', Rule::in(self::strands($conference))],
        ];
        if (! $member) {
            $rules['sub_name'] = ['required', 'string', 'max:'.self::NAME];
            $rules['sub_email'] = ['required', 'string', 'email:rfc', 'max:'.self::EMAIL];
        }
        $rules['sub_affiliation'] = ['required', 'string', 'max:'.Submission::AFFILIATION];
        $rules['sub_coauthors'] = ['nullable', 'string', 'max:'.Submission::COAUTHORS, self::coauthorLines()];
        foreach (range(0, 5) as $n) {
            $rules['sub_s'.$n] = ['required', 'string', 'max:'.Submission::SECTION_TEXT];
        }
        $rules['sub_references'] = ['nullable', 'string', 'max:'.self::REFERENCES_TOTAL, self::referenceLines()];
        $rules['sub_keywords'] = ['required', 'string', 'max:'.Submission::KEYWORDS, self::keywordList()];
        $rules['sub_days'] = ['array', 'max:'.self::MAX_DAYS];
        $rules['sub_days.*'] = ['string', 'distinct', Rule::in(array_keys(self::days($conference)))];
        $rules['sub_registration'] = ['accepted'];
        $rules['sub_agreed'] = ['accepted'];

        return $rules;
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        $need = 'This field is needed.';
        $long = 'This is too long.';
        $mail = 'Enter an e-mail address, for example you@university.edu.';
        $choose = 'Please choose one.';
        $section = 'Every abstract has this section.';
        $keywords = 'Enter three to five keywords, separated by commas.';
        $messages = [
            'sub_title.required' => $need, 'sub_title.max' => $long,
            'sub_format.required' => $choose, 'sub_format.in' => $choose,
            'sub_strand.required' => $choose, 'sub_strand.in' => $choose,
            'sub_name.required' => $need, 'sub_name.max' => $long,
            'sub_email.required' => $mail, 'sub_email.email' => $mail, 'sub_email.max' => $mail,
            'sub_affiliation.required' => $need, 'sub_affiliation.max' => $long,
            'sub_coauthors.max' => $long,
            'sub_references.string' => $long, 'sub_references.max' => $long,
            'sub_keywords.required' => $keywords, 'sub_keywords.max' => $long,
            'sub_days.array' => $choose, 'sub_days.max' => $choose,
            'sub_days.*.string' => $choose, 'sub_days.*.in' => $choose, 'sub_days.*.distinct' => $choose,
            'sub_registration.accepted' => 'Please confirm this.', 'sub_agreed.accepted' => 'Please confirm this.',
        ];
        foreach (range(0, 5) as $n) {
            $messages['sub_s'.$n.'.required'] = $section;
            $messages['sub_s'.$n.'.max'] = $long;
        }

        return $messages;
    }

    /** "The abstract has <n> words. The limit is <limit>, including references." */
    public static function overLimitMessage(int $words, int $limit): string
    {
        return 'The abstract has '.$words.' words. The limit is '.$limit.', including references.';
    }

    /** At most 29 lines, and each name (before the first comma) at most 120 characters. */
    private static function coauthorLines(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $lines = self::lines((string) $value);
            if (count($lines) > Submission::COAUTHOR_LINES) {
                $fail('Use at most '.Submission::COAUTHOR_LINES.' lines.');

                return;
            }
            foreach ($lines as $line) {
                if (mb_strlen(trim(Str::before($line, ','))) > AbstractLists::MAX_AUTHOR) {
                    $fail('Each name can have at most '.AbstractLists::MAX_AUTHOR.' characters.');

                    return;
                }
            }
        };
    }

    /** At most 80 lines of at most 1,000 characters. */
    private static function referenceLines(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $lines = self::lines((string) $value);
            if (count($lines) > Submission::REFERENCE_LINES) {
                $fail('Use at most '.Submission::REFERENCE_LINES.' lines.');

                return;
            }
            foreach ($lines as $line) {
                if (mb_strlen($line) > Submission::REFERENCE) {
                    $fail('Each reference can have at most '.number_format(Submission::REFERENCE).' characters.');

                    return;
                }
            }
        };
    }

    /** Three to five keywords, each at most 60 characters. */
    private static function keywordList(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $pieces = self::keywordPieces((string) $value);
            if (count($pieces) < self::MIN_KEYWORDS || count($pieces) > self::MAX_KEYWORDS) {
                $fail('Enter three to five keywords, separated by commas.');

                return;
            }
            foreach ($pieces as $piece) {
                if (mb_strlen($piece) > Submission::KEYWORD) {
                    $fail('Each keyword can have at most '.Submission::KEYWORD.' characters.');

                    return;
                }
            }
        };
    }

    /** The lines of a text, each trimmed, the empty ones dropped. @return list<string> */
    public static function lines(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", str_replace(["\r\n", "\r"], "\n", $text))), fn (string $line) => $line !== ''));
    }

    /** Split on commas, trimmed, the empty pieces dropped. @return list<string> */
    public static function keywordPieces(string $text): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $text)), fn (string $piece) => $piece !== ''));
    }

    /**
     * Puts the typed, checked values on a new submission (R5-03). The caller saves it (through SubmissionLink::issue()).
     * Nothing posted can set the status, the reference, the user or the token: they are set here and nowhere else.
     *
     * @param  array<string, mixed>  $typed
     */
    public static function fill(Submission $submission, Conference $conference, array $typed, ?User $member): void
    {
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $sections[] = ['heading' => $heading, 'text' => (string) $typed['sub_s'.$n]];
        }
        $coauthors = self::lines((string) $typed['sub_coauthors']);
        $references = self::lines((string) $typed['sub_references']);
        $days = array_values(array_unique((array) $typed['sub_days']));

        $submission->forceFill([
            'conference_id' => $conference->id,
            'user_id' => $member?->id,
            'status' => Submission::SUBMITTED,
            'submitted_at' => now(),
            'title' => trim((string) $typed['sub_title']),
            'format' => (string) $typed['sub_format'],
            'strand' => (string) $typed['sub_strand'],
            'author_name' => trim((string) $typed['sub_name']),
            'email' => (string) $typed['sub_email'],
            'affiliation' => trim((string) $typed['sub_affiliation']),
            'coauthors' => $coauthors === [] ? null : implode("\n", $coauthors),
            'sections' => $sections,
            'reference_list' => $references === [] ? null : implode("\n", $references),
            'keywords' => implode(', ', self::keywordPieces((string) $typed['sub_keywords'])),
            'unavailable_days' => $days === [] ? null : $days,
            'registration_promised' => true,
            'coauthors_agreed' => true,
        ]);
    }

    /**
     * An abstract as the partial `conferences/submit/_abstract` shows it: the preview, the closed notice, and the pages of the
     * conference team (R5-07) and the reviewers (R5-09) take the same array.
     *
     * @param  array<string, mixed>  $typed  the typed values (the name and address of a member already replaced)
     * @return array{format: string, strand: string, title: string, byline: string, sections: list<array{heading: string, text: string}>, references: list<string>, keywords: string, words: int, limit: int}
     */
    public static function shown(array $typed, int $limit): array
    {
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $sections[] = ['heading' => $heading, 'text' => trim((string) $typed['sub_s'.$n])];
        }
        $byline = trim((string) $typed['sub_name']).', '.trim((string) $typed['sub_affiliation']);
        foreach (self::lines((string) $typed['sub_coauthors']) as $line) {
            $byline .= '; '.$line;
        }

        return [
            'format' => SubmissionWindow::FORMATS[(string) $typed['sub_format']] ?? '',
            'strand' => trim((string) $typed['sub_strand']),
            'title' => trim((string) $typed['sub_title']),
            'byline' => $byline,
            'sections' => $sections,
            'references' => self::lines((string) $typed['sub_references']),
            'keywords' => implode(', ', self::keywordPieces((string) $typed['sub_keywords'])),
            'words' => self::wordCount($typed),
            'limit' => $limit,
        ];
    }

    /** The same array for a stored (or unsaved) submission: R5-07 and R5-09 call this. */
    public static function shownOf(Submission $submission, int $limit): array
    {
        $typed = [
            'sub_title' => (string) $submission->title,
            'sub_format' => (string) $submission->format,
            'sub_strand' => (string) $submission->strand,
            'sub_name' => (string) $submission->author_name,
            'sub_affiliation' => (string) $submission->affiliation,
            'sub_coauthors' => (string) $submission->coauthors,
            'sub_references' => (string) $submission->reference_list,
            'sub_keywords' => (string) $submission->keywords,
        ];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $typed['sub_s'.$n] = $submission->sectionText($heading);
        }

        return self::shown($typed, $limit);
    }
}
