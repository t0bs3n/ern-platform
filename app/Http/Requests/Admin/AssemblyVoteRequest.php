<?php

namespace App\Http\Requests\Admin;

use App\Assembly\VoteTopic;
use App\Models\AssemblyVote;
use App\Support\Input;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Wording or office, topic and places of a vote (R8-12). The kind comes from the vote on an edit and from the form on a new vote.
 * The majority is never read from the form: it follows the topic. Whether the agenda names a three-quarter topic is checked
 * under the row lock by `VoteSetup`, not here.
 */
class AssemblyVoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('run-assembly');
    }

    public function kind(): string
    {
        $vote = $this->route('vote');
        if ($vote instanceof AssemblyVote) {
            return (string) $vote->kind;
        }

        return Input::text($this->input('kind'));
    }

    protected function prepareForValidation(): void
    {
        // A new vote is a question or an election, nothing else: any other kind is an address that does not exist.
        abort_unless(in_array($this->kind(), [AssemblyVote::QUESTION, AssemblyVote::ELECTION], true), 404);
        $clean = [];
        foreach (['title', 'topic', 'places'] as $field) {
            if ($this->has($field)) {
                $clean[$field] = Input::text($this->input($field));
            }
        }
        $this->merge($clean);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $title = ['required', 'string', 'max:300', 'not_regex:/[\r\n]/', LectureSeriesRequest::plainText()];

        if ($this->kind() === AssemblyVote::ELECTION) {
            return ['title' => $title, 'places' => ['required', 'integer', 'between:1,9'], 'board_part' => ['nullable', 'string', Rule::in(['whole', 'chair1', 'chair2'])]];
        }

        return ['title' => $title, 'topic' => ['required', 'string', Rule::in(VoteTopic::questionValues())]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $election = $this->kind() === AssemblyVote::ELECTION;

        return [
            'title.required' => $election ? 'Enter the office.' : 'Enter the wording.',
            'title.not_regex' => 'Use one line.',
            'title.max' => 'This is too long. Use at most 300 characters.',
            'places.required' => 'Enter the places to fill, from 1 to 9.',
            'places.integer' => 'Enter the places to fill, from 1 to 9.',
            'places.between' => 'Enter the places to fill, from 1 to 9.',
            'board_part.in' => 'Choose one of the offered answers.',
            'board_part.string' => 'Choose one of the offered answers.',
            'topic.required' => 'Choose a topic.',
            'topic.in' => 'Choose a topic from the list.',
            '*.string' => 'Use plain text.',
        ];
    }

    /** @return array<string, mixed> */
    public function values(): array
    {
        $values = ['title' => trim(Input::text($this->input('title')))];
        if ($this->kind() === AssemblyVote::ELECTION) {
            $values['places'] = (int) $this->input('places');
            $part = $this->input('board_part');
            $values['board_part'] = is_string($part) && $part !== '' ? $part : null;
        } else {
            $values['topic'] = Input::text($this->input('topic'));
        }

        return $values;
    }
}
