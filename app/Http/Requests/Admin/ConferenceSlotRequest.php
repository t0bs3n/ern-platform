<?php

namespace App\Http\Requests\Admin;

use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Placing a talk or an item in a session, and changing it (R4-12). The two times are typed in the conference's zone
 * and belong to the day of the session; startsAt() and endsAt() give them in UTC. A talk needs an abstract of this
 * conference that has no slot yet and a room; an item needs a title and may be in every room.
 */
class ConferenceSlotRequest extends FormRequest
{
    private ?CarbonImmutable $starts = null;

    private ?CarbonImmutable $ends = null;

    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    /** "talk" (an abstract is placed), "item" (a title and a speaker line). */
    public function mode(): string
    {
        $slot = $this->route('slot');
        if ($slot instanceof ConferenceSlot) {
            return $slot->isTalk() ? 'talk' : 'item';
        }

        return $this->routeIs('admin.conference.program.items.store') ? 'item' : 'talk';
    }

    protected function prepareForValidation(): void
    {
        // The page has two forms: errors go to the bag of the form that was sent.
        if (! $this->route('slot')) {
            $this->errorBag = $this->mode();
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $conference = $this->route('conference');
        $rules = [
            'room_id' => [$this->mode() === 'talk' ? 'required' : 'nullable', 'integer', Rule::exists('conference_rooms', 'id')->where('conference_id', $conference->id)],
            'starts' => ['required', 'string', 'date_format:H:i'],
            'ends' => ['required', 'string', 'date_format:H:i'],
        ];
        if ($this->mode() === 'item') {
            $rules['title'] = ['required', 'string', 'max:400'];
            $rules['speaker_line'] = ['nullable', 'string', 'max:300'];
        }
        if ($this->mode() === 'talk' && ! $this->route('slot')) {
            $rules['abstract_id'] = [
                'required', 'integer',
                Rule::exists('conference_abstracts', 'id')->where('conference_id', $conference->id),
                Rule::unique('conference_slots', 'conference_abstract_id'),
            ];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'abstract_id.required' => 'Choose the talk to place.',
            'abstract_id.integer' => 'Choose the talk to place.',
            'abstract_id.exists' => 'Choose the talk to place.',
            'abstract_id.unique' => 'This abstract is already in the program.',
            'room_id.required' => 'Choose the room.',
            'room_id.integer' => 'Choose the room.',
            'room_id.exists' => 'Choose the room.',
            'starts.required' => 'Enter the start time, for example 09:30.',
            'starts.date_format' => 'Enter the start time as hours and minutes, for example 09:30.',
            'ends.required' => 'Enter the end time, for example 10:30.',
            'ends.date_format' => 'Enter the end time as hours and minutes, for example 10:30.',
            'title.required' => 'Enter the title of the item.',
            'title.max' => 'The title is too long. Use at most 400 characters.',
            'speaker_line.max' => 'The speaker line is too long. Use at most 300 characters.',
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->hasAny(['starts', 'ends'])) {
                return;
            }
            /** @var ConferenceSession $session */
            $session = $this->route('session');
            $zone = $this->route('conference')->timezone;
            $day = $session->startsIn($zone)->format('Y-m-d');
            $starts = $this->local($day, $this->input('starts'), $zone);
            $ends = $this->local($day, $this->input('ends'), $zone);
            if ($starts === null) {
                $validator->errors()->add('starts', 'This time does not exist on this day because the clocks change. Choose another time.');

                return;
            }
            if ($ends === null) {
                $validator->errors()->add('ends', 'This time does not exist on this day because the clocks change. Choose another time.');

                return;
            }
            if ($ends->lessThanOrEqualTo($starts)) {
                $validator->errors()->add('ends', 'The end must be after the start, on the same day.');

                return;
            }
            $this->starts = $starts;
            $this->ends = $ends;
        }];
    }

    /** The start in UTC. Only after validation. */
    public function startsAt(): CarbonImmutable
    {
        return $this->starts;
    }

    public function endsAt(): CarbonImmutable
    {
        return $this->ends;
    }

    public function roomId(): ?int
    {
        return filled($this->input('room_id')) ? (int) $this->input('room_id') : null;
    }

    private function local(string $day, mixed $time, string $zone): ?CarbonImmutable
    {
        $wanted = $day.' '.$time;
        $local = CarbonImmutable::createFromFormat('Y-m-d H:i', $wanted, $zone);
        if ($local === false || $local->format('Y-m-d H:i') !== $wanted) {
            return null;
        }

        return $local->utc();
    }
}
