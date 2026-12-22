<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/** Adding and renaming a room of a conference (R4-11). Its errors go into the bag "room", shown at the field of the form that was sent. */
class ConferenceRoomRequest extends FormRequest
{
    protected $errorBag = 'room';

    public function authorize(): bool
    {
        return Gate::allows('manage-conference');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $conference = $this->route('conference');
        $room = $this->route('room');

        return [
            'name' => ['required', 'string', 'max:80', Rule::unique('conference_rooms', 'name')
                ->where('conference_id', $conference->id)->ignore($room?->id)],
            'position' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Enter the name of the room.',
            'name.max' => 'The name of the room is too long. Use at most 80 characters.',
            'name.unique' => 'This conference already has a room with this name.',
            'position.integer' => 'Enter a whole number from 0 to 65535 for the order.',
            'position.min' => 'Enter a whole number from 0 to 65535 for the order.',
            'position.max' => 'Enter a whole number from 0 to 65535 for the order.',
        ];
    }
}
