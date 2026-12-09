<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\LectureProposalRequest;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The lecture team's form for a proposal added by hand (R3-20). The texts follow the rules and messages of the
 * proposal form. The route gate checks the role first; this checks it again.
 */
class ManualProposalRequest extends FormRequest
{
    public const AGREEMENT_MISSING = 'Confirm that the speaker agreed to the publication.';

    /** A fixed address, never the page the browser says it came from. */
    protected $redirectRoute = 'admin.teaching.proposals.create';

    public function authorize(): bool
    {
        return $this->user()?->can('manage-teaching') === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return LectureProposalRequest::lectureRules() + LectureProposalRequest::speakerRules() + [
            'start_step' => ['required', 'in:0,2,3'],
            'lecture_series_id' => ['nullable', 'integer', 'exists:lecture_series,id'],
            'publish_agreed' => ['required', 'in:1'],
            'send_link' => ['nullable', 'in:1'],
            'confirm_duplicate' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return LectureProposalRequest::fieldMessages() + [
            'email.email' => 'Enter an e-mail address, for example you@university.edu.',
            'publish_agreed.required' => self::AGREEMENT_MISSING,
            'publish_agreed.in' => self::AGREEMENT_MISSING,
            'start_step.required' => 'Please choose one.',
            'start_step.in' => 'Please choose one.',
            'lecture_series_id.integer' => 'Choose a series from the list.',
            'lecture_series_id.exists' => 'Choose a series from the list.',
        ];
    }
}
