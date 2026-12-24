<?php

namespace App\Http\Requests\Admin;

use App\Models\PressSource;
use App\Press\FeedAddress;
use App\Support\Input;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

/** R6-02: a press source. Saving checks the address by its letters only: no name lookup and no request to the outside. */
class PressSourceRequest extends FormRequest
{
    public const ALREADY_LISTED = 'This feed is in the list already.';

    public const FULL = 'There are 10 sources already. Remove one first.';

    public function authorize(): bool
    {
        return Gate::allows('edit-content');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $address = function (string $attribute, mixed $value, \Closure $fail): void {
            if (is_string($value) && ($reason = FeedAddress::check($value)) !== null) {
                $fail($reason);
            }
        };

        return [
            'name' => ['required', 'string', 'max:80'],
            'feed_url' => ['bail', 'required', 'string', $address],
            'site_url' => ['bail', 'required', 'string', $address],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name of the source.',
            'name.max' => 'The name is too long. Use at most 80 characters.',
            'feed_url.required' => 'Enter the web address of the feed.',
            'site_url.required' => "Enter the address of the source's website.",
            '*.required' => 'This field is needed.',
            '*.max' => 'This is too long.',
            '*.string' => 'Enter text.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $current = $this->route('source');
            $hash = PressSource::hashOf(FeedAddress::normalize(Input::text($this->input('feed_url'))));
            $taken = PressSource::query()->where('feed_hash', $hash)
                ->when($current instanceof PressSource, fn ($query) => $query->where('id', '!=', $current->id))
                ->exists();
            if ($taken) {
                $validator->errors()->add('feed_url', self::ALREADY_LISTED);

                return;
            }
            if (! $current instanceof PressSource && PressSource::query()->count() >= PressSource::MAX) {
                $validator->errors()->add('source', self::FULL);
            }
        });
    }
}
