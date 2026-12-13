<?php

namespace App\Http\Requests\Admin;

use App\Conference\BookPdf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/**
 * The Book of Abstracts file and its page count (R4-19). `mimes` reads the content of the file (the fileinfo extension),
 * `extensions` reads the name the uploader gave: both must say PDF. The size rule comes first, so that a large file always gets
 * the size message. The type is checked once more when the file is stored. The file is optional: without one, only the number of
 * pages is saved (the controller asks for a file when none is stored).
 */
class ConferenceBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'book' => ['bail', 'nullable', 'file', 'max:'.BookPdf::MAX_KILOBYTES, 'extensions:pdf', 'mimes:pdf'],
            'pages' => ['required', 'integer', 'min:1', 'max:2000'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'book.uploaded' => BookPdf::TOO_LARGE,
            'book.max' => BookPdf::TOO_LARGE,
            'book.file' => BookPdf::WRONG_TYPE,
            'book.extensions' => BookPdf::WRONG_TYPE,
            'book.mimes' => BookPdf::WRONG_TYPE,
            'pages.required' => BookPdf::PAGES,
            'pages.integer' => BookPdf::PAGES,
            'pages.min' => BookPdf::PAGES,
            'pages.max' => BookPdf::PAGES,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('admin.conference.book.edit', $this->route('conference'));
    }
}
