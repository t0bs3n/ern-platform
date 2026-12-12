<?php

namespace App\Http\Requests\Admin;

use App\Conference\AbstractLists;
use App\Models\ConferenceAbstract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Adding and changing an abstract (R4-04). Only the content fields are read: never the status, the recording
 * fields, the reference of the import or the conference (they are not in the rules, so `validated()` drops them).
 */
class ConferenceAbstractRequest extends FormRequest
{
    public const NAMES_MESSAGE = 'At most 30 names of at most 120 characters each.';

    public const KEYWORDS_MESSAGE = 'At most 10 keywords of at most 60 characters each.';

    public const REFERENCES_MESSAGE = 'At most 80 references of at most 1,000 characters each.';

    public const NO_TEXT_MESSAGE = 'Add the text of the abstract.';

    public const SECTIONS_TOO_LONG_MESSAGE = 'Joined to the section before it, the text is longer than 6,000 characters. Give it a heading or shorten it.';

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
            'title' => ['required', 'string', 'max:'.ConferenceAbstract::TITLE_MAX],
            'byline' => ['required', 'string', 'max:'.ConferenceAbstract::BYLINE_MAX],
            'author_names' => ['nullable', 'string', 'max:5000'],
            'format' => ['required', 'string', Rule::in(array_keys(ConferenceAbstract::FORMATS))],
            'book_page' => ['nullable', 'integer', 'min:1', 'max:2000'],
            'position' => ['required', 'integer', 'min:0', 'max:100000'],
            'sections' => ['nullable', 'array', 'max:'.AbstractLists::MAX_SECTIONS],
            'sections.*' => ['array'],
            'sections.*.heading' => ['nullable', 'string', 'max:'.AbstractLists::MAX_HEADING],
            'sections.*.text' => ['nullable', 'string', 'max:'.AbstractLists::MAX_SECTION_TEXT],
            'keywords' => ['nullable', 'string', 'max:1000'],
            'references' => ['nullable', 'string', 'max:90000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'title.required' => 'Enter the title.',
            'title.max' => 'The title is too long. Use at most 400 characters.',
            'byline.required' => 'Enter the authors as printed.',
            'byline.max' => 'The authors are too long. Use at most 1,000 characters.',
            'author_names.max' => self::NAMES_MESSAGE,
            'format.required' => 'Please choose the format.',
            'format.in' => 'Please choose the format.',
            'book_page.integer' => 'Enter a whole number from 1 to 2000.',
            'book_page.min' => 'Enter a whole number from 1 to 2000.',
            'book_page.max' => 'Enter a whole number from 1 to 2000.',
            'position.required' => 'Enter the position.',
            'position.integer' => 'Enter a whole number from 0 to 100000.',
            'position.min' => 'Enter a whole number from 0 to 100000.',
            'position.max' => 'Enter a whole number from 0 to 100000.',
            'sections.max' => 'At most 10 sections.',
            'sections.array' => 'At most 10 sections.',
            'sections.*.array' => 'At most 10 sections.',
            'sections.*.heading.max' => 'The heading is too long. Use at most 120 characters.',
            'sections.*.text.max' => 'The text is too long. Use at most 6,000 characters.',
            'keywords.max' => self::KEYWORDS_MESSAGE,
            'references.max' => self::REFERENCES_MESSAGE,
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $errors = $validator->errors();
            $data = $validator->getData();
            // A list is checked only when its field passed the rules (a forged non-text value is refused there).
            $text = fn (string $key): ?string => ! $errors->has($key) && is_scalar($data[$key] ?? '') ? (string) ($data[$key] ?? '') : null;

            if (($names = $text('author_names')) !== null && ! AbstractLists::namesFit(AbstractLists::names($names))) {
                $errors->add('author_names', self::NAMES_MESSAGE);
            }
            if (($keywords = $text('keywords')) !== null && ! AbstractLists::keywordsFit(AbstractLists::keywords($keywords))) {
                $errors->add('keywords', self::KEYWORDS_MESSAGE);
            }
            if (($references = $text('references')) !== null && ! AbstractLists::referencesFit(AbstractLists::references($references))) {
                $errors->add('references', self::REFERENCES_MESSAGE);
            }

            $rows = $data['sections'] ?? [];
            if (! $errors->has('sections') && is_array($rows) && ! collect($errors->keys())->contains(fn ($key) => str_starts_with($key, 'sections.'))) {
                $sections = AbstractLists::sections($rows);
                if ($sections === []) {
                    $errors->add('sections.0.text', self::NO_TEXT_MESSAGE);
                } elseif (! AbstractLists::sectionsFit($sections)) {
                    $errors->add('sections', self::SECTIONS_TOO_LONG_MESSAGE);
                }
            }
        }];
    }

    /**
     * The values for `fill()`: the content fields, cleaned.
     *
     * @return array<string, mixed>
     */
    public function cleaned(): array
    {
        $data = $this->validated();

        return [
            'title' => trim($data['title']),
            'byline' => trim($data['byline']),
            'authors' => AbstractLists::names((string) ($data['author_names'] ?? '')),
            'format' => $data['format'],
            'book_page' => filled($data['book_page'] ?? null) ? (int) $data['book_page'] : null,
            'position' => (int) $data['position'],
            'sections' => AbstractLists::sections($data['sections'] ?? []),
            'keywords' => AbstractLists::keywords((string) ($data['keywords'] ?? '')),
            'references' => AbstractLists::references((string) ($data['references'] ?? '')),
        ];
    }
}
