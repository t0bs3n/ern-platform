<?php

namespace App\Http\Requests;

use App\Models\LectureProposal;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The proposal form (R3-14). Messages as in the mockup and the join form. A signed-in member's name and address
 * come from the account: what a member posts for them is neither validated nor kept.
 */
class LectureProposalRequest extends FormRequest
{
    /** The longest each text may be: the form's maxlength and the rules use these numbers. */
    public const LIMITS = [
        'title' => 200, 'description' => 2000, 'outcomes' => 1500, 'name' => 150, 'email' => 255,
        'expertise' => 1500, 'availability' => 200, 'timezone_note' => 100, 'materials_offer' => 1500, 'support_wish' => 1500,
    ];

    public function authorize(): bool
    {
        return true;
    }

    /** The signed-in member whose account is used, or null for a guest (also a signed-in user without the member role). */
    public function member(): ?User
    {
        $user = $this->user();

        return $user instanceof User && $user->can('use-member-area') ? $user : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'title' => ['required', 'string', 'max:'.self::LIMITS['title']],
            'description' => ['required', 'string', 'max:'.self::LIMITS['description']],
            'level' => ['required', 'string', Rule::in(LectureProposal::LEVELS)],
            'format' => ['required', 'string', Rule::in(LectureProposal::FORMATS)],
            'outcomes' => ['nullable', 'string', 'max:'.self::LIMITS['outcomes']],
            'expertise' => ['nullable', 'string', 'max:'.self::LIMITS['expertise']],
            'availability' => ['nullable', 'string', 'max:'.self::LIMITS['availability']],
            'timezone_note' => ['nullable', 'string', 'max:'.self::LIMITS['timezone_note']],
            'materials_offer' => ['nullable', 'string', 'max:'.self::LIMITS['materials_offer']],
            'support_wish' => ['nullable', 'string', 'max:'.self::LIMITS['support_wish']],
            // The hidden field for spam robots ("website") has no rule on purpose: whatever a robot puts there
            // must not cause an error that tells it apart. The controller reads it with input().
        ];

        if ($this->member() === null) {
            $rules['name'] = ['required', 'string', 'max:'.self::LIMITS['name']];
            $rules['email'] = ['required', 'string', 'max:'.self::LIMITS['email'], 'email:rfc'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [];
        foreach (array_keys(self::LIMITS) as $field) {
            $messages[$field.'.required'] = 'This field is needed.';
            $messages[$field.'.string'] = 'This field is needed.';
            $messages[$field.'.max'] = 'This is too long.';
        }

        return $messages + [
            'email.email' => 'Enter an e-mail address, for example you@university.edu.',
            'level.required' => 'Please choose one.',
            'level.string' => 'Please choose one.',
            'level.in' => 'Please choose one.',
            'format.required' => 'Please choose one.',
            'format.string' => 'Please choose one.',
            'format.in' => 'Please choose one.',
        ];
    }
}
