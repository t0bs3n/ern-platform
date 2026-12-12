<?php

namespace App\Http\Requests\Admin;

use App\Assembly\SignedMinutes;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The signed minutes as a PDF (R8-15). `mimes` reads the content of the file (the fileinfo extension), `extensions` reads the
 * name the uploader gave: both must say PDF. The size is checked here and the type is checked once more when the file is stored.
 */
class MinutesUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('run-assembly');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['minutes' => ['bail', 'required', 'file', 'extensions:pdf', 'mimes:pdf', 'max:'.SignedMinutes::MAX_KILOBYTES]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'minutes.required' => SignedMinutes::WRONG_TYPE,
            'minutes.file' => SignedMinutes::WRONG_TYPE,
            'minutes.uploaded' => SignedMinutes::TOO_LARGE,
            'minutes.max' => SignedMinutes::TOO_LARGE,
            'minutes.extensions' => SignedMinutes::WRONG_TYPE,
            'minutes.mimes' => SignedMinutes::WRONG_TYPE,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.assembly.edit', $this->route('assembly')).'#minutes';
    }
}
