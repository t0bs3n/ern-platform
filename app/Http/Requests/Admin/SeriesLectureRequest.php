<?php

namespace App\Http\Requests\Admin;

use App\Calendar\CalendarEntry;
use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use App\Support\Input;
use App\Teaching\Lines;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or save a lecture of a series (R3-11). On an add, the route holds the series. On a save, it holds
 * the lecture. The date and time are entered in the series' zone and stored in UTC.
 */
class SeriesLectureRequest extends FormRequest
{
    public const NUMBER_TAKEN = 'This number is taken in this series.';

    public const NUMBER_FIXED = "The number cannot change in a published series: the lecture's address is permanent.";

    public const QUESTION_LINES = 5;

    private ?CarbonImmutable $startsAt = null;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-teaching');
    }

    public function lecture(): ?SeriesLecture
    {
        $lecture = $this->route('lecture');

        return $lecture instanceof SeriesLecture ? $lecture : null;
    }

    public function series(): LectureSeries
    {
        $series = $this->route('series');

        return $series instanceof LectureSeries ? $series : $this->lecture()->series;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $series = $this->series();
        $plain = LectureSeriesRequest::plainText();

        return [
            'number' => ['required', 'integer', 'between:1,20', Rule::unique('series_lectures', 'number')->where('lecture_series_id', $series->id)->ignore($this->lecture()?->id)],
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'time' => ['required', 'string', 'date_format:H:i'],
            'minutes' => ['required', 'integer', 'between:15,180'],
            'topic' => ['required', 'string', 'max:200', $plain],
            'topic_description' => ['nullable', 'string', 'max:500', $plain, 'not_regex:/[\r\n]/'],
            'questions' => ['nullable', 'string', 'max:5000', $plain, function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! Lines::fits(Lines::split($value), self::QUESTION_LINES)) {
                    $fail('At most '.self::QUESTION_LINES.' lines of '.Lines::MAX_LENGTH.' characters each.');
                }
            }],
            'teaching_unit_id' => ['nullable', 'integer', Rule::exists('teaching_units', 'id')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'number.required' => 'Enter the number of the lecture.',
            'number.integer' => 'Enter the number of the lecture, from 1 to 20.',
            'number.between' => 'Enter the number of the lecture, from 1 to 20.',
            'number.unique' => self::NUMBER_TAKEN,
            'date.required' => 'Enter the date.',
            'date.date_format' => 'Enter a valid date.',
            'time.required' => 'Enter the time.',
            'time.date_format' => 'Enter the time as hours and minutes, for example 16:00.',
            'minutes.required' => 'Enter the length in minutes, from 15 to 180.',
            'minutes.integer' => 'Enter the length in minutes, from 15 to 180.',
            'minutes.between' => 'Enter the length in minutes, from 15 to 180.',
            'topic.required' => 'Enter the topic.',
            'topic_description.not_regex' => 'Use one line.',
            'teaching_unit_id.integer' => 'Choose a teaching unit from the list.',
            'teaching_unit_id.exists' => 'Choose a teaching unit from the list.',
            '*.max' => 'This is too long.',
            '*.string' => 'Use plain text.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $series = $this->series();
            $lecture = $this->lecture();

            if ($lecture !== null && $series->isPublished() && ! $validator->errors()->has('number') && (int) $this->input('number') !== $lecture->number) {
                $validator->errors()->add('number', self::NUMBER_FIXED);
            }
            if ($validator->errors()->hasAny(['date', 'time'])) {
                return;
            }
            $date = Input::text($this->input('date'));
            if ((int) substr($date, 0, 4) !== $series->year) {
                $validator->errors()->add('date', 'Choose a date in '.$series->year.'.');

                return;
            }
            $this->startsAt = SeriesLecture::utcFrom($date, Input::text($this->input('time')), $series->timezone);
            if ($this->startsAt === null) {
                $validator->errors()->add('time', 'This time does not exist in '.CalendarEntry::zoneName($series->timezone).': the clocks change that night.');
            }
        });
    }

    /** @return array<string, mixed> */
    public function lectureValues(): array
    {
        $data = $this->validated();
        $questions = Lines::join(Lines::split($data['questions'] ?? null));

        return [
            'number' => (int) $data['number'],
            'starts_at' => $this->startsAt,
            'minutes' => (int) $data['minutes'],
            'topic' => $data['topic'],
            'topic_description' => $data['topic_description'] ?? null,
            'questions' => $questions === '' ? null : $questions,
            'teaching_unit_id' => filled($data['teaching_unit_id'] ?? null) ? (int) $data['teaching_unit_id'] : null,
        ];
    }
}
