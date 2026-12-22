<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Members\MailingRecipients;
use App\Members\MailingSender;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Sending the invitation to a General Assembly (R8-08, statutes § 13 (4), (5)). Both addresses sit behind `can:run-assembly`
 * and then the fresh password check (the gate comes first, so a wrong role gets 403 and never sees the password page).
 * The assembly is read again under a row lock and everything is checked again in a fixed order. This controller never
 * sends an e-mail: it creates the mailing, and the job `ern:send-member-mailings` (App\Members\MailingSender) sends it.
 * A second invitation of the same assembly is impossible: the status, `invitation_mailing_id` and a unique key.
 */
class AssemblyInvitationController extends Controller
{
    public const GONE_MESSAGE = 'Nothing changed: the assembly is gone already.';

    public const SECOND_MESSAGE = 'The invitation has gone out already. A second invitation is not possible.';

    public const TOO_CLOSE_MESSAGE = '14 whole days must lie between today and the assembly. Move the date, or the assembly is not properly called (statutes § 13 (4)).';

    public const STARTED_MESSAGE = 'The invitation is going out. The e-mails go out in small batches over the next minutes.';

    public function confirm(Assembly $assembly, MailingRecipients $recipients): View|RedirectResponse
    {
        if (! $assembly->isDraft() || $assembly->invitation_mailing_id !== null) {
            return redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => self::SECOND_MESSAGE]);
        }

        return view('admin.assembly.invite', [
            'assembly' => $assembly,
            'enabled' => MailingSender::enabled(),
            'tooClose' => ! $assembly->mayInviteToday(),
            'emailCount' => $recipients->byEmail()->count(),
            'postCount' => $recipients->byPost()->count(),
            'otherGoingOut' => MemberMailing::query()->where('kind', MemberMailing::KIND_GENERAL)->whereIn('status', MemberMailing::ACTIVE)->exists(),
        ]);
    }

    public function send(Request $request, Assembly $assembly, MailingRecipients $recipients): RedirectResponse
    {
        try {
            $error = DB::transaction(function () use ($request, $assembly, $recipients): ?string {
                $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
                if ($locked === null) {
                    return self::GONE_MESSAGE;
                }
                if (! $locked->isDraft() || $locked->invitation_mailing_id !== null) {
                    return self::SECOND_MESSAGE;
                }
                if (! MailingSender::enabled()) {
                    return MemberMailingSendController::OFF_MESSAGE;
                }
                if (! $locked->mayInviteToday()) {
                    return self::TOO_CLOSE_MESSAGE;
                }
                $emailCount = $recipients->byEmail()->count();
                if ($emailCount + $recipients->byPost()->count() === 0) {
                    return MemberMailingSendController::NO_MEMBERS_MESSAGE;
                }

                // The subject and the board's words are fixed now: a later change of the title or the words (still allowed)
                // never makes members get different texts. The rest of the e-mail comes from the locked fields.
                $mailing = (new MemberMailing)->forceFill([
                    'kind' => MemberMailing::KIND_INVITATION,
                    'assembly_id' => $locked->id,
                    'subject' => $locked->invitationSubject(),
                    'body' => (string) $locked->board_message,
                    'status' => MemberMailing::WAITING,
                    'created_by' => $request->user()->id,
                    'sent_by' => $request->user()->id,
                    'started_at' => now(),
                    'recipients_count' => $emailCount,
                    'cursor_user_id' => 0,
                    'sent_count' => 0,
                    'failed_count' => 0,
                    'by_post_count' => 0,
                    'refused_runs' => 0,
                    'refused_user_id' => null,
                ]);
                $mailing->save();

                $locked->forceFill(['status' => Assembly::INVITED, 'invitation_mailing_id' => $mailing->id])->save();
                MemberAdminLog::write(MemberAdminLog::ASSEMBLY_INVITED, $request->user()->id, null, null, 'assembly:'.$locked->id.' mailing:'.$mailing->id);

                return null;
            });
        } catch (UniqueConstraintViolationException) {
            // Two admins at the same moment: the other one was first.
            $error = self::SECOND_MESSAGE;
        }

        $back = redirect()->route('admin.assembly.edit', $assembly);

        return $error === null
            ? $back->with('status', self::STARTED_MESSAGE)
            : $back->withErrors(['assembly' => $error]);
    }
}
