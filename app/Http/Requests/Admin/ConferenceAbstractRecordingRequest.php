<?php

namespace App\Http\Requests\Admin;

use App\Conference\AbstractRecording;
use App\Models\ConferenceAbstract;
use App\Teaching\Recording;
use App\Teaching\TeachingInputException;
use App\Teaching\Transcript;
use App\Teaching\WithheldTalks;
use Closure;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The recording, the transcript and the presenters' agreement of an abstract (R4-09). A form of its own: the content
 * form never reads these fields. For a withheld title no rule runs at all: the refusal comes first, and what was
 * typed never reaches the session. The link and the transcript are parsed after the rules, only when the rules passed.
 */
class ConferenceAbstractRecordingRequest extends FormRequest
{
    /** @var array<string, mixed> */
    private array $parsed = [];

    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    private function abstract(): ?ConferenceAbstract
    {
        $abstract = $this->route('abstract');

        return $abstract instanceof ConferenceAbstract ? $abstract : null;
    }

    private function withheld(): bool
    {
        return $this->abstract()?->isWithheld() === true;
    }

    private static function plainText(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                $fail(AbstractRecording::PLAIN_TEXT_MESSAGE);
            }
        };
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        if ($this->withheld()) {
            return [];
        }
        $box = ['nullable', 'string', 'in:1'];

        return [
            'recording_form' => ['nullable', 'string'],
            'recording_url' => ['nullable', 'string', 'max:2000', self::plainText()],
            'recording_minutes' => ['nullable', 'integer', 'between:1,180'],
            'recording_soon' => $box,
            'transcript' => ['nullable', 'string', 'max:'.Transcript::INPUT_MAX, self::plainText()],
            'transcript_checked' => $box,
            'recording_agreed' => $box,
            'recording_agreed_source' => ['exclude_unless:recording_agreed,1', 'required', 'string', Rule::in(array_keys(ConferenceAbstract::AGREEMENT_SOURCES))],
            // The day is counted in Berlin, where the conference team works (as for the sponsors, R4-18).
            'recording_agreed_on' => ['exclude_unless:recording_agreed,1', 'required', 'string', 'date_format:Y-m-d', 'before_or_equal:'.now('Europe/Berlin')->toDateString()],
            'recording_stamp' => ['required', 'string', 'size:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'recording_url.*' => Recording::MESSAGE,
            'recording_minutes.integer' => AbstractRecording::MINUTES_MESSAGE,
            'recording_minutes.between' => AbstractRecording::MINUTES_MESSAGE,
            'recording_soon.*' => AbstractRecording::CHOOSE_ONE,
            'transcript_checked.*' => AbstractRecording::CHOOSE_ONE,
            'recording_agreed.*' => AbstractRecording::CHOOSE_ONE,
            'transcript.string' => AbstractRecording::PLAIN_TEXT_MESSAGE,
            'transcript.max' => 'The transcript is too long: at most 150,000 characters.',
            'recording_agreed_source.*' => AbstractRecording::SOURCE_MESSAGE,
            'recording_agreed_on.required' => AbstractRecording::DATE_REQUIRED_MESSAGE,
            'recording_agreed_on.string' => AbstractRecording::DATE_INVALID_MESSAGE,
            'recording_agreed_on.date_format' => AbstractRecording::DATE_INVALID_MESSAGE,
            'recording_agreed_on.before_or_equal' => AbstractRecording::DATE_FUTURE_MESSAGE,
            'recording_stamp.*' => AbstractRecording::STALE_MESSAGE,
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $errors = $validator->errors();
            if ($this->withheld()) {
                $errors->add('recording', WithheldTalks::RECORDING_MESSAGE);

                return;
            }
            $data = $validator->getData();
            $text = fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

            if (! $errors->has('recording_url')) {
                $address = $text('recording_url');
                if ($address === null || trim($address) === '') {
                    $this->parsed['recording_provider'] = null;
                    $this->parsed['recording_id'] = null;
                } elseif (($recording = Recording::parse($address)) === null) {
                    $errors->add('recording_url', Recording::MESSAGE);
                } else {
                    $this->parsed['recording_provider'] = $recording->provider;
                    $this->parsed['recording_id'] = $recording->id;
                }
            }

            if (! $errors->has('transcript')) {
                try {
                    $this->parsed['transcript'] = Transcript::parse($text('transcript'));
                } catch (TeachingInputException $e) {
                    $errors->add('transcript', $e->getMessage());
                }
            }
        }];
    }

    /** A refusal for a withheld talk or an old page carries no input: what was typed is not kept in the session. */
    protected function failedValidation(ValidatorContract $validator): void
    {
        $errors = $validator->errors();
        if ($this->withheld() || $errors->has('recording_stamp')) {
            throw new HttpResponseException(redirect($this->getRedirectUrl())->withErrors($errors, $this->errorBag));
        }

        parent::failedValidation($validator);
    }

    protected function getRedirectUrl(): string
    {
        $abstract = $this->abstract();

        return $abstract === null
            ? url()->previous()
            : route('admin.conference.abstracts.edit', [$abstract->conference, $abstract]).'#recording';
    }

    /**
     * What the form means, cleaned: the parsed link and transcript, the minutes and the boxes (a missing box is false,
     * which is the safe direction). The source and the date are present only for a ticked agreement.
     *
     * @return array{recording_provider: ?string, recording_id: ?string, recording_minutes: ?int, recording_soon: bool, transcript: ?string, transcript_checked: bool, agreed: bool, source: ?string, agreed_on: ?string, stamp: string}
     */
    public function recordingValues(): array
    {
        $data = $this->validated();
        $box = fn (string $key): bool => ($data[$key] ?? null) === '1';
        $agreed = $box('recording_agreed');
        $transcript = $this->parsed['transcript'] ?? null;

        return [
            'recording_provider' => $this->parsed['recording_provider'] ?? null,
            'recording_id' => $this->parsed['recording_id'] ?? null,
            'recording_minutes' => filled($data['recording_minutes'] ?? null) ? (int) $data['recording_minutes'] : null,
            'recording_soon' => $box('recording_soon'),
            'transcript' => $transcript,
            'transcript_checked' => $transcript !== null && $box('transcript_checked'),
            'agreed' => $agreed,
            'source' => $agreed ? (string) $data['recording_agreed_source'] : null,
            'agreed_on' => $agreed ? (string) $data['recording_agreed_on'] : null,
            'stamp' => (string) $data['recording_stamp'],
        ];
    }
}
