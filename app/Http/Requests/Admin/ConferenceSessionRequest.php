<?php

namespace App\Http\Requests\Admin;

use App\Conference\StreamLink;
use App\Models\ConferenceSession;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Adding and changing a session of the program (R4-11). The day and the two times are typed in the conference's time
 * zone; startsAt() and endsAt() give them in UTC. A time that does not exist on that day (the clocks jump forward) is refused.
 */
class ConferenceSessionRequest extends FormRequest
{
    private ?CarbonImmutable $starts = null;

    private ?CarbonImmutable $ends = null;

    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:120'],
            'kind' => ['required', 'string', Rule::in(array_keys(ConferenceSession::KINDS))],
            'day' => ['required', 'string', 'date_format:Y-m-d'],
            'starts' => ['required', 'string', 'date_format:H:i'],
            'ends' => ['required', 'string', 'date_format:H:i'],
            'note' => ['nullable', 'string', 'max:300'],
            'stream_url' => ['nullable', 'string', 'max:300', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value) && trim($value) !== '' && StreamLink::parse($value) === null) {
                    $fail(StreamLink::refusal($value));
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Enter the title of the session.',
            'title.max' => 'The title is too long. Use at most 120 characters.',
            'kind.required' => 'Please choose the kind of session.',
            'kind.in' => 'Please choose the kind of session.',
            'day.required' => 'Enter the day of the session.',
            'day.date_format' => 'Enter a valid day.',
            'starts.required' => 'Enter the start time, for example 09:30.',
            'starts.date_format' => 'Enter the start time as hours and minutes, for example 09:30.',
            'ends.required' => 'Enter the end time, for example 10:30.',
            'ends.date_format' => 'Enter the end time as hours and minutes, for example 10:30.',
            'note.max' => 'The note is too long. Use at most 300 characters.',
            'stream_url.max' => StreamLink::MESSAGE,
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->hasAny(['day', 'starts', 'ends'])) {
                return;
            }
            $zone = $this->route('conference')->timezone;
            $starts = $this->local($this->input('day'), $this->input('starts'), $zone);
            $ends = $this->local($this->input('day'), $this->input('ends'), $zone);
            if ($starts === null) {
                $validator->errors()->add('starts', 'This time does not exist on this day because the clocks change. Choose another time.');

                return;
            }
            if ($ends === null) {
                $validator->errors()->add('ends', 'This time does not exist on this day because the clocks change. Choose another time.');

                return;
            }
            if ($ends->lessThanOrEqualTo($starts)) {
                $validator->errors()->add('ends', 'The end must be after the start, on the same day.');

                return;
            }
            $this->starts = $starts;
            $this->ends = $ends;
        }];
    }

    /** The start in UTC. Only after validation. */
    public function startsAt(): CarbonImmutable
    {
        return $this->starts;
    }

    public function endsAt(): CarbonImmutable
    {
        return $this->ends;
    }

    /** The stored stream address, or null for none. */
    public function streamUrl(): ?string
    {
        $value = $this->input('stream_url');

        return is_string($value) && trim($value) !== '' ? StreamLink::parse($value) : null;
    }

    /** A wall-clock time of the conference's zone as UTC; null when that time does not exist (the hour skipped in spring). */
    private function local(mixed $day, mixed $time, string $zone): ?CarbonImmutable
    {
        $wanted = $day.' '.$time;
        $local = CarbonImmutable::createFromFormat('Y-m-d H:i', $wanted, $zone);
        if ($local === false || $local->format('Y-m-d H:i') !== $wanted) {
            return null;
        }

        return $local->utc();
    }
}
