<?php

namespace App\Http\Requests\Admin;

use App\Models\ReadingList;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The form of a reading list in the Database tab (R2-09). */
class ReadingListRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-database');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'note' => ['required', 'string', 'max:500'],
            'order' => ['required', Rule::in([ReadingList::NEWEST_FIRST, ReadingList::OLDEST_FIRST])],
            'position' => ['nullable', 'integer', 'between:0,9999'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name of the list.',
            'note.required' => 'Enter the line under the name.',
            'order.*' => 'Please choose one.',
            'position.*' => 'Enter a number from 0 to 9999, or leave it empty.',
            '*.max' => 'This is too long.',
        ];
    }
}
