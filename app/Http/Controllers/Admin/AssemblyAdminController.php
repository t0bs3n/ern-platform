<?php

namespace App\Http\Controllers\Admin;

use App\Assembly\VoteControl;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssemblyRequest;
use App\Mail\AssemblyInvitation;
use App\Members\MailingSender;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use App\Models\MemberAdminLog;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The General Assemblies in the Assembly tab (R8-07). Every route sits behind `can:run-assembly`.
 * The status is read again under a row lock before anything changes. The log line holds the id, never the title.
 */
class AssemblyAdminController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['title', 'format', 'starts_at', 'timezone', 'place', 'video_link', 'agenda', 'names_statutes', 'names_dissolution', 'names_merger', 'names_legal_form', 'board_message'];

    public const LOCKED_MESSAGE = 'The invitation has gone out. Nothing was saved. To change date, place or agenda, cancel this assembly and invite again.';

    public const CANCELED_MESSAGE = 'This assembly was canceled. It can no longer be changed.';

    public function index(): View
    {
        return view('admin.assembly.index', [
            'assemblies' => Assembly::query()->orderByDesc('starts_at')->orderByDesc('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.assembly.edit', ['assembly' => null, 'mailing' => null]);
    }

    public function store(AssemblyRequest $request): RedirectResponse
    {
        $assembly = DB::transaction(function () use ($request): Assembly {
            $assembly = (new Assembly)->forceFill($request->draftValues() + ['status' => Assembly::DRAFT, 'created_by' => $request->user()->id]);
            $assembly->save();
            MemberAdminLog::write(MemberAdminLog::ASSEMBLY_CREATED, $request->user()->id, null, null, 'assembly:'.$assembly->id);

            return $assembly;
        });

        return redirect()->route('admin.assembly.edit', $assembly)->with('status', 'Assembly saved.');
    }

    public function edit(Assembly $assembly, VoteControl $control): View
    {
        $mailing = $assembly->invitationMailing;
        // The draft shows the saved values as they would go out. After the start the page shows what was fixed then:
        // the stored subject and board's words, and the locked fields of the assembly.
        $mail = $mailing === null
            ? new AssemblyInvitation($assembly->invitationSubject(), (string) $assembly->board_message, $assembly)
            : new AssemblyInvitation($mailing->subject, $mailing->body, $assembly);

        $votes = $assembly->votes()->get();

        return view('admin.assembly.edit', [
            'assembly' => $assembly,
            'votes' => $votes,
            // "N of M have voted" for the votes that were opened: two numbers, never a count per answer.
            'progress' => $votes->filter(fn ($vote) => in_array($vote->status, AssemblyVote::UNFINISHED, true))->mapWithKeys(fn ($vote) => [$vote->id => $control->progress($vote)])->all(),
            'mailing' => $mailing,
            'enabled' => MailingSender::enabled(),
            // Plain values only: a Mailable is Renderable, and a view turns a Renderable in its data into a string.
            'inviteSubject' => $mail->mailSubject,
            'invitePartial' => $mail->partialData(),
            'invitationPlain' => $mail->plainText(),
            'unusableCount' => $mailing === null ? 0 : $mailing->failures()->where('reason', MemberMailingFailure::UNUSABLE)->count(),
        ]);
    }

    public function update(AssemblyRequest $request, Assembly $assembly): RedirectResponse
    {
        $error = DB::transaction(function () use ($request, $assembly): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null) {
                return 'Nothing changed: the assembly is gone already.';
            }
            if ($locked->status === Assembly::CANCELED) {
                return self::CANCELED_MESSAGE;
            }
            if (! $locked->isDraft()) {
                // A draft form sent after the invitation went out must change nothing, not even the title.
                if ($request->carriesLockedInput()) {
                    return self::LOCKED_MESSAGE;
                }
                SeenStamp::check($request, $locked, self::FORM_COLUMNS);
                $locked->forceFill($request->openValues())->save();

                return null;
            }
            // The request was validated for a draft form, or for the short form of an assembly that was a draft a moment ago.
            if (! $assembly->isDraft()) {
                return 'The assembly changed in the meantime. Reload the page.';
            }
            SeenStamp::check($request, $locked, self::FORM_COLUMNS);
            $locked->forceFill($request->draftValues())->save();

            return null;
        });

        // "Preview the invitation" saves like "Save the assembly" and jumps to the preview.
        $to = route('admin.assembly.edit', $assembly).($request->input('do') === 'preview' ? '#preview' : '');

        return $error === null
            ? redirect($to)->with('status', 'Assembly saved.')
            : redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => $error]);
    }

    public function destroy(Assembly $assembly): RedirectResponse
    {
        $error = DB::transaction(function () use ($assembly): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null) {
                return 'Nothing changed: the assembly is gone already.';
            }
            if (! $locked->isDraft()) {
                return 'Only a draft can be deleted.';
            }
            $locked->delete();

            return null;
        });

        return $error === null
            ? redirect()->route('admin.assembly.index')->with('status', 'Draft deleted.')
            : redirect()->route('admin.assembly.index')->withErrors(['assembly' => $error]);
    }

    public function confirmCancel(Assembly $assembly): View|RedirectResponse
    {
        if ($assembly->status !== Assembly::INVITED) {
            return redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => 'Only an invited assembly can be canceled.']);
        }

        return view('admin.assembly.cancel', [
            'assembly' => $assembly,
            'stillGoingOut' => $assembly->invitationMailing?->isActive() === true,
        ]);
    }

    public function cancel(Request $request, Assembly $assembly): RedirectResponse
    {
        $error = DB::transaction(function () use ($request, $assembly): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::INVITED) {
                return 'Only an invited assembly can be canceled.';
            }
            $locked->forceFill(['status' => Assembly::CANCELED])->save();
            MemberAdminLog::write(MemberAdminLog::ASSEMBLY_CANCELED, $request->user()->id, null, null, 'assembly:'.$locked->id);

            // The invitation that is still going out stops at once (lock order: the assembly first, then its mailing).
            if ($locked->invitation_mailing_id !== null) {
                $mailing = MemberMailing::query()->lockForUpdate()->find($locked->invitation_mailing_id);
                if ($mailing !== null && $mailing->isActive()) {
                    $mailing->forceFill(MemberMailing::stopValues())->save();
                    MemberAdminLog::write(MemberAdminLog::MAILING_CANCELED, $request->user()->id, null, null, 'mailing:'.$mailing->id);
                }
            }

            return null;
        });
        $to = redirect()->route('admin.assembly.edit', $assembly);

        return $error === null
            ? $to->with('status', 'Assembly canceled. Tell the members with an e-mail to all members.')
            : $to->withErrors(['assembly' => $error]);
    }
}
