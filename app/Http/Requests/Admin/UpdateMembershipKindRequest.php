<?php

namespace App\Http\Requests\Admin;

use App\Members\MembershipKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/** The kind of membership of one member (R8-01). An honorary member is an ordinary or an extraordinary member. */
class UpdateMembershipKindRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-members');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'kind' => ['nullable', 'string', Rule::enum(MembershipKind::class)],
            'honorary' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['kind.*' => 'Choose the kind of membership.', 'honorary.*' => 'Choose the kind of membership.'];
    }

    /** @return array<int, callable> */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isEmpty() && $this->boolean('honorary') && $this->kind() === null) {
                $validator->errors()->add('kind', 'An honorary member is an ordinary or an extraordinary member. Choose the kind.');
            }
        }];
    }

    public function kind(): ?MembershipKind
    {
        return MembershipKind::tryFrom((string) $this->input('kind'));
    }

    public function honorary(): bool
    {
        return $this->boolean('honorary');
    }
}
