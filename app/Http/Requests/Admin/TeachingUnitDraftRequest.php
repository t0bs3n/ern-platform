<?php

namespace App\Http\Requests\Admin;

use App\Models\TeachingUnit;
use App\Teaching\Lines;
use App\Teaching\WithheldTalks;
use Closure;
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

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fieldRules() + ['draft_saved_at' => ['present', 'nullable', 'integer']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fieldMessages() + ['draft_saved_at.*' => 'Someone else saved this draft in the meantime. Reload the page.'];
    }
}
