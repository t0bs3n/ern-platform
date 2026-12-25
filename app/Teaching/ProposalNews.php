<?php

namespace App\Teaching;

use App\Mail\ProposalNews as ProposalNewsMail;
use App\Models\LectureProposal;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Throwable;

/**
 * The "News about your lecture proposal" e-mail to the speaker (R3-19): which events send one, what each kind says,
 * and the sending. Tobi decided on 8 December 2026 that these e-mails carry NO private link and renew nothing: the
 * speaker opens "My lectures" with the link they already have, or uses "Send me my link again". Nothing typed by a
 * person, no title, name, feedback or note ever gets in; the mailable takes a fixed kind and nothing else.
 *
 * A new kind (R3-22: `paper_permission`) is one more line in KINDS, and, if it belongs to an event, one more
 * rule in forStep() or forOutcome(). No second mail class.
 */
final class ProposalNews
{
    /**
     * Every kind with its fixed sentence and the status shown after it (null: no status line). The outcome texts are
     * the speaker's `OUTMSG` sentences of "My lectures", with "below" turned into "in My lectures" because the mail has
     * no "below".
     */
    public const KINDS = [
        'feedback' => ['sentence' => 'The lecture team has written feedback on your proposal.', 'status' => null],
        'selected' => ['sentence' => 'The lecture team has selected your proposal for the autumn series. We will agree a date with you.', 'status' => 'Selected'],
        'needs_changes' => ['sentence' => 'The lecture team asks you to revise the proposal. Open My lectures to see whether there is feedback, then send it again.', 'status' => ProposalStatus::OUTCOME_LABELS['needs_changes']],
        'declined' => ['sentence' => 'The proposal was not selected for this autumn. Thank you for offering it. If the team wrote feedback, you find it in My lectures.', 'status' => ProposalStatus::OUTCOME_LABELS['declined']],
        'deferred' => ['sentence' => ProposalStatus::OUTCOME_MESSAGES['deferred'], 'status' => ProposalStatus::OUTCOME_LABELS['deferred']],
        'canceled' => ['sentence' => ProposalStatus::OUTCOME_MESSAGES['canceled'], 'status' => ProposalStatus::OUTCOME_LABELS['canceled']],
        'listed' => ['sentence' => 'Your lecture is now listed in the public program of the autumn series, with your name and the title and description of your proposal. You find your date in My lectures.', 'status' => null],
        'paper_permission' => ['sentence' => 'The ERN lecture team recorded a permission you gave on paper. Check your permissions in My lectures.', 'status' => null],
    ];

    public static function isKind(string $kind): bool
    {
        return isset(self::KINDS[$kind]);
    }

    /** The kind sent when the team moves a proposal from step `$from` to `$to` (0-based), or null. Only 1 to 2 ("Selected"). */
    public static function forStep(int $from, int $to): ?string
    {
        return $from === 1 && $to === 2 ? 'selected' : null;
    }

    /** The kind sent when the team sets an outcome, or null. "Withdrawn" is the speaker's own wish: no mail. */
    public static function forOutcome(string $outcome): ?string
    {
        return in_array($outcome, ['needs_changes', 'declined', 'deferred', 'canceled'], true) ? $outcome : null;
    }

    public static function sentence(string $kind): string
    {
        return (self::KINDS[$kind] ?? throw new InvalidArgumentException('Unknown kind of news.'))['sentence'];
    }

    public static function status(string $kind): ?string
    {
        return (self::KINDS[$kind] ?? throw new InvalidArgumentException('Unknown kind of news.'))['status'];
    }

    /** The plain address of "My lectures", on the host of the configured address. No token. */
    public static function pageUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/teaching/my-lectures';
    }

    /**
     * Sends the news at once (never queued), to the bare address of the proposal. Returns false when it failed; the
     * change that caused it stands. The log line holds the proposal id, the kind and the error class: never the
     * address, never the message text of the error.
     */
    public static function send(int $proposalId, string $kind): bool
    {
        try {
            $email = LectureProposal::query()->whereKey($proposalId)->value('email');
            if (! is_string($email) || $email === '') {
                return false;
            }
            Mail::to($email)->send(new ProposalNewsMail($kind));

            return true;
        } catch (Throwable $e) {
            Log::warning('A "News about your lecture proposal" e-mail could not be sent.', ['proposal' => $proposalId, 'kind' => $kind, 'error' => $e::class]);

            return false;
        }
    }
}
