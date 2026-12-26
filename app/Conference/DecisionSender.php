<?php

namespace App\Conference;

use App\Auth\Permissions;
use App\Enums\Role;
use App\Mail\SubmissionDecided;
use App\Members\MailingSender;
use App\Members\SmtpAnswer;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SystemValue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * The one place that sends a decision to its author (R5-11): the button "Send to the author" (`send`), "Send all saved
 * decisions" (`markAll`, which only marks) and the every-minute job `ern:send-decisions` (`run`). The e-mail and the preview in
 * the decision form come from the same `mailFor()`, so they cannot differ.
 *
 * Every sending is two transactions, each in the order of FinalDecision: the submission row is locked first and the decision is
 * read and checked. The first one takes the decision out of the queue and lists it as "not confirmed". The second one checks
 * everything again, makes a new private link, sets the status and `sent_at`, writes the `content_log` line and, last, sends the
 * e-mail to the stored address, at once, never queued. If the e-mail surely did not go out, the second one is rolled back and the
 * decision is put back as it was: the old link still works and nothing says "sent". The token lives only in a local variable:
 * never in the session, a flash, a log, an answer or a job.
 *
 * So no author gets a decision twice, unless a person asks for it who has read that the first e-mail may have arrived (R1-90). Whatever happens after the e-mail (no answer, a lost
 * database, a killed process, another run at the same moment), the decision is out of the queue already and stands on the card.
 */
final class DecisionSender
{
    public const ALREADY_SENT = 'This decision was sent already.';

    public const NOTHING_TO_SEND = 'There is no saved decision to send.';

    public const DATE_PASSED = 'Set a date for revised abstracts of today or later in the conference first.';

    /** After this many failed runs the request is emptied and the row is listed ("Could not be sent"). */
    public const MAX_FAILURES = 3;

    /** After two e-mails in a row that the mail server did not confirm, so many minutes lie between two tries (R1-86). */
    public const UNCONFIRMED_WAIT_MINUTES = 60;

    /** The most references the card lists. */
    public const LISTED_MAX = 20;

    private const STATUS = [
        SubmissionDecision::ACCEPT => Submission::ACCEPTED,
        SubmissionDecision::REVISE => Submission::REVISING,
        SubmissionDecision::REJECT => Submission::REJECTED,
    ];

    public const BUSY = 'This decision is being sent at this moment. Please open the page again.';

    /** The mail server has the e-mail of this sending, or may have it: the decision then stays out of the queue (R1-90). */
    private bool $handedOver = false;

    /** @var array{number: int, at: mixed, by: ?int, failures: int}|null what the decision held before this sending took it out of the queue */
    private ?array $taken = null;

    public function __construct(private readonly FinalDecision $decisions) {}

    /** The e-mail of a decision, for the sending and for the preview (the link is null in the preview). */
    public static function mailFor(Conference $conference, Submission $submission, SubmissionDecision $decision, ?string $link): SubmissionDecided
    {
        $due = null;
        if ($decision->result === SubmissionDecision::REVISE) {
            // The date stored at sending, until then the conference's date of today.
            $due = ($decision->revisions_due_on ?? $conference->revisions_due_on)?->format('j F Y');
        }

        return new SubmissionDecided(
            (string) $conference->name,
            (string) $submission->reference,
            SubmissionDecision::AUTHOR_WORDS[$decision->result] ?? '',
            $due,
            filled($decision->feedback),
            $link,
        );
    }

    /** Whether the date for revised abstracts is missing or has passed in the conference's zone (today is still allowed). */
    public static function dateMissing(Conference $conference): bool
    {
        $due = $conference->revisions_due_on;

        return $due === null || $due->format('Y-m-d') < CarbonImmutable::now($conference->timezone)->format('Y-m-d');
    }

    /**
     * "Send to the author": the decision of the current round, now. `$seen` is the id of the decision the page showed: another
     * one is not sent, because nobody has read its preview (R5-42). `$knows` is the number of the sending that may have arrived
     * already, as the page showed it with its warning: without it such a decision is not sent again (R1-90). Returns `sent` or `already` (a double click, another tab).
     *
     * @return 'sent'|'already'
     *
     * @throws FinalDecisionException a refusal with its sentence (or the status to answer with)
     * @throws DecisionSendFailed the e-mail could not be sent, or nobody knows (then it is listed and the job leaves it alone)
     */
    public function send(Submission $submission, User $by, int $seen, int $knows = 0): string
    {
        $this->begin();
        $free = DB::transaction(function () use ($submission, $by, $seen, $knows): bool {
            $ready = $this->ready($submission, $by, $seen);
            if ($ready !== null) {
                if ($ready[1]->mayHaveArrived() && (int) $ready[1]->send_failures !== $knows) {
                    throw new FinalDecisionException(FinalDecision::MAY_HAVE_ARRIVED);
                }
                $this->take($ready[1]);
            }

            return $ready !== null;
        });
        if (! $free) {
            return 'already';
        }

        try {
            $done = DB::transaction(function () use ($submission, $by, $seen): string {
                $ready = $this->ready($submission, $by, $seen);
                if ($ready === null) {
                    return 'already';
                }
                [$locked, $row, $conference, $person] = $ready;
                if (! $this->isOurs($row)) {
                    throw new FinalDecisionException(self::BUSY);
                }
                $this->deliver($locked, $row, $conference, $person->id);

                return 'sent';
            });
        } catch (Throwable $e) {
            if (! $this->handedOver) {
                // Without a database it stays listed: a person sees it.
                rescue(fn () => $this->putBack($seen, (int) $submission->id, 0), report: false);

                throw $e;
            }
            if (! $this->wasSaved($seen)) {
                throw new DecisionSendFailed(true);
            }
            $done = 'sent';
        }
        if ($done === 'sent') {
            self::confirmed();
        }

        return $done;
    }

    /**
     * The checks of "Send to the author", with the submission locked. Null when the decision was sent already.
     *
     * @return array{Submission, SubmissionDecision, Conference, User}|null
     *
     * @throws FinalDecisionException
     */
    private function ready(Submission $submission, User $by, int $seen): ?array
    {
        [$locked, $person] = $this->decisions->lock($submission, $by);
        $round = FinalDecision::currentRound($locked);
        $row = $round === null ? null : $locked->decisions()->where('round', $round)->first();
        if ($row === null) {
            // Nothing is left to decide because the decision was sent (a double click, another tab): a status line, not an error.
            if ($round === null && $locked->decisions()->whereNotNull('sent_at')->exists()) {
                return null;
            }
            throw new FinalDecisionException(self::NOTHING_TO_SEND);
        }
        if ($row->sent_at !== null) {
            return null;
        }
        if ((int) $row->id !== $seen) {
            throw new FinalDecisionException(FinalDecision::CHANGED);
        }
        $conference = $locked->conference()->firstOrFail();
        if ($row->result === SubmissionDecision::REVISE && self::dateMissing($conference)) {
            throw new FinalDecisionException(self::DATE_PASSED);
        }

        return [$locked, $row, $conference, $person];
    }

    /**
     * "Send all saved decisions", the marking: every saved, unsent decision of the conference that this person may decide gets
     * `send_requested_at` and `send_requested_by`; a waiting row keeps its time, a listed one is marked again, unless its e-mail
     * may have arrived already. The person's own
     * submission and, for a holder of the final editor role, a submission with a declared conflict are never touched. Returns how
     * many rows were newly marked.
     *
     * @throws FinalDecisionException
     */
    public function markAll(Conference $conference, User $by): int
    {
        return DB::transaction(function () use ($conference, $by): int {
            $person = User::query()->with('roles')->find($by->id);
            if ($person === null || ! $person->hasRole(...Permissions::GATES['decide-submissions'])) {
                throw new FinalDecisionException('', 403);
            }

            // The submissions first, in id order, then the decisions again: the order of every other writer.
            $ids = self::eligible($conference, $person)->pluck('submissions.id')->unique()->sort()->values()->all();
            if ($ids === []) {
                return 0;
            }
            Submission::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');

            // The conditions stand in the update again: after the wait for the lock MySQL still reads what was true before it.
            $rows = self::surelyNotSent(self::eligible($conference, $person))->whereIn('submissions.id', $ids)->whereNull('submission_decisions.send_requested_at')
                ->pluck('submission_decisions.id')->all();
            if ($rows === []) {
                return 0;
            }

            return SubmissionDecision::query()->whereIn('id', $rows)->whereNull('sent_at')->whereNull('send_requested_at')
                ->where('send_failures', '<', SubmissionDecision::MAY_HAVE_ARRIVED)->update([
                    'send_requested_at' => now(), 'send_requested_by' => $person->id, 'send_failures' => 0,
                ]);
        });
    }

    /**
     * After a restore (R5-19): takes every waiting decision out of the sending. The backup holds the marks of the night, so
     * after a restore a decision could go out that was changed or already sent since. A row with `sent_at` is never touched
     * (the card's "sent of" count uses its mark), and a listed row (no request) stays as it is. One update, no model events.
     * Returns how many rows were unmarked.
     */
    public static function unmarkAfterRestore(): int
    {
        self::confirmed();

        return SubmissionDecision::query()->whereNotNull('send_requested_at')->whereNull('sent_at')->toBase()->update([
            'send_requested_at' => null, 'send_requested_by' => null, 'send_failures' => 0, 'updated_at' => now(),
        ]);
    }

    /** Decisions that are saved and not sent, of all conferences (R5-19: the number the restore prints). */
    public static function unsentCount(): int
    {
        return SubmissionDecision::query()->whereNull('sent_at')->count();
    }

    /**
     * One run of the every-minute job: the oldest waiting rows of all conferences, each sent in its own transaction. A failed e-mail
     * stops the run (a broken mail server is not asked twenty times). When the mail server leaves two in a row unconfirmed, only one
     * more goes out an hour, until one is confirmed: each of those authors gets an e-mail whose link does not work (R1-86). "Send to the author" never waits: a person sees each answer.
     *
     * @return array{sent: int, listed: int, skipped: int, failed: bool, waiting: bool}
     */
    public function run(): array
    {
        $result = ['sent' => 0, 'listed' => 0, 'skipped' => 0, 'failed' => false, 'waiting' => false];
        if (! MailingSender::enabled()) {
            return $result;
        }
        if (self::isPaused()) {
            return ['waiting' => true] + $result;
        }

        $batch = max(1, min(20, (int) config('ern.decisions.batch', 20)));
        $pauseMs = max(200, (int) config('ern.decisions.pause_ms', 1000));
        $budget = max(1, (int) config('ern.decisions.max_seconds', 30));
        $began = now()->getTimestamp();

        $waiting = SubmissionDecision::query()->whereNotNull('send_requested_at')->whereNull('sent_at')
            ->orderBy('send_requested_at')->orderBy('id')->limit($batch)->get(['id', 'submission_id']);

        foreach ($waiting->values() as $i => $row) {
            if ($i > 0 && now()->getTimestamp() - $began >= $budget) {
                break;
            }
            $this->begin();
            try {
                $outcome = $this->runOne((int) $row->id, (int) $row->submission_id);
            } catch (Throwable $e) {
                // Not only the mail server: a bug or a database error too. What surely did not go out counts a failure, so one bad row is
                // listed after three runs instead of stalling the sending for ever.
                if (! $this->handedOver) {
                    rescue(fn () => $this->putBack((int) $row->id, (int) $row->submission_id, 1), report: false);
                } elseif (! $this->wasSaved((int) $row->id)) {
                    rescue(fn () => self::unconfirmed(), report: false);
                }
                // The class and the decision id only (`deliver` has logged its own).
                if (! $e instanceof DecisionSendFailed) {
                    rescue(fn () => Log::warning('A decision could not be sent.', ['decision' => $row->id, 'error' => $e::class]), report: false);
                }
                $result['failed'] = true;

                break;
            }

            if ($outcome === 'sent') {
                $result['sent']++;
                self::confirmed();
                if ($i < $waiting->count() - 1) {
                    Sleep::for($pauseMs)->milliseconds();
                }
            } elseif ($outcome === 'listed') {
                $result['listed']++;
            } else {
                $result['skipped']++;
            }
        }

        return $result;
    }

    /** Whether the sending waits because the mail server confirms nothing. */
    public static function isPaused(): bool
    {
        return SystemValue::time(SystemValue::DECISIONS_WAIT_UNTIL)?->isFuture() ?? false;
    }

    private static function unconfirmed(): void
    {
        // One of last month says nothing about the mail server of today.
        if (SystemValue::time(SystemValue::DECISIONS_UNCONFIRMED_AT)?->isAfter(now()->subDay())) {
            SystemValue::put(SystemValue::DECISIONS_WAIT_UNTIL, CarbonImmutable::now('UTC')->addMinutes(self::UNCONFIRMED_WAIT_MINUTES)->toIso8601String());
        }
        SystemValue::put(SystemValue::DECISIONS_UNCONFIRMED_AT, CarbonImmutable::now('UTC')->toIso8601String());
    }

    private static function confirmed(): void
    {
        SystemValue::forget(SystemValue::DECISIONS_UNCONFIRMED_AT, SystemValue::DECISIONS_WAIT_UNTIL);
    }

    /** @return 'sent'|'listed'|'skipped' */
    private function runOne(int $decisionId, int $submissionId): string
    {
        $first = DB::transaction(function () use ($decisionId, $submissionId): ?string {
            $waiting = $this->waiting($decisionId, $submissionId);
            if (is_string($waiting)) {
                return $waiting;
            }
            $this->take($waiting[1]);

            return null;
        });

        return $first ?? DB::transaction(function () use ($decisionId, $submissionId): string {
            $waiting = $this->waiting($decisionId, $submissionId);
            if (is_string($waiting)) {
                return $waiting;
            }
            [$locked, $row, $conference] = $waiting;
            $this->deliver($locked, $row, $conference, $this->taken['by'] ?? null);

            return 'sent';
        });
    }

    /**
     * The checks of the job, with the submission locked: the decision, or why it is not sent.
     *
     * @return array{Submission, SubmissionDecision, Conference}|'listed'|'skipped'
     */
    private function waiting(int $decisionId, int $submissionId): array|string
    {
        $locked = Submission::query()->whereKey($submissionId)->lockForUpdate()->first();
        if ($locked === null || $locked->isDraft()) {
            return 'skipped';
        }
        $row = SubmissionDecision::query()->whereKey($decisionId)->where('submission_id', $submissionId)->first();
        if ($row === null || $row->sent_at !== null || ($this->taken === null ? $row->send_requested_at === null : ! $this->isOurs($row))) {
            return 'skipped';
        }
        // Changed or answered since the press: the mark goes, nothing is sent with old content.
        if ((int) $row->round !== FinalDecision::currentRound($locked)) {
            $this->unmark($row, 0);

            return 'skipped';
        }
        // The person who pressed "Send all" is checked again: a role lost, a membership ended, their own submission or a
        // declared conflict (for a holder of the final editor role) since the press means nothing is sent for them.
        $by = $this->taken === null ? $row->send_requested_by : $this->taken['by'];
        $presser = $by === null ? null : User::query()->with('roles')->find($by);
        $conference = $locked->conference()->firstOrFail();
        if ($presser === null || ! $presser->hasRole(...Permissions::GATES['decide-submissions'])
            || SubmissionConflicts::isHidden($presser, $locked)
            || ($locked->editor_conflict && $presser->hasRole(Role::FinalEditor))
            || ($row->result === SubmissionDecision::REVISE && self::dateMissing($conference))) {
            $this->unmark($row, self::MAX_FAILURES);

            return 'listed';
        }

        return [$locked, $row, $conference];
    }

    private function begin(): void
    {
        $this->handedOver = false;
        $this->taken = null;
    }

    /** Out of the queue and on the card, before the e-mail. Each sending gets its own number, so that two of them never take each other's place. */
    private function take(SubmissionDecision $row): void
    {
        $failures = (int) $row->send_failures;
        $number = $failures < SubmissionDecision::MAY_HAVE_ARRIVED || $failures >= 250 ? SubmissionDecision::MAY_HAVE_ARRIVED : $failures + 1;
        $this->taken = ['number' => $number, 'at' => $row->send_requested_at, 'by' => $row->send_requested_by, 'failures' => $failures];
        $this->unmark($row, $number);
    }

    /**
     * Without the decisions that may have arrived already: only a person who read that sends such a one again, from its own page.
     *
     * @param  Builder<SubmissionDecision>  $rows
     * @return Builder<SubmissionDecision>
     */
    private static function surelyNotSent(Builder $rows): Builder
    {
        return $rows->where('submission_decisions.send_failures', '<', SubmissionDecision::MAY_HAVE_ARRIVED);
    }

    private function isOurs(SubmissionDecision $row): bool
    {
        return $this->taken !== null && $row->send_requested_at === null && (int) $row->send_failures === $this->taken['number'];
    }

    /** The e-mail surely did not go out: the decision is again what it was, with `$more` failures. The third failure leaves it listed. */
    private function putBack(int $decisionId, int $submissionId, int $more): void
    {
        DB::transaction(function () use ($decisionId, $submissionId, $more): void {
            if (Submission::query()->whereKey($submissionId)->lockForUpdate()->first() === null) {
                return;
            }
            $row = SubmissionDecision::query()->whereKey($decisionId)->where('submission_id', $submissionId)->first();
            if ($row === null || $row->sent_at !== null || ($this->taken === null ? $row->send_requested_at === null : ! $this->isOurs($row))) {
                return;
            }
            $before = $this->taken ?? ['at' => $row->send_requested_at, 'by' => $row->send_requested_by, 'failures' => (int) $row->send_failures];
            $failures = $before['failures'] + $more;
            if ($more > 0 && $failures >= self::MAX_FAILURES) {
                $this->unmark($row, $failures);

                return;
            }
            $row->forceFill(['send_requested_at' => $before['at'], 'send_requested_by' => $before['by'], 'send_failures' => $failures])->save();
        });
    }

    /** The database saved everything and only its answer was lost. */
    private function wasSaved(int $decisionId): bool
    {
        return (bool) rescue(fn () => SubmissionDecision::query()->whereKey($decisionId)->whereNotNull('sent_at')->exists(), false, false);
    }

    private function unmark(SubmissionDecision $row, int $failures): void
    {
        $row->forceFill(['send_requested_at' => null, 'send_requested_by' => null, 'send_failures' => $failures])->save();
    }

    /**
     * Steps 4 and 5 of a sending, inside the caller's transaction with the submission locked: the new link, the status, the row, the
     * log line, and last the e-mail.
     *
     * @throws DecisionSendFailed
     */
    private function deliver(Submission $locked, SubmissionDecision $row, Conference $conference, ?int $actor): void
    {
        $revise = $row->result === SubmissionDecision::REVISE;
        $locked->forceFill(['status' => self::STATUS[$row->result]]);
        $token = SubmissionLink::issue($locked);
        $row->forceFill([
            'sent_at' => now(),
            // The card counts "sent of" with them.
            'send_requested_at' => $this->taken['at'] ?? null,
            'send_requested_by' => $this->taken['by'] ?? null,
            'revisions_due_on' => $revise ? $conference->revisions_due_on?->format('Y-m-d') : null,
            'send_failures' => 0,
        ])->save();
        ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::SENT, $actor, $locked->id);

        try {
            // The bare address, no name, no Cc, no Bcc; sent at once, never queued, so the link is never stored.
            Mail::to((string) $locked->email)->send(self::mailFor($conference, $locked, $row, SubmissionLink::url($token)));
            $this->handedOver = true;
        } catch (Throwable $e) {
            $this->handedOver = SmtpAnswer::handedOver($e);
            // The class only: the message of a mail server can hold the address.
            rescue(fn () => Log::warning('A decision could not be sent.', ['decision' => $row->id, 'error' => $e::class]), report: false);

            throw new DecisionSendFailed($this->handedOver);
        }
    }

    /**
     * The decisions this person may send in this conference now: unsent, of the submission's current round, and never the
     * person's own submission or, for a holder of the final editor role, a submission with a declared conflict. Joined to
     * `submissions`, so the columns are named with their table. Never `select()` here: `pluck()` keeps an existing select list
     * and would return the wrong column. The callers only count, pluck and take a minimum.
     *
     * @return Builder<SubmissionDecision>
     */
    public static function eligible(Conference $conference, User $person): Builder
    {
        return self::eligibleIn([$conference->id], $person);
    }

    /**
     * @param  list<int>  $conferenceIds
     * @return Builder<SubmissionDecision>
     */
    public static function eligibleIn(array $conferenceIds, User $person): Builder
    {
        return self::scopedIn($conferenceIds, $person)->whereNull('submission_decisions.sent_at')
            ->where(function (Builder $round): void {
                $round->where(fn (Builder $a) => $a->where('submission_decisions.round', 1)->where('submissions.status', Submission::SUBMITTED))
                    ->orWhere(fn (Builder $a) => $a->where('submission_decisions.round', 2)->where('submissions.status', Submission::REVISED));
            });
    }

    /**
     * Every decision row of the conference that this person may know about (own submission and, for the final editor role,
     * conflicts left out), sent or not.
     *
     * @return Builder<SubmissionDecision>
     */
    public static function scoped(Conference $conference, User $person): Builder
    {
        return self::scopedIn([$conference->id], $person);
    }

    /**
     * The same rule for several conferences at once (the overview lines of R5-17).
     *
     * @param  list<int>  $conferenceIds
     * @return Builder<SubmissionDecision>
     */
    public static function scopedIn(array $conferenceIds, User $person): Builder
    {
        $rows = SubmissionDecision::query()
            ->join('submissions', 'submissions.id', '=', 'submission_decisions.submission_id')
            ->whereIn('submissions.conference_id', $conferenceIds)
            ->where('submissions.status', '!=', Submission::DRAFT)
            ->whereNotIn('submissions.id', SubmissionConflicts::hiddenFrom($person)->select('id'));
        if ($person->hasRole(Role::FinalEditor)) {
            $rows->where('submissions.editor_conflict', false);
        }

        return $rows;
    }

    /**
     * The numbers of the card "Send decisions" and of the confirmation page, for one person: aggregate queries only.
     *
     * @return array{saved: int, datePassed: int, waiting: int, sentOf: int, markedOf: int, listed: list<string>, listedMore: int, unclear: list<string>, unclearMore: int, paused: bool}
     */
    public static function counts(Conference $conference, User $person): array
    {
        $saved = self::surelyNotSent(self::eligible($conference, $person))->whereNull('submission_decisions.send_requested_at');
        $datePassed = self::dateMissing($conference)
            ? (clone $saved)->where('submission_decisions.result', SubmissionDecision::REVISE)->count()
            : 0;

        $waitingRows = self::eligible($conference, $person)->whereNotNull('submission_decisions.send_requested_at');
        $waiting = (clone $waitingRows)->count();
        $markedOf = 0;
        $sentOf = 0;
        if ($waiting > 0) {
            $oldest = (clone $waitingRows)->min('submission_decisions.send_requested_at');
            $marked = self::scoped($conference, $person)->where('submission_decisions.send_requested_at', '>=', $oldest);
            $markedOf = (clone $marked)->count();
            $sentOf = (clone $marked)->whereNotNull('submission_decisions.sent_at')->count();
        }

        $names = function (Builder $rows): array {
            $count = (clone $rows)->count();
            $names = $count === 0 ? [] : (clone $rows)->orderBy('submissions.reference')->limit(self::LISTED_MAX)->pluck('submissions.reference')
                ->map(fn ($reference) => (string) $reference)->all();

            return [$names, max(0, $count - count($names))];
        };
        [$listed, $listedMore] = $names((clone $saved)->where('submission_decisions.send_failures', '>=', self::MAX_FAILURES));
        [$unclear, $unclearMore] = $names(self::eligible($conference, $person)->whereNull('submission_decisions.send_requested_at')
            ->where('submission_decisions.send_failures', '>=', SubmissionDecision::MAY_HAVE_ARRIVED));

        return [
            'saved' => (clone $saved)->count(), 'datePassed' => $datePassed, 'waiting' => $waiting,
            'sentOf' => $sentOf, 'markedOf' => $markedOf, 'listed' => $listed, 'listedMore' => $listedMore,
            'unclear' => $unclear, 'unclearMore' => $unclearMore,
            'paused' => $waiting > 0 && self::isPaused(),
        ];
    }
}
