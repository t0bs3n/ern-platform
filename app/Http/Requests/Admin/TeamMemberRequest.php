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
            'term_from' => ['nullable', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2101-01-01'],
            'term_until' => array_merge(
                ['nullable', 'date_format:Y-m-d', 'after:1999-12-31', 'before:2101-01-01'],
                // Only when a start date is given and valid; a bad start date has its own message.
                is_string($this->input('term_from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->input('term_from')) === 1 ? ['after_or_equal:term_from'] : [],
            ),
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
            '*.date_format' => 'Enter a valid date.',
            '*.after' => 'Enter a valid date.',
            '*.before' => 'Enter a valid date.',
            'term_until.after_or_equal' => 'The term cannot end before it starts.',
            '*.integer' => 'Enter a whole number.',
            '*.in' => 'Please choose one.',
        ];
    }
}
