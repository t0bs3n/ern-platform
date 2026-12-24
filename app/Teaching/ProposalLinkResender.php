<?php

namespace App\Teaching;

use App\Mail\MyLecturesLink;
use App\Models\LectureProposal;
use App\Support\LimitKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * "Send me my link again" (R3-16): the work that runs after the answer (deferred), so that the answer takes as long
 * for a known address as for an unknown one. Every proposal with the address gets a new private link, and one e-mail
 * lists them. The renewal and the sending are one transaction: the old links stop only if the e-mail went out.
 * The e-mail is sent here and never queued. Nothing is logged except two fixed warnings that hold no data.
 */
final class ProposalLinkResender
{
    /** At most this many link e-mails a day across the site. Only e-mails really sent count. */
    public const PER_SITE_PER_DAY = 50;

    public static function siteKey(): string
    {
        return LimitKey::for('my-lectures-resend-site');
    }

    /** @param  string  $email  Trimmed and lower case. */
    public static function send(#[\SensitiveParameter] string $email): void
    {
        try {
            if (RateLimiter::tooManyAttempts(self::siteKey(), self::PER_SITE_PER_DAY)) {
                Log::warning('The daily limit of link e-mails for "My lectures" was reached.');

                return;
            }

            $sent = DB::transaction(function () use ($email): bool {
                $proposals = LectureProposal::with('series')->where('email', $email)
                    ->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->get()
                    // The database ignores accents when it compares addresses. Without this line, a look-alike address
                    // ("exämple.org") would receive the private links of another person (R1-72).
                    ->filter(fn (LectureProposal $row) => $row->email === $email)->values();
                if ($proposals->isEmpty()) {
                    return false;
                }

                $links = [];
                foreach ($proposals as $proposal) {
                    $token = ProposalLink::issue($proposal);
                    $zone = (string) ($proposal->series?->timezone ?: 'Europe/Oslo');
                    $links[] = [
                        'sent_on' => $proposal->created_at->copy()->setTimezone($zone)->format('j F Y'),
                        'url' => ProposalLink::url($token),
                    ];
                }

                Mail::to($email)->send(new MyLecturesLink($links));

                return true;
            });

            if ($sent) {
                RateLimiter::hit(self::siteKey(), 86400);
            }
        } catch (Throwable $e) {
            // No address, no id, no token and no message text: an SMTP message can hold the address.
            Log::warning('A "Send me my link again" e-mail could not be sent.', ['error' => $e::class]);
        }
    }
}
