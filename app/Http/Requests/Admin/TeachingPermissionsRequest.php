<?php

namespace App\Http\Requests\Admin;

use App\Teaching\PermissionTexts;
use Illuminate\Foundation\Http\FormRequest;

/** "Save the permissions" in the editor (R3-05). The form says what is wanted; the controller decides against the stored row. */
class TeachingPermissionsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-teaching');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'permissions_paper_date' => ['nullable', 'string', 'date_format:Y-m-d'],
            'permissions_stamp' => ['required', 'string', 'size:64'],
        ];
        // An unticked box sends nothing. A ticked box sends 1. Anything else, a list included, is refused.
        foreach (array_keys(PermissionTexts::LABELS) as $key) {
            $rules[$key] = ['nullable', 'string', 'in:1'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'permission_recording.*' => 'Please choose one.',
            'permission_slides_share.*' => 'Please choose one.',
            'permission_slides_adapt.*' => 'Please choose one.',
            'permissions_paper_date.*' => 'Enter a valid date.',
            'permissions_stamp.*' => 'The permissions changed in the meantime. Reload the page.',
        ];
    }

    /** What the form wants for each of the three permissions. @return array<string, bool> */
    public function wanted(): array
    {
        $wanted = [];
        foreach (array_keys(PermissionTexts::LABELS) as $key) {
            $wanted[$key] = $this->validated($key) === '1';
        }

        return $wanted;
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.teaching.units.edit', $this->route('unit')).'#permissions';
    }
}
