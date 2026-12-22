<?php

namespace Tests\Support;

use App\Models\Submission;
use App\Models\SubmissionDecision;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;

/**
 * R5-11: what the tests of sending share. An invented conference with a submission, the final editor and an admin (MakesDecisions),
 * a real mailer with a scripted transport (no network; it keeps every e-mail and can be told to fail), the time pinned to
 * 1 December 2028 and the pauses faked. Invented addresses only.
 */
trait SendsDecisions
{
    use MakesDecisions;

    protected ScriptedTransport $transport;

    protected function setUpSending(): void
    {
        $this->setUpDecisions(false);
        Sleep::fake(syncWithCarbon: true);
        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn () => $this->transport);
        config([
            'mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'scripted'],
            'mail.from.address' => 'board@example.test', 'mail.from.name' => 'ERN',
            'ern.decisions' => ['batch' => 20, 'pause_ms' => 1000, 'max_seconds' => 30],
        ]);
        Mail::purge('smtp');
    }

    /** A saved, unsent decision for the submission (the editor saved it). @param  array<string, mixed>  $attributes */
    protected function saved(string $result = 'accept', ?Submission $submission = null, array $attributes = []): SubmissionDecision
    {
        return SubmissionDecision::factory()->result($result)->create($attributes + [
            'submission_id' => ($submission ?? $this->submission)->id, 'decided_by' => $this->editor->id,
            'feedback' => $attributes['feedback'] ?? 'Feedback with Quokka words.',
        ]);
    }

    /** Another submitted submission of the conference with its own author address. */
    protected function another(string $email = 'second.author@example.org'): Submission
    {
        return Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => $email]);
    }

    /** What the page posts with it: the id of the decision it shows (R5-42). @return array{decision: int|null} */
    protected function seen(?Submission $submission = null): array
    {
        return ['decision' => SubmissionDecision::query()->where('submission_id', ($submission ?? $this->submission)->id)->latest('id')->value('id')];
    }

    protected function sendUrl(?Submission $submission = null): string
    {
        return $this->base($submission).'/decision/send';
    }

    protected function sendAllUrl(string $slug = 'ernc28'): string
    {
        return '/admin/conference/'.$slug.'/submissions/send-all';
    }

    /** The private link in the text of the e-mail at this position of the transport, or null. */
    protected function linkOf(int $position = 0): ?string
    {
        $text = $this->transport->messages[$position]['text'] ?? '';

        return preg_match('~https?://\S+/submissions/[A-Za-z0-9]{48}~', $text, $found) === 1 ? $found[0] : null;
    }

    protected function tokenOf(int $position = 0): ?string
    {
        $link = $this->linkOf($position);

        return $link === null ? null : substr($link, -48);
    }
}
