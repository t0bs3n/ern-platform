<?php

namespace App\Http\Requests\Admin;

use App\Models\ConferenceSponsor;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Adding and changing a sponsor (R4-18). The type and size of the logo picture are judged again by CleanImage, by content. */
class ConferenceSponsorRequest extends FormRequest
{
    public const LOGO_TOO_LARGE = 'The logo is too large. Choose one under 2 MB.';

    public const NOT_A_LOGO = 'The logo must be a PNG or JPEG file. SVG files are not accepted.';

    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'level' => ['required', 'string', Rule::in(array_keys(ConferenceSponsor::LEVELS))],
            'link' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || ! ConferenceRequest::isSafeHttpsAddress($value)) {
                    $fail("Enter the address of the sponsor's website. It must start with https:// and have no user name in it.");
                }
            }],
            'logo' => ['nullable', 'file', 'max:2048'],
            // The day is counted in Berlin, where the conference team works.
            'agreed_on' => ['nullable', 'date', 'required_if_accepted:shown', 'before_or_equal:'.now('Europe/Berlin')->toDateString()],
            'shown' => ['sometimes', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name of the sponsor.',
            'name.max' => 'The name is too long. Use at most 120 characters.',
            'level.required' => 'Please choose the level.',
            'level.in' => 'Please choose the level.',
            'logo.max' => self::LOGO_TOO_LARGE,
            'logo.uploaded' => self::LOGO_TOO_LARGE,
            'logo.file' => self::NOT_A_LOGO,
            'agreed_on.date' => 'Enter a valid date.',
            'agreed_on.before_or_equal' => 'The date of the agreement cannot be in the future.',
            'agreed_on.required_if_accepted' => 'Enter the day the sponsor agreed before you tick "Show on the site".',
            'position.integer' => 'Enter a whole number.',
            'position.min' => 'Enter a whole number from 0 to 65535.',
            'position.max' => 'Enter a whole number from 0 to 65535.',
            'link.max' => "Enter the address of the sponsor's website. It must start with https:// and have no user name in it.",
        ];
    }
}
