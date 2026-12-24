<?php

namespace App\Http\Requests\Admin;

use App\Atlas\Countries;
use App\Atlas\EntryPeople;
use App\Atlas\Methods;
use App\Atlas\Topics;
use App\Database\ApaAuthors;
use App\Database\Keywords;
use App\Models\Publication;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** The edit form of a database entry (R2-08). */
class DatabaseEntryRequest extends FormRequest
{
    /** The fields that do not stand in the table of the entry, or are not fillable there (R9-05). */
    public const ATLAS_FIELDS = ['topics', 'themes', 'method', 'countries', EntryPeople::FIELD];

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
        $this->merge(['open_access' => $this->boolean('open_access')] + self::cleanAtlas($this->only(['topics', 'themes'])));
    }

    /**
     * Topics and themes without the empty value that the form sends so that "nothing ticked" arrives, and without repeats.
     * Anything that is not a plain list of texts is left for the rules to refuse.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function cleanAtlas(array $input): array
    {
        return array_map(function (mixed $value): mixed {
            if (! is_array($value)) {
                return $value;
            }
            $value = array_values(array_filter($value, fn (mixed $item) => $item !== null && $item !== ''));

            return array_filter($value, 'is_string') === $value ? array_values(array_unique($value)) : $value;
        }, array_intersect_key($input, ['topics' => true, 'themes' => true]));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $entry = $this->route('publication');

        // The people only stand in the editor of an entry (R9-13). Which ones may be ticked is decided under the lock.
        return self::fieldRules($entry?->id, venueMayBeEmpty: $entry?->venue === '') + [
            EntryPeople::FIELD => ['bail', 'nullable', 'array', 'max:'.(ApaAuthors::MAX_AUTHORS + 1), function (string $attribute, mixed $value, \Closure $fail): void {
                foreach ((array) $value as $id) {
                    if ($id !== null && $id !== '' && (! is_string($id) || preg_match('/\A[1-9]\d{0,17}\z/', $id) !== 1)) {
                        $fail(EntryPeople::NOT_OFFERED);

                        return;
                    }
                }
            }],
        ];
    }

    /**
     * The rules of the entry fields, also used by the queue (R2-17), which publishes from a
     * candidate and has no summary.
     *
     * @return array<string, mixed>
     */
    public static function fieldRules(?int $ignoreId, bool $withSummary = true, bool $venueMayBeEmpty = false): array
    {
        $rules = [
            'type' => ['required', Rule::in(array_keys(Publication::TYPES))],
            'title' => ['required', 'string', 'max:1000'],
            'authors' => ['required', 'string', 'max:2000'],
            'year' => ['required', 'integer', 'between:1950,'.(now()->year + 1)],
            // Only works of the literature database come without a venue (R9-03): nobody can empty one here.
            'venue' => [$venueMayBeEmpty ? 'nullable' : 'required', 'string', 'max:500'],
            'doi' => ['nullable', 'string', 'max:255', 'regex:#^10\.\d{4,9}/\S+$#', Rule::unique('publications', 'doi')->ignore($ignoreId)],
            'url' => ['nullable', 'string', 'max:2048', 'regex:#^https://[^\s<>"]+$#i', 'url'],
            'language' => ['required', Rule::in(array_keys(Publication::LANGUAGES))],
            'topics' => ['bail', 'nullable', 'array', 'max:'.Topics::MAX_PER_WORK, self::fromList(Topics::keys())],
            'themes' => ['bail', 'nullable', 'array', 'max:'.Topics::MAX_THEMES_PER_WORK, self::fromList(Topics::themeKeys())],
            'method' => ['nullable', Rule::in(Methods::keys())],
            'countries' => ['bail', 'nullable', 'string', 'max:200', function (string $attribute, mixed $value, \Closure $fail): void {
                ['codes' => $codes, 'unknown' => $unknown] = Countries::parse((string) $value);
                if ($unknown !== []) {
                    $fail('Not a country code: '.implode(', ', array_map(fn (string $code) => mb_substr($code, 0, 10), array_slice($unknown, 0, 5))).'. Use two-letter codes, for example DE, KR, US.');
                } elseif (count($codes) > Countries::MAX_PER_WORK) {
                    $fail('Enter at most '.Countries::MAX_PER_WORK.' countries.');
                }
            }],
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

    /**
     * Every item is in the list, letter for letter. One rule on the field itself, so that the message stands at the field.
     *
     * @param  list<string>  $allowed
     */
    private static function fromList(array $allowed): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($allowed): void {
            foreach ((array) $value as $item) {
                if (! in_array($item, $allowed, true)) {
                    $fail('Please choose from the list.');

                    return;
                }
            }
        };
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
            'topics.required' => 'Choose a topic.',
            'topics.array' => 'Please choose from the list.',
            'topics.max' => 'Choose at most three topics.',
            'themes.array' => 'Please choose from the list.',
            'themes.max' => 'Choose at most twelve themes.',
            'method.*' => 'Please choose one.',
            '*.max' => 'This is too long.',
        ];
    }
}
