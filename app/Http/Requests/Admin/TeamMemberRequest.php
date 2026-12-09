<?php

namespace App\Http\Requests\Admin;

use App\Models\TeamMember;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TeamMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('edit-content');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // While the entry is linked, the name and the institution come from the profile and are not read (R8-18).
        $person = $this->route('person');
        $linked = $person instanceof TeamMember && $person->loadMissing('account')->isLinked();

        return [
            'group' => ['required', Rule::in(array_keys(TeamMember::GROUPS))],
            'name' => [$linked ? 'nullable' : 'required', 'string', 'max:120'],
            'affiliation' => ['nullable', 'string', 'max:200'],
            'role_title' => ['required', 'string', 'max:120'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name.',
            'role_title.required' => 'Enter the role, for example Board Member.',
            'group.in' => 'Choose where the person is shown.',
            // Plain fallbacks, so that no message names an internal field (review of December 2026).
            '*.required' => 'This field is needed.',
            'position.integer' => 'Enter a whole number.',
            'position.min' => 'Enter a number from 0 to 9999.',
            'position.max' => 'Enter a number from 0 to 9999.',
            '*.max' => 'This is too long.',
            '*.min' => 'This is too short.',
            '*.date' => 'Enter a valid date.',
            '*.integer' => 'Enter a whole number.',
            '*.in' => 'Please choose one.',
        ];
    }
}
