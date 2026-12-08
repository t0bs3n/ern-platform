<?php

namespace App\Http\Requests\Admin;

use App\Models\TeachingUnit;
use App\Teaching\Chapters;
use App\Teaching\Lines;
use App\Teaching\Recording;
use App\Teaching\TeachingInputException;
use App\Teaching\Transcript;
use App\Teaching\UnitDraft;
use App\Teaching\WithheldTalks;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The fields of the teaching unit editor, saved as a draft (R3-02). Completeness belongs to publishing (R3-03). */
class TeachingUnitDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-teaching');
    }

    /**
     * The rules of a title: also used by "New teaching unit".
     *
     * @return list<mixed>
     */
    public static function titleRules(): array
    {
        return [
            'required', 'string', 'max:250', self::plainText(),
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && WithheldTalks::isWithheld($value)) {
                    $fail(WithheldTalks::MESSAGE);
                }
            },
        ];
    }

    /** @return array<string, string> */
    public static function titleMessages(): array
    {
        return ['title.required' => 'Enter a title.', 'title.max' => 'This is too long.', 'title.string' => 'Enter a title.'];
    }

    /** Text must be valid UTF-8, or the JSON draft and the database refuse it. */
    private static function plainText(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('Use plain text.');
            }
        };
    }

    private static function linesRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! Lines::fits(Lines::split($value))) {
                $fail('At most 10 lines of 300 characters each.');
            }
        };
    }

    /**
     * The rules of the twelve content fields. Publishing (R3-03) checks the same rules on the
     * effective values, so a stale or hand-edited draft never reaches a column that is too short.
     *
     * @return array<string, mixed>
     */
    public static function fieldRules(): array
    {
        $text = fn (int $max): array => ['nullable', 'string', 'max:'.$max, self::plainText()];
        $lines = ['nullable', 'string', 'max:10000', self::plainText(), self::linesRule()];

        return [
            'title' => self::titleRules(),
            'speaker_line' => $text(500),
            'topic' => $text(60),
            'level' => ['nullable', 'string', Rule::in(TeachingUnit::LEVELS)],
            'prerequisites' => $text(200),
            'brief_start' => $text(600),
            'brief_purpose' => $text(600),
            'brief_conclusion' => $text(600),
            'outcomes' => $lines,
            'questions_before' => $lines,
            'questions_seminar' => $lines,
            'activity' => $text(1500),
        ];
    }

    /** @return array<string, string> */
    public static function fieldMessages(): array
    {
        return self::titleMessages() + [
            'level.in' => 'Please choose one.',
            '*.max' => 'This is too long.',
            '*.string' => 'Use plain text.',
        ];
    }

    /** The parsed recording values, filled by the checks after the rules (R3-04). @var array<string, mixed> */
    private array $recording = [];

    /**
     * The rules of the inputs of the recording and the transcript (R3-04). Kept apart from fieldRules(),
     * which publishing reuses on stored values: these inputs are the typed text, not the stored form.
     *
     * @return array<string, mixed>
     */
    public static function recordingRules(): array
    {
        return [
            'recording_url' => ['nullable', 'string', 'max:2000', self::plainText()],
            'recording_minutes' => ['nullable', 'integer', 'between:1,180'],
            'recorded_on' => ['nullable', 'bail', 'string', 'date_format:Y-m-d', 'before_or_equal:today'],
            'recorded_where' => ['nullable', 'string', 'max:150', self::plainText()],
            'chapters' => ['nullable', 'string', 'max:20000', self::plainText()],
            'transcript' => ['nullable', 'string', 'max:'.Transcript::INPUT_MAX, self::plainText()],
            'transcript_checked' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fieldRules() + self::recordingRules() + ['draft_saved_at' => ['present', 'nullable', 'integer']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fieldMessages() + [
            'recording_minutes.integer' => 'Enter a number of minutes from 1 to 180.',
            'recording_minutes.between' => 'Enter a number of minutes from 1 to 180.',
            'recorded_on.date_format' => 'Enter a valid date.',
            'recorded_on.before_or_equal' => 'Enter a date that is not in the future.',
            'transcript_checked.boolean' => 'Check the box or leave it empty.',
            'draft_saved_at.*' => 'Someone else saved this draft in the meantime. Reload the page.',
        ];
    }

    /** The three parsers run only for an input that passed its rules, so a forged value never reaches them. */
    protected function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $errors = $validator->errors();
            $input = $validator->getData();
            $sent = fn (string $key): bool => array_key_exists($key, $input);
            $text = fn (string $key): ?string => is_string($input[$key] ?? null) ? $input[$key] : null;

            if ($sent('recording_url') && ! $errors->has('recording_url')) {
                $address = $text('recording_url');
                $recording = $address === null || trim($address) === '' ? null : Recording::parse($address);
                if ($address !== null && trim($address) !== '' && $recording === null) {
                    $validator->errors()->add('recording_url', Recording::MESSAGE);
                } else {
                    $this->recording['recording_provider'] = $recording?->provider;
                    $this->recording['recording_id'] = $recording?->id;
                }
            }

            $minutes = null;
            if ($sent('recording_minutes')) {
                if (! $errors->has('recording_minutes')) {
                    $raw = $input['recording_minutes'] ?? null;
                    $minutes = $raw === null || $raw === '' ? null : (int) $raw;
                    $this->recording['recording_minutes'] = $minutes;
                }
            } else {
                $stored = $this->route('unit') instanceof TeachingUnit ? UnitDraft::current($this->route('unit'))['recording_minutes'] : null;
                $minutes = is_int($stored) ? $stored : null;
            }

            if ($sent('chapters') && ! $errors->has('chapters') && ! $errors->has('recording_minutes')) {
                try {
                    $chapters = Chapters::parse($text('chapters'), $minutes);
                    $this->recording['chapters'] = $chapters === [] ? null : $chapters;
                } catch (TeachingInputException $e) {
                    $validator->errors()->add('chapters', $e->getMessage());
                }
            }

            if ($sent('transcript') && ! $errors->has('transcript')) {
                try {
                    $this->recording['transcript'] = Transcript::parse($text('transcript'));
                } catch (TeachingInputException $e) {
                    $validator->errors()->add('transcript', $e->getMessage());
                }
            }

            foreach (['recorded_on', 'recorded_where'] as $key) {
                if ($sent($key) && ! $errors->has($key)) {
                    // Invisible and control characters (for example right-to-left marks) are removed, as in chapters and transcript.
                    $value = $text($key);
                    $value = $value === null ? null : trim((string) preg_replace('/[\p{Cc}\p{Cf}]/u', '', $value));
                    $this->recording[$key] = $value === null || $value === '' ? null : $value;
                }
            }
            if ($sent('transcript_checked') && ! $errors->has('transcript_checked')) {
                $this->recording['transcript_checked'] = filter_var($input['transcript_checked'] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
        });
    }

    /**
     * What the form sent for the recording, parsed: only the keys that were sent, so a form without
     * these fields leaves the draft's values alone.
     *
     * @return array<string, mixed>
     */
    public function recordingValues(): array
    {
        return $this->recording;
    }
}
