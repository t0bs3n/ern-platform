<?php

namespace App\Http\Requests\Admin;

use App\Models\Conference;
use App\Support\Input;
use Closure;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** "New conference" (R4-01): the conference team adds the next conference as a draft. */
class ConferenceCreateRequest extends FormRequest
{
    private const TEXT_FIELDS = ['name', 'theme', 'place', 'mode', 'start_date', 'end_date', 'timezone', 'time_label'];

    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    /** A list sent where one value belongs (a forged form) becomes an empty text, never an error page. */
    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (self::TEXT_FIELDS as $field) {
            if ($this->has($field)) {
                $clean[$field] = trim(Input::text($this->input($field)));
            }
        }
        $this->merge($clean);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9]+$/', function (string $attribute, mixed $value, Closure $fail) {
                $slug = strtolower((string) $value);
                if (in_array($slug, Conference::RESERVED_SLUGS, true)) {
                    $fail('This name cannot be used. Please choose another.');
                } elseif (Conference::where('slug', $slug)->exists()) {
                    $fail('A conference with this short name exists already.');
                }
            }],
            'theme' => ['required', 'string', 'max:250'],
            'place' => ['required', 'string', 'max:250'],
            'mode' => ['required', Rule::in(['In person', 'Online', 'Hybrid'])],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'timezone' => ['required', Rule::in(DateTimeZone::listIdentifiers())],
            'time_label' => ['required', 'string', 'max:40'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the short name, for example ERNC28.',
            'name.regex' => 'Use letters and digits only, for example ERNC28.',
            'theme.required' => 'Enter the theme.',
            'place.required' => 'Enter the place.',
            'mode.required' => 'Please choose the format.',
            'start_date.required' => 'Enter the first day.',
            'end_date.required' => 'Enter the last day.',
            'start_date.date_format' => 'Enter a valid date.',
            'end_date.date_format' => 'Enter a valid date.',
            'end_date.after_or_equal' => 'The last day cannot be before the first day.',
            'timezone.required' => 'Please choose the time zone.',
            'timezone.in' => 'Please choose the time zone from the list.',
            'time_label.required' => 'Enter the name shown with times, for example Raleigh time.',
            '*.max' => 'This is too long.',
            '*.in' => 'Please choose one.',
        ];
    }
}
