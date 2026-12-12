<?php

namespace App\Http\Requests\Admin;

use App\Models\Conference;
use DateTimeZone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ConferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    private function isDraft(): bool
    {
        $conference = $this->route('conference');

        return $conference instanceof Conference && $conference->isDraft();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'theme' => ['required', 'string', 'max:250'],
            'place' => ['required', 'string', 'max:250'],
            'mode' => ['required', 'string', 'max:40'],
            'host' => ['nullable', 'string', 'max:250'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            // A draft keeps its status: only "Publish the conference" changes it (R4-01).
            'status' => [$this->isDraft() ? 'nullable' : 'required', Rule::in([Conference::UPCOMING, Conference::PAST])],
            'timezone' => ['sometimes', 'required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'time_label' => ['sometimes', 'required', 'string', 'max:40'],
            'hero_note' => ['nullable', 'string', 'max:120'],
            'program_note' => ['nullable', 'string', 'max:5000'],
            'registration_host' => ['nullable', 'string', 'max:120', 'required_with:registration_url,registration_button,registration_opens_on'],
            'registration_button' => ['nullable', 'string', 'max:60'],
            'registration_url' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || ! self::isSafeHttpsAddress($value)) {
                    $fail('Enter the address of the registration page. It must start with https:// and have no user name in it.');
                }
            }],
            'registration_opens_on' => ['nullable', 'date'],
            'registration_facts' => ['nullable', 'array', 'max:8'],
            'registration_facts.*.label' => ['nullable', 'string', 'max:60', 'required_with:registration_facts.*.text'],
            'registration_facts.*.text' => ['nullable', 'string', 'max:300', 'required_with:registration_facts.*.label'],
            'key_dates' => ['nullable', 'array', 'max:12'],
            'key_dates.*.label' => ['nullable', 'string', 'max:80', 'required_with:key_dates.*.date'],
            'key_dates.*.date' => ['nullable', 'date', 'required_with:key_dates.*.label'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'theme.required' => 'Enter the theme.',
            'place.required' => 'Enter the place.',
            'mode.required' => 'Enter the format, for example In person.',
            'start_date.required' => 'Enter the first day.',
            'end_date.required' => 'Enter the last day.',
            'end_date.after_or_equal' => 'The last day cannot be before the first day.',
            'timezone.required' => 'Please choose the time zone.',
            'timezone.in' => 'Please choose the time zone from the list.',
            'time_label.required' => 'Enter the name shown with times, for example Raleigh time.',
            'registration_host.required_with' => 'Enter the host, for example NC State University.',
            'registration_opens_on.date' => 'Enter a valid date.',
            'registration_facts.max' => 'Use at most eight rows.',
            'registration_facts.*.label.required_with' => 'Name this fact.',
            'registration_facts.*.text.required_with' => 'Enter the text.',
            'key_dates.*.label.required_with' => 'Name this date.',
            'key_dates.*.date.required_with' => 'Enter the date.',
            'key_dates.*.date.date' => 'Enter a valid date.',
            // Plain fallbacks, so that no message names an internal field (review of December 2026).
            '*.required' => 'This field is needed.',
            '*.max' => 'This is too long.',
            '*.integer' => 'Enter a whole number.',
            '*.in' => 'Please choose one.',
        ];
    }

    /**
     * Filled fact rows without a host would sit hidden behind a missing tab.
     *
     * @return array<int, \Closure>
     */
    public function after(): array
    {
        return [function ($validator) {
            if ($validator->errors()->has('registration_host') || filled($this->input('registration_host'))) {
                return;
            }
            $rows = $this->input('registration_facts');
            foreach (is_array($rows) ? $rows : [] as $row) {
                if (is_array($row) && (filled($row['label'] ?? null) || filled($row['text'] ?? null))) {
                    $validator->errors()->add('registration_host', 'Enter the host, for example NC State University.');

                    return;
                }
            }
        }];
    }

    /** An https address in printable ASCII with a plain host name, without a user part (R4-02). */
    public static function isSafeHttpsAddress(string $url): bool
    {
        if (preg_match('/^[\x21-\x7e]+$/', $url) !== 1 || str_contains($url, '\\')) {
            return false;
        }
        $parts = parse_url($url);
        $host = is_array($parts) ? ($parts['host'] ?? '') : '';
        if (! is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || $host === ''
            || isset($parts['user']) || isset($parts['pass'])
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return false;
        }
        foreach (explode('.', strtolower($host)) as $label) {
            if (str_starts_with($label, 'xn--')) {
                return false;
            }
        }
        // An "@" in the authority part (before the first / ? or #) is a user part in disguise; in the path it is fine.
        $authority = preg_split('/[\/?#]/', substr($url, 8), 2)[0];

        return ! str_contains($authority, '@');
    }

    /**
     * The filled fact rows of the Registration tab.
     *
     * @return list<array{label: string, text: string}>
     */
    public function registrationFacts(): array
    {
        return collect($this->validated('registration_facts') ?? [])
            ->filter(fn ($row) => filled($row['label'] ?? null) && filled($row['text'] ?? null))
            ->map(fn ($row) => ['label' => trim($row['label']), 'text' => trim($row['text'])])
            ->values()
            ->all();
    }

    /**
     * The filled key date rows, without the empty ones.
     *
     * @return list<array{label: string, date: string}>
     */
    public function keyDates(): array
    {
        return collect($this->validated('key_dates') ?? [])
            ->filter(fn ($row) => filled($row['label'] ?? null) && filled($row['date'] ?? null))
            ->map(fn ($row) => ['label' => trim($row['label']), 'date' => date('Y-m-d', strtotime($row['date']))])
            ->sortBy('date')
            ->values()
            ->all();
    }
}
