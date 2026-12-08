<?php

namespace App\Http\Requests\Admin;

use App\Teaching\UnitSlides;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Adding or replacing the speaker's slides in the draft (R3-05). `mimes` reads the content of the file
 * (the fileinfo extension), `extensions` reads the name the uploader gave: both must allow the file.
 */
class TeachingSlidesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-teaching');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'slides' => ['bail', 'required', 'file', 'extensions:pdf,pptx,odp', 'mimes:pdf,pptx,odp', 'max:'.UnitSlides::MAX_KILOBYTES],
            'draft_saved_at' => ['present', 'nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slides.required' => 'Choose a file.',
            'slides.file' => UnitSlides::WRONG_TYPE,
            'slides.uploaded' => UnitSlides::TOO_LARGE,
            'slides.max' => UnitSlides::TOO_LARGE,
            'slides.extensions' => UnitSlides::WRONG_TYPE,
            'slides.mimes' => UnitSlides::WRONG_TYPE,
            'draft_saved_at.*' => 'Someone else saved this draft in the meantime. Reload the page.',
        ];
    }

    /** A stale form is shown in the slides card, like every other refusal of this form. */
    protected function failedValidation(Validator $validator): void
    {
        $errors = $validator->errors();
        if ($errors->has('draft_saved_at')) {
            $errors->add('slides', $errors->first('draft_saved_at'));
            $errors->forget('draft_saved_at');
        }
        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.teaching.units.edit', $this->route('unit')).'#slides';
    }
}
