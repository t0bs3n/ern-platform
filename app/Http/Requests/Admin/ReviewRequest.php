<?php

namespace App\Http\Requests\Admin;

use App\Models\SubmissionReview;
use App\Support\Input;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** The review form (R5-09). The row itself is checked by the route's policy `review`; this checks the two fields. */
class ReviewRequest extends FormRequest
{
    public const MAX_COMMENTS = 4000;

    public function authorize(): bool
    {
        return Gate::allows('review-submissions');
    }

    /** A browser sends a line break as two characters: one counts as one, and the text is stored with "\n". */
    protected function prepareForValidation(): void
    {
        $comments = trim(str_replace(["\r\n", "\r"], "\n", Input::text($this->input('comments'))));
        $this->merge([
            'recommendation' => Input::text($this->input('recommendation')),
            'comments' => $comments === '' ? null : $comments,
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'recommendation' => ['required', 'in:'.implode(',', array_keys(SubmissionReview::RECOMMENDATIONS))],
            'comments' => ['required', 'string', 'max:'.self::MAX_COMMENTS],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'recommendation.required' => 'Please choose one.',
            'recommendation.in' => 'Please choose one.',
            'comments.required' => 'This field is needed.',
            'comments.max' => 'This is too long. Use at most 4,000 characters.',
        ];
    }

    /** Back to the review itself, never to the previous address. */
    protected function getRedirectUrl(): string
    {
        $review = $this->route('review');

        return $this->redirector->getUrlGenerator()->route('admin.conference.reviews.show', $review);
    }
}
