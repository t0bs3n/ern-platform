<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use App\Rules\SendableAddress;
use App\Support\Input;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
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

    /** The conference's strands, as typed in the settings, and the one a revised text already has. @return list<string> */
    public static function strands(Conference $conference, ?string $stored = null): array
    {
        $strands = array_values(array_filter((array) $conference->submission_strands, 'is_string'));

        // The team can change or empty the list after the call. A text that was sent in with a strand keeps it (R1-83).
        return $stored === null || $stored === '' || in_array($stored, $strands, true) ? $strands : [...$strands, $stored];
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

    /** True when a title, a section or a reference is typed. @param array<string, mixed> $typed */
    public static function hasText(array $typed): bool
    {
        return trim((string) $typed['sub_title']) !== '' || self::wordCount($typed) > 0;
    }

    /** A refused day box ("sub_days.2") is the message of the whole list, which the page marks once. */
    public static function onePerGroup(MessageBag $errors): MessageBag
    {
        $grouped = [];
        foreach ($errors->messages() as $key => $messages) {
            $key = str_starts_with($key, 'sub_days.') ? 'sub_days' : $key;
            $grouped[$key] ??= $messages;
        }

        return new MessageBag($grouped);
    }

    /**
     * The rules. A member has no name and address field. `$withEmail` false: the address is the stored one of a draft that
     * is opened through its link (R5-04), so it is never asked for or checked, but the name still is.
     *
     * @return array<string, mixed>
     */
    public static function rules(Conference $conference, bool $member, bool $withEmail = true, ?string $storedStrand = null): array
    {
        $rules = [
            'sub_title' => ['required', 'string', 'max:'.Submission::TITLE],
            'sub_format' => ['required', 'string', Rule::in(array_keys(SubmissionWindow::FORMATS))],
            'sub_strand' => ['required', 'string', Rule::in(self::strands($conference, $storedStrand))],
        ];
        if (! $member) {
            $rules['sub_name'] = ['required', 'string', 'max:'.self::NAME];
            if ($withEmail) {
                $rules['sub_email'] = ['bail', 'required', 'string', 'email:rfc', new SendableAddress, 'max:'.self::EMAIL];
            }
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

    /**
     * The rules of a draft (R5-04): the address of a guest is the only thing that is needed; everything else is checked for its
     * length only, with the limits of the full form. A format, a strand and a day, if given, must be one of the lists (a forged
     * format would otherwise stop the model's saving guard). The word limit and the two boxes are not checked: they are checked
     * at "Submit now". `$withEmail` false: see rules().
     *
     * @return array<string, mixed>
     */
    public static function draftRules(Conference $conference, bool $member, bool $withEmail = true): array
    {
        $rules = [
            'sub_title' => ['nullable', 'string', 'max:'.Submission::TITLE],
            'sub_format' => ['nullable', 'string', Rule::in(array_keys(SubmissionWindow::FORMATS))],
            'sub_strand' => ['nullable', 'string', Rule::in(self::strands($conference))],
        ];
        if (! $member) {
            $rules['sub_name'] = ['nullable', 'string', 'max:'.self::NAME];
            if ($withEmail) {
                $rules['sub_email'] = ['bail', 'required', 'string', 'email:rfc', new SendableAddress, 'max:'.self::EMAIL];
            }
        }
        $rules['sub_affiliation'] = ['nullable', 'string', 'max:'.Submission::AFFILIATION];
        $rules['sub_coauthors'] = ['nullable', 'string', 'max:'.Submission::COAUTHORS, self::coauthorLines()];
        foreach (range(0, 5) as $n) {
            $rules['sub_s'.$n] = ['nullable', 'string', 'max:'.Submission::SECTION_TEXT];
        }
        $rules['sub_references'] = ['nullable', 'string', 'max:'.self::REFERENCES_TOTAL, self::referenceLines()];
        $rules['sub_keywords'] = ['nullable', 'string', 'max:'.Submission::KEYWORDS, self::keywordLengths()];
        $rules['sub_days'] = ['array', 'max:'.self::MAX_DAYS];
        $rules['sub_days.*'] = ['string', 'distinct', Rule::in(array_keys(self::days($conference)))];

        return $rules;
    }

    /** The words of a draft's refusals: the full form's, and the address with the sentence of the mockup. @return array<string, string> */
    public static function draftMessages(): array
    {
        $address = 'Enter your e-mail address. The link to your draft goes there.';

        return [
            'sub_email.required' => $address, 'sub_email.email' => $address, 'sub_email.max' => $address, 'sub_email.string' => $address,
            'sub_email.'.SendableAddress::class => $address,
        ] + self::messages();
    }

    /**
     * The checker of the full form (preview and "Submit now"): the rules, and the word limit.
     *
     * @param  array<string, mixed>  $typed
     */
    public static function validator(Conference $conference, array $typed, bool $member, bool $withEmail = true, ?string $storedStrand = null): \Illuminate\Validation\Validator
    {
        $limit = (int) $conference->submission_word_limit;
        $validator = Validator::make($typed, self::rules($conference, $member, $withEmail, $storedStrand), self::messages());
        $validator->after(function ($validator) use ($typed, $limit) {
            $words = self::wordCount($typed);
            if ($words > $limit) {
                $validator->errors()->add('sub_words', self::overLimitMessage($words, $limit));
            }
        });

        return $validator;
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

    /** Each keyword at most 60 characters; the number of keywords is not checked on a draft. */
    private static function keywordLengths(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            foreach (self::keywordPieces((string) $value) as $piece) {
                if (mb_strlen($piece) > Submission::KEYWORD) {
                    $fail('Each keyword can have at most '.Submission::KEYWORD.' characters.');

                    return;
                }
            }
        };
    }

    /**
     * "<name>, <institution>; <co-author line>; ...": the one byline of the preview, the team's page and the abstract made from a
     * submission (R5-14), so that they cannot differ.
     */
    public static function byline(string $name, string $affiliation, string $coauthors): string
    {
        $byline = trim($name).', '.trim($affiliation);
        foreach (self::lines($coauthors) as $line) {
            $byline .= '; '.$line;
        }

        return $byline;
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
        $submission->forceFill([
            'conference_id' => $conference->id,
            'user_id' => $member?->id,
            'status' => Submission::SUBMITTED,
            'submitted_at' => now(),
            'email' => (string) $typed['sub_email'],
            'registration_promised' => true,
            'coauthors_agreed' => true,
        ]);
        self::writeText($submission, $typed, false);
    }

    /**
     * Puts a new draft on a submission (R5-04): the same text columns, empty values stored as null, `draft_saved_at` now. The
     * boxes stay unticked and there is no reference. The caller saves it (through SubmissionLink::issue()).
     *
     * @param  array<string, mixed>  $typed
     */
    public static function fillDraft(Submission $submission, Conference $conference, array $typed, ?User $member): void
    {
        $submission->forceFill([
            'conference_id' => $conference->id,
            'user_id' => $member?->id,
            'status' => Submission::DRAFT,
            'email' => (string) $typed['sub_email'],
            'draft_saved_at' => now(),
        ]);
        self::writeText($submission, $typed, true);
    }

    /**
     * The text columns of a submission from the typed values, the one place for the Submit tab, a draft and the draft's page.
     * Never the address, the user, the conference, the status, the reference or a time: the callers set those. A draft stores an
     * empty value as null; the six sections are always six rows.
     *
     * @param  array<string, mixed>  $typed
     */
    public static function writeText(Submission $submission, array $typed, bool $draft): void
    {
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $sections[] = ['heading' => $heading, 'text' => (string) $typed['sub_s'.$n]];
        }
        $coauthors = self::lines((string) $typed['sub_coauthors']);
        $references = self::lines((string) $typed['sub_references']);
        $days = array_values(array_unique((array) $typed['sub_days']));
        $keywords = implode(', ', self::keywordPieces((string) $typed['sub_keywords']));
        $text = fn (string $value): ?string => $draft && trim($value) === '' ? null : trim($value);

        $submission->forceFill([
            'title' => $text((string) $typed['sub_title']),
            'format' => $draft && (string) $typed['sub_format'] === '' ? null : (string) $typed['sub_format'],
            'strand' => $draft && (string) $typed['sub_strand'] === '' ? null : (string) $typed['sub_strand'],
            'author_name' => $text((string) $typed['sub_name']),
            'affiliation' => $text((string) $typed['sub_affiliation']),
            'coauthors' => $coauthors === [] ? null : implode("\n", $coauthors),
            'sections' => $sections,
            'reference_list' => $references === [] ? null : implode("\n", $references),
            'keywords' => $draft && $keywords === '' ? null : $keywords,
            'unavailable_days' => $days === [] ? null : $days,
        ]);
    }

    /**
     * The form values of a stored submission (R5-04), for the page of a draft: the text columns, the stored address and name.
     * Both boxes are empty (they are not stored with a draft).
     *
     * @return array<string, mixed>
     */
    public static function typedOf(Submission $submission): array
    {
        $typed = [
            'sub_title' => (string) $submission->title,
            'sub_format' => (string) $submission->format,
            'sub_strand' => (string) $submission->strand,
            'sub_name' => (string) $submission->author_name,
            'sub_email' => (string) $submission->email,
            'sub_affiliation' => (string) $submission->affiliation,
            'sub_coauthors' => (string) $submission->coauthors,
            'sub_references' => (string) $submission->reference_list,
            'sub_keywords' => (string) $submission->keywords,
            'sub_days' => array_values(array_filter((array) $submission->unavailable_days, 'is_string')),
            'sub_registration' => '',
            'sub_agreed' => '',
        ];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $typed['sub_s'.$n] = $submission->sectionText($heading);
        }

        return $typed;
    }

    /**
     * An abstract as the partial `conferences/submit/_abstract` shows it: the preview, the closed notice, and the pages of the
     * conference team (R5-07) and the reviewers (R5-09) take the same array.
     *
     * @param  array<string, mixed>  $typed  the typed values (the name and address of a member already replaced)
     * @return array{format: string, strand: string, title: string, byline: string, sections: list<array{heading: string, text: string}>, references: list<string>, keywords: string, words: int, limit: int|null} limit is null when no limit is to be shown
     */
    public static function shown(array $typed, ?int $limit): array
    {
        $sections = [];
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $sections[] = ['heading' => $heading, 'text' => trim((string) $typed['sub_s'.$n])];
        }
        $byline = self::byline((string) $typed['sub_name'], (string) $typed['sub_affiliation'], (string) $typed['sub_coauthors']);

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
        return self::shown(self::typedOf($submission), $limit);
    }

    /**
     * The abstract as a reviewer saw it (R5-12, decided by Tobi): once a revision was sent, the first version, with the current
     * value for anything that the first version does not hold (a snapshot from before R5-12 kept fewer parts). Without a first
     * version it is shownOf(). The name and the word limit are the current ones. No new rules: it only chooses which values to show.
     */
    public static function shownAsReviewed(Submission $submission, int $limit): array
    {
        $first = $submission->firstVersion();
        if ($first === null) {
            return self::shownOf($submission, $limit);
        }
        $typed = [
            'sub_title' => (string) ($first['title'] ?? ''),
            'sub_format' => (string) ($first['extended'] ? $first['format'] : $submission->format),
            'sub_strand' => (string) ($first['extended'] ? $first['strand'] : $submission->strand),
            'sub_name' => (string) $submission->author_name,
            'sub_affiliation' => (string) ($first['extended'] ? $first['affiliation'] : $submission->affiliation),
            'sub_coauthors' => (string) ($first['extended'] ? $first['coauthors'] : $submission->coauthors),
            'sub_references' => (string) $first['reference_list'],
            'sub_keywords' => (string) $first['keywords'],
        ];
        $text = [];
        foreach ($first['sections'] as $row) {
            $text[$row['heading']] = $row['text'];
        }
        foreach (SubmissionWindow::HEADINGS as $n => $heading) {
            $typed['sub_s'.$n] = $text[$heading] ?? '';
        }

        return self::shown($typed, $limit);
    }
}
