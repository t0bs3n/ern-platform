<?php

namespace App\Http\Requests\Admin;

use App\Calendar\CalendarEntry;
use App\Models\Assembly;
use App\Models\SeriesLecture;
use App\Support\Input;
use App\Teaching\Lines;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeZone;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Prepare or save a General Assembly (R8-07). The date and the time are entered in the assembly's zone and
 * stored in UTC. Once the invitation went out, only the title and the board's words are validated here;
 * the controller refuses the locked inputs under a row lock.
 */
class AssemblyRequest extends FormRequest
{
    private const TEXT_FIELDS = ['title', 'date', 'time', 'timezone', 'format', 'place', 'video_link', 'agenda', 'board_message'];

    private ?CarbonImmutable $startsAt = null;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('run-assembly');
    }

    public function assembly(): ?Assembly
    {
        $assembly = $this->route('assembly');

        return $assembly instanceof Assembly ? $assembly : null;
    }

    /** True when the form of a draft is meant (a new assembly or a draft). */
    private function isFullForm(): bool
    {
        return $this->assembly() === null || $this->assembly()->isDraft();
    }

    /** A list sent where one value belongs (a forged form) becomes an empty text, never an error page. */
    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (self::TEXT_FIELDS as $field) {
            if ($this->has($field)) {
                $clean[$field] = Input::text($this->input($field));
            }
        }
        $this->merge($clean);
    }

    private function usesPlace(): bool
    {
        return in_array($this->input('format'), [Assembly::IN_PERSON, Assembly::HYBRID], true);
    }

    private function usesLink(): bool
    {
        return in_array($this->input('format'), [Assembly::HYBRID, Assembly::ONLINE], true);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $plain = LectureSeriesRequest::plainText();
        $title = ['required', 'string', 'max:150', 'not_regex:/[\r\n]/', $plain];
        $board = ['nullable', 'string', 'max:3000', $plain];

        if (! $this->isFullForm()) {
            return ['title' => $title, 'board_message' => $board];
        }

        return [
            'title' => $title,
            'date' => ['required', 'string', 'date_format:Y-m-d'],
            'time' => ['required', 'string', 'date_format:H:i'],
            'timezone' => ['required', 'string', Rule::in(DateTimeZone::listIdentifiers())],
            'format' => ['required', 'string', Rule::in(array_keys(Assembly::FORMATS))],
            'place' => $this->usesPlace() ? ['required', 'string', 'max:300', 'not_regex:/[\r\n]/', $plain] : ['nullable'],
            'video_link' => $this->usesLink()
                ? ['required', 'string', 'max:500', 'regex:/^https:\/\/[^\s\x00-\x1F\x7F\\\\]+$/D']
                : ['nullable'],
            'agenda' => ['required', 'string', $plain, function (string $attribute, mixed $value, Closure $fail): void {
                $lines = Lines::split(is_string($value) ? $value : null);
                if (count($lines) > Assembly::MAX_AGENDA_ITEMS) {
                    $fail('The agenda can have at most '.Assembly::MAX_AGENDA_ITEMS.' items.');
                } else {
                    foreach ($lines as $line) {
                        if (mb_strlen($line) > Assembly::MAX_AGENDA_LENGTH) {
                            $fail('Each agenda item can have at most '.Assembly::MAX_AGENDA_LENGTH.' characters.');
                            break;
                        }
                    }
                }
            }],
            'board_message' => $board,
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'title.required' => 'Enter a title.',
            'title.not_regex' => 'Use one line.',
            'date.required' => 'Enter the date.',
            'date.date_format' => 'Enter a valid date.',
            'time.required' => 'Enter the time as hours and minutes, for example 18:00.',
            'time.date_format' => 'Enter the time as hours and minutes, for example 18:00.',
            'timezone.required' => 'Choose a time zone from the list.',
            'timezone.in' => 'Choose a time zone from the list.',
            'format.required' => 'Choose the format.',
            'format.in' => 'Choose the format.',
            'place.required' => 'Enter the place. In-person and hybrid assemblies need one.',
            'place.not_regex' => 'Use one line.',
            'video_link.required' => 'Enter the video link. Hybrid and online assemblies need one.',
            'video_link.regex' => 'Enter a video link starting with https://.',
            'agenda.required' => 'Enter at least one agenda item.',
            '*.max' => 'This is too long.',
            '*.string' => 'Use plain text.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->isFullForm()) {
                return;
            }
            if (! $validator->errors()->has('agenda') && Lines::split(Input::text($this->input('agenda'))) === []) {
                $validator->errors()->add('agenda', 'Enter at least one agenda item.');
            }
            if ($validator->errors()->hasAny(['date', 'time', 'timezone'])) {
                return;
            }
            $zone = Input::text($this->input('timezone'));
            $this->startsAt = SeriesLecture::utcFrom(Input::text($this->input('date')), Input::text($this->input('time')), $zone);
            if ($this->startsAt === null) {
                $validator->errors()->add('time', 'This time does not exist in '.CalendarEntry::zoneName($zone).': the clocks change that night.');
            } elseif ($this->happensTwice(Input::text($this->input('date')), Input::text($this->input('time')), $zone)) {
                $validator->errors()->add('time', 'This time happens twice in '.CalendarEntry::zoneName($zone).': the clocks change that night.');
            } elseif ($this->startsAt->lessThanOrEqualTo(CarbonImmutable::now('UTC'))) {
                $validator->errors()->add('date', 'Choose a date in the future.');
            }
        });
    }

    /** True when the clocks go back and this local time is shown twice (the hour that repeats). */
    private function happensTwice(string $date, string $time, string $zone): bool
    {
        $local = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time, 'UTC')->getTimestamp();
        $transitions = (new DateTimeZone($zone))->getTransitions($local - 2 * 86400, $local + 2 * 86400);
        for ($i = 1; $i < count($transitions); $i++) {
            $before = $transitions[$i - 1]['offset'];
            $after = $transitions[$i]['offset'];
            // The local clock repeats [ts + after, ts + before) when the offset gets smaller.
            if ($after < $before && $local >= $transitions[$i]['ts'] + $after && $local < $transitions[$i]['ts'] + $before) {
                return true;
            }
        }

        return false;
    }

    /** The values of a draft (everything the form holds). @return array<string, mixed> */
    public function draftValues(): array
    {
        $data = $this->validated();
        $format = $data['format'];
        $lines = Lines::join(Lines::split($data['agenda']));

        return [
            'title' => $data['title'],
            'format' => $format,
            'starts_at' => $this->startsAt,
            'timezone' => $data['timezone'],
            // The field the format does not use is emptied, so an old link cannot end up in an in-person invitation.
            'place' => $this->usesPlace() ? $data['place'] : null,
            'video_link' => $this->usesLink() ? $data['video_link'] : null,
            'agenda' => $lines,
            'names_statutes' => $this->boxTicked('names_statutes'),
            'names_dissolution' => $this->boxTicked('names_dissolution'),
            'names_merger' => $this->boxTicked('names_merger'),
            'names_legal_form' => $this->boxTicked('names_legal_form'),
            'board_message' => $this->boardMessage($data),
        ];
    }

    /** The values that stay changeable after the invitation. @return array<string, mixed> */
    public function openValues(): array
    {
        $data = $this->validated();

        return ['title' => $data['title'], 'board_message' => $this->boardMessage($data)];
    }

    /** True when the post carries a field that is fixed after the invitation. */
    public function carriesLockedInput(): bool
    {
        foreach (Assembly::LOCKED_INPUTS as $input) {
            if ($this->has($input)) {
                return true;
            }
        }

        return false;
    }

    private function boxTicked(string $name): bool
    {
        return Input::text($this->input($name)) === '1';
    }

    /** @param  array<string, mixed>  $data */
    private function boardMessage(array $data): ?string
    {
        $text = trim((string) ($data['board_message'] ?? ''));

        return $text === '' ? null : $text;
    }
}
