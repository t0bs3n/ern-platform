<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\MemberMailingMail;
use App\Members\MailingRecipients;
use App\Members\MailingSender;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Sending an e-mail to all members, and stopping it (R8-06). All three addresses sit behind `can:manage-members` and
 * then the fresh password check (the gate comes first, so a wrong role gets 403 and never sees the password page).
 * The status is read again under a row lock, so a double click or two admins start it once. The sending itself is
 * the job `ern:send-member-mailings` (App\Members\MailingSender): this controller never sends an e-mail.
 * Invitations (kind `invitation`) answer 404, as on the e-mail pages of R8-05.
 */
class MemberMailingSendController extends Controller
{
    public const OFF_MESSAGE = 'Sending is switched off: the mail settings are not complete.';

    public const NO_MEMBERS_MESSAGE = 'There are no members to send it to.';

    public const GONE_MESSAGE = 'Nothing changed: the e-mail is gone already.';

    public const NOT_SENDING_MESSAGE = 'Only an e-mail that is being sent can be stopped.';

    public const CHANGED_MESSAGE = 'The text changed after you opened this page. Nothing was sent. Read it again, then send it.';

    /** What the page shows and what goes out (R8-42). */
    public const SENT_COLUMNS = ['subject', 'body'];

    public function confirm(MemberMailing $mailing, MailingRecipients $recipients): View|RedirectResponse
    {
        $this->mustBeGeneral($mailing);
        if (! $mailing->isDraft()) {
            return redirect()->route('admin.members.mailings.edit', $mailing)->withErrors(['mailing' => MemberMailingController::LOCKED_MESSAGE]);
        }

        return view('admin.members.mailing-send', [
            'mailing' => $mailing,
            'enabled' => MailingSender::enabled(),
            'recipientCount' => $recipients->count(),
            'html' => MemberMailingMail::htmlBody($mailing->body),
            'seen' => SeenStamp::of($mailing, self::SENT_COLUMNS),
        ]);
    }

    public function send(Request $request, MemberMailing $mailing, MailingRecipients $recipients): RedirectResponse
    {
        $this->mustBeGeneral($mailing);

        $error = DB::transaction(function () use ($request, $mailing, $recipients): ?string {
            $locked = MemberMailing::query()->lockForUpdate()->find($mailing->id);
            if ($locked === null) {
                return self::GONE_MESSAGE;
            }
            if (! $locked->isDraft()) {
                return MemberMailingController::LOCKED_MESSAGE;
            }
            // Another admin may have saved the draft since this page was opened: only the text that was shown goes out.
            if (SeenStamp::isOld($request, $locked, self::SENT_COLUMNS, required: true)) {
                return self::CHANGED_MESSAGE;
            }
            if (! MailingSender::enabled()) {
                return self::OFF_MESSAGE;
            }
            $count = $recipients->count();
            if ($count === 0) {
                return self::NO_MEMBERS_MESSAGE;
            }

            $locked->forceFill([
                'status' => MemberMailing::WAITING,
                'sent_by' => $request->user()->id,
                'started_at' => now(),
                'recipients_count' => $count,
                'cursor_user_id' => 0,
                'sent_count' => 0,
                'failed_count' => 0,
                'refused_runs' => 0, 'refused_user_id' => null,
                'pause_reason' => null,
                'paused_at' => null,
            ])->save();

            return null;
        });

        if ($error === self::CHANGED_MESSAGE) {
            return redirect()->route('admin.members.mailings.send', $mailing)->withErrors(['mailing' => $error]);
        }
        $back = redirect()->route('admin.members.mailings.edit', $mailing);

        return $error === null
            ? $back->with('status', 'Sending has started. The e-mails go out in small batches over the next minutes.')
            : $back->withErrors(['mailing' => $error]);
    }

    /** "Stop sending": what already went out stays counted. */
    public function cancel(Request $request, MemberMailing $mailing): RedirectResponse
    {
        $this->mustBeGeneral($mailing);

        $error = DB::transaction(function () use ($request, $mailing): ?string {
            $locked = MemberMailing::query()->lockForUpdate()->find($mailing->id);
            if ($locked === null) {
                return self::GONE_MESSAGE;
            }
            if (! $locked->isActive()) {
                return self::NOT_SENDING_MESSAGE;
            }

            $locked->forceFill(MemberMailing::stopValues())->save();
            MemberAdminLog::write(MemberAdminLog::MAILING_CANCELED, $request->user()->id, null, null, 'mailing:'.$locked->id);

            return null;
        });

        $back = redirect()->route('admin.members.mailings.edit', $mailing);

        return $error === null
            ? $back->with('status', 'Sending stopped. E-mails that went out stay counted.')
            : $back->withErrors(['mailing' => $error]);
    }

    private function mustBeGeneral(MemberMailing $mailing): void
    {
        abort_unless($mailing->isGeneral(), 404);
    }
}
