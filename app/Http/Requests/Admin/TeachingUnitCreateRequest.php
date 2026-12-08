<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

/** "New teaching unit" in the Teaching tab (R3-02): the title only. */
class TeachingUnitCreateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-teaching');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['title' => TeachingUnitDraftRequest::titleRules()];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return TeachingUnitDraftRequest::titleMessages();
    }
}
