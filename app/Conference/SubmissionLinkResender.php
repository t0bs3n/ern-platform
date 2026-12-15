<?php

namespace App\Conference;

use App\Mail\SubmissionLinks;
use App\Models\Conference;
use App\Models\Submission;
use App\Support\LimitKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * "Send me my link again" for submissions (R5-06), a copy of App\Teaching\ProposalLinkResender: the work that runs after the
 * answer (deferred), so that the answer takes as long for a known address as for an unknown one. Every submission and draft
 * with the address gets a new private link, and one e-mail lists them. The renewal and the sending are one transaction: the old
 * links stop only if the e-mail went out. The e-mail is sent here and never queued. Nothing is logged except two fixed warnings
 * that hold no data.
 *
 * Locks: the submission rows by primary key in id order (never `where email ... lockForUpdate`, which would take gap locks on
 * the address index and hold up other authors' drafts while the e-mail is sent). Every other writer locks one submission row,
 * and SubmissionDraft::submit() takes its conference row before that, so no cycle can form.
 */
final class SubmissionLinkResender
{
    /** At most this many link e-mails a day across the site. Only e-mails really sent count. */
    public const PER_SITE_PER_DAY = 50;

    public static function siteKey(): string
    {
        return LimitKey::for('submission-resend-site');
    }

    /** @param  string  $email  Trimmed and lower case. */
    public static function send(#[\SensitiveParameter] string $email): void
    {
        try {
            if (RateLimiter::tooManyAttempts(self::siteKey(), self::PER_SITE_PER_DAY)) {
                Log::warning('The daily limit of link e-mails for submissions was reached.');

                return;
            }

            // Without a lock: only to find the ids. The address is checked again under the lock.
            $ids = Submission::query()->where('email', $email)->orderBy('id')->pluck('id');
            if ($ids->isEmpty()) {
                return;
            }

            $sent = DB::transaction(function () use ($email, $ids): bool {
                $rows = Submission::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()
                    ->filter(fn (Submission $row) => $row->email === $email)->values();
                if ($rows->isEmpty()) {
                    return false;
                }

                $names = Conference::query()->whereIn('id', $rows->pluck('conference_id')->unique())->pluck('name', 'id');

                $items = [];
                foreach ($rows as $row) {
                    $items[] = [
                        'created' => $row->created_at,
                        'id' => $row->id,
                        'link' => [
                            'conference' => (string) ($names[$row->conference_id] ?? ''),
                            'reference' => $row->reference !== null ? (string) $row->reference : null,
                            'url' => SubmissionLink::url(SubmissionLink::issue($row)),
                        ],
                    ];
                }
                usort($items, fn (array $a, array $b) => [$b['created'], $b['id']] <=> [$a['created'], $a['id']]);

                Mail::to($email)->send(new SubmissionLinks(array_column($items, 'link')));

                return true;
            });

            if ($sent) {
                RateLimiter::hit(self::siteKey(), 86400);
            }
        } catch (Throwable $e) {
            // No address, no id, no token and no message text: an SMTP message can hold the address.
            Log::warning('A "Send me my link again" e-mail for a submission could not be sent.', ['error' => $e::class]);
        }
    }
}
