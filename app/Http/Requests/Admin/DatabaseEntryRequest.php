<?php

namespace App\Http\Requests\Admin;

use App\Database\Keywords;
use App\Models\Publication;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The edit form of a database entry (R2-08). */
class DatabaseEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('manage-database');
    }

    /** The DOI is checked in the form it is stored in: small letters, no web address in front. */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('doi'))) {
            $doi = Str::lower(trim((string) preg_replace('#^\s*(https?://((dx|www)\.)?doi\.org/|doi:\s*)#i', '', $this->input('doi'))));
            $this->merge(['doi' => $doi === '' ? null : $doi]);
        }
        // The keywords are stored in one form (R2-27): single spaces, no empty parts, no repeats. A text that is
        // far too long is left as it is, so that the length rule refuses it.
        $keywords = $this->input('keywords');
        if (is_string($keywords) && mb_strlen($keywords) <= 2000) {
            $words = Keywords::split($keywords);
            $this->merge(['keywords' => $words === [] ? null : implode('; ', $words)]);
        }
        $this->merge(['open_access' => $this->boolean('open_access')]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::fieldRules($this->route('publication')?->id);
    }

    /**
     * The rules of the entry fields, also used by the queue (R2-17), which publishes from a
     * candidate and has no summary.
     *
     * @return array<string, mixed>
     */
    public static function fieldRules(?int $ignoreId, bool $withSummary = true): array
    {
        $rules = [
            'type' => ['required', Rule::in(array_keys(Publication::TYPES))],
            'title' => ['required', 'string', 'max:1000'],
            'authors' => ['required', 'string', 'max:2000'],
            'year' => ['required', 'integer', 'between:1950,'.(now()->year + 1)],
            'venue' => ['required', 'string', 'max:500'],
            'doi' => ['nullable', 'string', 'max:255', 'regex:#^10\.\d{4,9}/\S+$#', Rule::unique('publications', 'doi')->ignore($ignoreId)],
            'url' => ['nullable', 'string', 'max:2048', 'regex:#^https://[^\s<>"]+$#i', 'url'],
            'language' => ['required', Rule::in(array_keys(Publication::LANGUAGES))],
            'topic' => ['nullable', Rule::in(Publication::TOPICS)],
            'open_access' => ['boolean'],
        ];
        if ($withSummary) {
            $rules['summary'] = ['nullable', 'string', 'max:1500'];
            // The abstract of the publication itself (R2-06). Not in the queue: a found article has none.
            $rules['abstract'] = ['nullable', 'string', 'max:10000'];
            // The authors' own words (R2-27), separated by semicolons.
            $rules['keywords'] = ['nullable', 'string', 'max:1000', function (string $attribute, mixed $value, \Closure $fail) {
                $problem = is_string($value) ? Keywords::parse($value)[1] : null;
                if ($problem !== null) {
                    $fail(Keywords::MESSAGES[$problem]);
                }
            }];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return self::fieldMessages();
    }

    /** @return array<string, string> */
    public static function fieldMessages(): array
    {
        return [
            'title.required' => 'Enter the title.',
            'authors.required' => 'Enter the authors, as in the citation: Surname, A., & Surname, B.',
            'year.required' => 'Enter the year.',
            'year.integer' => 'Enter the year as four digits.',
            'year.between' => 'Enter a year from 1950 to '.(now()->year + 1).'.',
            'venue.required' => 'Enter the journal, publisher or book.',
            'doi.regex' => 'Enter the DOI as it starts with 10., for example 10.1186/s40798-026-01134-6.',
            'doi.unique' => 'Another entry has this DOI already.',
            'url.regex' => 'Enter an address that starts with https://.',
            'url.url' => 'Enter an address that starts with https://.',
            'summary.max' => 'Keep the summary to 1,500 characters.',
            'abstract.max' => 'Keep the abstract to 10,000 characters.',
            'keywords.max' => 'Keep the keywords to 1,000 characters.',
            'type.*' => 'Please choose one.',
            'language.*' => 'Please choose one.',
            'topic.required' => 'Choose a topic.',
            'topic.in' => 'Please choose one.',
            '*.max' => 'This is too long.',
        ];
    }
}
