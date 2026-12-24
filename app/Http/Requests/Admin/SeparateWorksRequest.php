<?php

namespace App\Http\Requests\Admin;

use App\Atlas\LiteraturePeopleFile;
use App\Atlas\PeopleDesk;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** "These works are by somebody else" on the page of a person (R9-13). */
class SeparateWorksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-database');
    }

    protected function prepareForValidation(): void
    {
        foreach (['name', 'family_name', 'institution'] as $field) {
            if (is_string($this->input($field)) && mb_check_encoding($this->input($field), 'UTF-8')) {
                $this->merge([$field => Str::squish($this->input($field))]);
            }
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'do' => ['required', Rule::in(['remove', 'move'])],
            'works' => ['bail', 'required', 'array', 'max:'.PeopleDesk::MOST_WORKS, function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $key) {
                    if (! is_string($key) || preg_match('/\A(?:publication|abstract)-[1-9]\d{0,17}\z/', $key) !== 1) {
                        $fail('Tick at least one work.');

                        return;
                    }
                }
            }],
        ];
        if ($this->input('do') !== 'move') {
            return $rules;
        }

        return $rules + [
            'name' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (LiteraturePeopleFile::nameProblem((string) $value, 'Example') !== null) {
                    $fail($this->messages()['name.required']);
                }
            }],
            'family_name' => ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (LiteraturePeopleFile::nameProblem('Example', (string) $value) !== null) {
                    $fail($this->messages()['family_name.required']);
                }
            }],
            'institution' => ['nullable', 'string', 'max:200'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'do.*' => 'Please choose one.',
            'works.required' => 'Tick at least one work.',
            'works.array' => 'Tick at least one work.',
            'works.max' => 'Tick at most '.PeopleDesk::MOST_WORKS.' works at a time.',
            'name.required' => 'Enter the name without a title and without a comma, for example Alex Example.',
            'name.string' => 'Enter the name without a title and without a comma, for example Alex Example.',
            'family_name.required' => 'Enter the family name.',
            'family_name.string' => 'Enter the family name.',
            'institution.*' => 'Keep the institution to 200 characters.',
        ];
    }

    /** @return list<string> */
    public function works(): array
    {
        return array_values(array_unique($this->validated('works')));
    }

    /** @return array{name: string, family_name: string, institution: ?string}|null */
    public function newPerson(): ?array
    {
        return $this->validated('do') !== 'move' ? null : [
            'name' => $this->validated('name'), 'family_name' => $this->validated('family_name'), 'institution' => $this->validated('institution') ?: null,
        ];
    }
}
