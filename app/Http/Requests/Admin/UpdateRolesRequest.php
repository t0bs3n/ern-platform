<?php

namespace App\Http\Requests\Admin;

use App\Enums\Role;
use App\Members\ChangeRoles;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UpdateRolesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('administer');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'roles' => ['nullable', 'array'],
            'roles.*' => [Rule::enum(Role::class)],
            // The roles the page showed (R1-59), so that an old page cannot give a removed role back.
            'shown' => ['nullable', 'array'],
            'shown.*' => [Rule::enum(Role::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['roles.*' => 'Choose roles from the list.', 'roles.array' => 'Choose roles from the list.', 'shown.*' => ChangeRoles::CHANGED, 'shown.array' => ChangeRoles::CHANGED];
    }

    /** @return list<Role> */
    public function roles(): array
    {
        return array_map(fn (string $value) => Role::from($value), array_values((array) $this->validated('roles', [])));
    }

    /** @return list<Role>|null the roles the page showed; null when the post does not say */
    public function shown(): ?array
    {
        $shown = $this->validated('shown');

        return is_array($shown) ? array_map(fn (string $value) => Role::from($value), array_values($shown)) : null;
    }
}
