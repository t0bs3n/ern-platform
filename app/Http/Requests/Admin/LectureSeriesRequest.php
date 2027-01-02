<?php

namespace App\Http\Requests\Admin;

use App\Models\LectureSeries;
use App\Support\Input;
use App\Teaching\Lines;
use Closure;
use DateTimeZone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "New series" and the settings of a series in the Teaching tab (R3-11). On a save, the route holds the
 * series. The year and the time zone change only in a draft series without lectures: lecture times
 * were entered in that zone, and a published address carries the year.
 */
class LectureSeriesRequest extends FormRequest
{
    public const LOCKED = 'The year and the time zone can change only in a draft series without lectures.';

    public const YEAR_TAKEN = 'This year already has a series.';

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-teaching');
    }

    private function series(): ?LectureSeries
    {
        $series = $this->route('series');

        return $series instanceof LectureSeries ? $series : null;
    }

    /** Text must be valid UTF-8, or the database refuses it. */
    public static function plainText(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('Use plain text.');
            }
        };
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $series = $this->series();
        $text = fn (int $max): array => ['nullable', 'string', 'max:'.$max, self::plainText()];

        $rules = [
            'year' => ['required', 'integer', 'between:'.LectureSeries::FIRST_YEAR.','.LectureSeries::LAST_YEAR, Rule::unique('lecture_series', 'year')->ignore($series?->id)],
            'schedule_note' => ['required', 'string', 'max:120', self::plainText()],
            'timezone' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'takes_proposals' => ['nullable', 'boolean'],
            'call_closes_on' => ['nullable', 'string', 'date_format:Y-m-d'],
            'selection_period' => $text(60),
            'answer_by' => ['nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:call_closes_on'],
            'dates_agreed_by' => $text(60),
            'across_questions' => ['nullable', 'string', 'max:10000', self::plainText(), function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! Lines::fits(Lines::split($value))) {
                    $fail('At most 10 lines of 300 characters each.');
                }
            }],
        ];
        // A locked series keeps its year and zone: they are not read, and a forged change is refused after the rules.
        if ($this->isLocked()) {
            unset($rules['year'], $rules['timezone']);
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'year.required' => 'Enter the year.',
            'year.integer' => 'Enter the year as a number.',
            'year.between' => 'Enter a year from '.LectureSeries::FIRST_YEAR.' to '.LectureSeries::LAST_YEAR.'.',
            'year.unique' => self::YEAR_TAKEN,
            'schedule_note.required' => 'Enter the schedule note.',
            'timezone.required' => 'Choose a time zone from the list.',
            'timezone.in' => 'Choose a time zone from the list.',
            'timezone.string' => 'Choose a time zone from the list.',
            'call_closes_on.date_format' => 'Enter a valid date.',
            'answer_by.date_format' => 'Enter a valid date.',
            'answer_by.after_or_equal' => 'This date must not be before the day the proposals close.',
            'takes_proposals.boolean' => 'Please choose one.',
            '*.max' => 'This is too long.',
            '*.string' => 'Use plain text.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $series = $this->series();
            if ($series === null || ! $this->isLocked()) {
                return;
            }
            foreach (['year' => (string) $series->year, 'timezone' => $series->timezone] as $field => $stored) {
                if ($this->has($field) && (! is_scalar($this->input($field)) || Input::text($this->input($field)) !== $stored)) {
                    $validator->errors()->add($field, self::LOCKED);
                }
            }
        });
    }

    public function isLocked(): bool
    {
        $series = $this->series();

        return $series !== null && ($series->isPublished() || $series->lectures()->exists());
    }

    /**
     * The values to store. The year and the zone are left out of a locked series.
     *
     * @return array<string, mixed>
     */
    public function settings(): array
    {
        $data = $this->validated();

        $values = [
            'schedule_note' => $data['schedule_note'],
            'takes_proposals' => $this->boolean('takes_proposals'),
            'call_closes_on' => $data['call_closes_on'] ?? null,
            'selection_period' => $data['selection_period'] ?? null,
            'answer_by' => $data['answer_by'] ?? null,
            'dates_agreed_by' => $data['dates_agreed_by'] ?? null,
            'across_questions' => ($joined = Lines::join(Lines::split($data['across_questions'] ?? null))) === '' ? null : $joined,
        ];
        if (! $this->isLocked()) {
            $values['year'] = (int) $data['year'];
            $values['timezone'] = $data['timezone'];
        }

        return $values;
    }
}
