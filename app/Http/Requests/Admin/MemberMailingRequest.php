<?php

namespace App\Http\Requests\Admin;

use App\Models\MemberMailing;
use App\Support\Input;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Save the draft of an e-mail to all members, or save it and show the preview (R8-05). Only the subject and
 * the message are read; every other field in the post is ignored. A list sent where one value belongs
 * (a forged form) becomes an empty text, so the answer is the message "Enter a subject.", never an error page.
 */
class MemberMailingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-members');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'subject' => trim(Input::text($this->input('subject'))),
            // One kind of line ending, so that the length and the stored text do not depend on the browser.
            'body' => str_replace(["\r\n", "\r"], "\n", Input::text($this->input('body'))),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $plain = function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail('Use plain text.');
            }
        };

        return [
            'subject' => ['required', 'string', 'max:'.MemberMailing::MAX_SUBJECT, 'not_regex:/[\x00-\x1F\x7F]/', $plain],
            'body' => ['required', 'string', 'max:'.MemberMailing::MAX_BODY, $plain],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'subject.required' => 'Enter a subject.',
            'subject.max' => 'The subject can have at most '.MemberMailing::MAX_SUBJECT.' characters.',
            'subject.not_regex' => 'The subject must be on one line.',
            'body.required' => 'Write the message.',
            'body.max' => 'The message can have at most 10,000 characters.',
            '*.string' => 'Use plain text.',
        ];
    }

    /** True when "Preview" was pressed: the draft is saved and the page opens at the preview. */
    public function wantsPreview(): bool
    {
        return Input::text($this->input('do')) === 'preview';
    }

    /** @return array{subject: string, body: string} */
    public function draftValues(): array
    {
        $data = $this->validated();

        return ['subject' => $data['subject'], 'body' => $data['body']];
    }
}
