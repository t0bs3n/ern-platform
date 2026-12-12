<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** The chair and the minute taker, typed for the record (R8-15). One line each, plain text, at most 150 characters, empty allowed. */
class RecordNamesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('run-assembly');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $line = ['nullable', 'string', 'max:150', LectureSeriesRequest::plainText(), function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && preg_match('/[\r\n\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                $fail('Use one line of plain text.');
            }
        }];

        return ['chair_name' => $line, 'minute_taker_name' => $line];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'chair_name.max' => 'The name of the chair is too long. At most 150 characters.',
            'minute_taker_name.max' => 'The name of the minute taker is too long. At most 150 characters.',
        ];
    }

    /** @return array{chair_name: ?string, minute_taker_name: ?string} Trimmed; an empty value is saved as null. */
    public function names(): array
    {
        $clean = fn (mixed $value): ?string => is_string($value) && trim($value) !== '' ? trim($value) : null;

        return ['chair_name' => $clean($this->validated('chair_name')), 'minute_taker_name' => $clean($this->validated('minute_taker_name'))];
    }
}
