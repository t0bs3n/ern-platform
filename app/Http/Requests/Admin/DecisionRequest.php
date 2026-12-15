<?php

namespace App\Http\Requests\Admin;

use App\Conference\FinalDecision;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Support\Input;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The final decision form (R5-10). The submission is checked by the route's policy `decide`; this checks the fields. The form has
 * two buttons: `do=save` and `do=take` ("Take over the reviewer comments", which stores nothing). A take needs no result.
 */
class DecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('decide-submissions');
    }

    /** A browser sends a line break as two characters: one counts as one, and the text is stored with "\n". */
    protected function prepareForValidation(): void
    {
        $feedback = trim(str_replace(["\r\n", "\r"], "\n", Input::text($this->input('feedback'))));
        $this->merge([
            'do' => Input::text($this->input('do')),
            'result' => Input::text($this->input('result')),
            'feedback' => $feedback === '' ? null : $feedback,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->input('do') === 'take') {
            // The text may pass the limit on its way here: the notice after the take-over says so.
            return ['do' => ['in:save,take'], 'result' => ['nullable', 'string', 'max:10'], 'feedback' => ['nullable', 'string', 'max:20000']];
        }
        $submission = $this->route('submission');
        $round = $submission instanceof Submission ? FinalDecision::currentRound($submission) : null;
        $results = array_keys(FinalDecision::resultsFor($round));

        return [
            'do' => ['required', 'in:save,take'],
            'result' => ['required', 'in:'.implode(',', $results)],
            'feedback' => [
                'nullable', 'string', 'max:'.FinalDecision::MAX_FEEDBACK,
                // Authors cannot know what to change without it (decided by Tobi on 15 December 2026).
                'required_if:result,'.SubmissionDecision::REVISE,
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'do.required' => 'Please use one of the buttons of the form.',
            'do.in' => 'Please use one of the buttons of the form.',
            'result.required' => FinalDecision::CHOOSE,
            'result.in' => FinalDecision::CHOOSE,
            'feedback.max' => 'This is too long. Use at most 4,000 characters.',
            'feedback.required_if' => FinalDecision::FEEDBACK_FOR_REVISE,
        ];
    }

    /** Back to the decision of the submission itself, never to the previous address. */
    protected function getRedirectUrl(): string
    {
        return $this->redirector->getUrlGenerator()->route('admin.conference.submissions.show', [$this->route('conference'), $this->route('submission')]).'#decision';
    }
}
