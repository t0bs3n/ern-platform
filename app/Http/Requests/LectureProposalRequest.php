<?php

namespace App\Http\Requests;

use App\Models\LectureProposal;
use App\Models\User;
use App\Rules\SendableAddress;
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
        // The hidden field for spam robots ("website") has no rule on purpose: whatever a robot puts there
        // must not cause an error that tells it apart. The controller reads it with input().
        $shared = self::lectureRules();
        $speaker = self::speakerRules();
        $rules = [
            'title' => $shared['title'],
            'description' => $shared['description'],
            'level' => $shared['level'],
            'format' => $shared['format'],
            'outcomes' => $shared['outcomes'],
            'expertise' => $speaker['expertise'],
            'availability' => $speaker['availability'],
            'timezone_note' => $speaker['timezone_note'],
            'materials_offer' => $shared['materials_offer'],
            'support_wish' => $shared['support_wish'],
        ];

        if ($this->member() === null) {
            $rules['name'] = $speaker['name'];
            $rules['email'] = $speaker['email'];
        }

        return $rules;
    }

    /**
     * The rules of parts 1 and 3 of the form (the lecture, the materials and the support). The speaker's revision
     * in "My lectures" (R3-15) uses the same rules, so that the two forms cannot drift apart.
     *
     * @return array<string, list<mixed>>
     */
    public static function lectureRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:'.self::LIMITS['title']],
            'description' => ['required', 'string', 'max:'.self::LIMITS['description']],
            'level' => ['required', 'string', Rule::in(LectureProposal::LEVELS)],
            'format' => ['required', 'string', Rule::in(LectureProposal::FORMATS)],
            'outcomes' => ['nullable', 'string', 'max:'.self::LIMITS['outcomes']],
            'materials_offer' => ['nullable', 'string', 'max:'.self::LIMITS['materials_offer']],
            'support_wish' => ['nullable', 'string', 'max:'.self::LIMITS['support_wish']],
        ];
    }

    /**
     * The rules of part 2 of the form (the speaker). The lecture team's form for a proposal added by hand (R3-20)
     * uses the same rules. Here the proposal form applies name and e-mail to guests only.
     *
     * @return array<string, list<mixed>>
     */
    public static function speakerRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:'.self::LIMITS['name']],
            'email' => ['bail', 'required', 'string', 'max:'.self::LIMITS['email'], 'email:rfc', new SendableAddress],
            'expertise' => ['nullable', 'string', 'max:'.self::LIMITS['expertise']],
            'availability' => ['nullable', 'string', 'max:'.self::LIMITS['availability']],
            'timezone_note' => ['nullable', 'string', 'max:'.self::LIMITS['timezone_note']],
        ];
    }

    /**
     * The messages of the fields every form shares.
     *
     * @return array<string, string>
     */
    public static function fieldMessages(): array
    {
        $messages = [];
        foreach (array_keys(self::LIMITS) as $field) {
            $messages[$field.'.required'] = 'This field is needed.';
            $messages[$field.'.string'] = 'This field is needed.';
            $messages[$field.'.max'] = 'This is too long.';
        }

        return $messages + [
            'level.required' => 'Please choose one.',
            'level.string' => 'Please choose one.',
            'level.in' => 'Please choose one.',
            'format.required' => 'Please choose one.',
            'format.string' => 'Please choose one.',
            'format.in' => 'Please choose one.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::fieldMessages() + [
            'email.email' => 'Enter an e-mail address, for example you@university.edu.',
        ];
    }
}
