<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MemberMailingRequest;
use App\Mail\MemberMailingMail;
use App\Members\MailingRecipients;
use App\Members\MailingSender;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;
use Throwable;

/**
 * E-mails to all members: write, preview and test (R8-05). Every route sits behind `can:manage-members`.
 * Sending to the members is R8-06. A test goes to the signed-in admin's own address only: the address is
 * never read from the post. Only a draft can be changed or deleted; the status is read again under a row lock.
 * Invitations (kind `invitation`) are prepared on the assembly (R8-08), so they answer 404 here.
 */
class MemberMailingController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['subject', 'body'];

    public const LOCKED_MESSAGE = 'Sending has started. This e-mail can no longer be changed.';

    public function index(): View
    {
        return view('admin.members.mailings', [
            'mailings' => MemberMailing::query()->where('kind', MemberMailing::KIND_GENERAL)
                ->with(['creator', 'sender'])->orderByDesc('id')->paginate(50),
        ]);
    }

    public function create(MailingRecipients $recipients): View
    {
        return view('admin.members.mailing', ['mailing' => null, 'recipientCount' => $recipients->count()]);
    }

    public function store(MemberMailingRequest $request): RedirectResponse
    {
        $mailing = (new MemberMailing)->fill($request->draftValues())
            ->forceFill(['kind' => MemberMailing::KIND_GENERAL, 'status' => MemberMailing::DRAFT, 'created_by' => $request->user()->id]);
        $mailing->save();

        return $this->saved($mailing, $request);
    }

    public function edit(MemberMailing $mailing, MailingRecipients $recipients): View
    {
        $this->mustBeGeneral($mailing);

        return view('admin.members.mailing', [
            'mailing' => $mailing,
            // After the start the number is the one fixed then, not the live count.
            'recipientCount' => $mailing->isDraft() ? $recipients->count() : (int) $mailing->recipients_count,
            'enabled' => MailingSender::enabled(),
            'failedNames' => $mailing->isDraft() ? [] : $this->failedNames($mailing),
            // A string, never the HtmlString of the mail: the page escapes it (a text/plain part is not HTML).
            'plainText' => (string) MemberMailingMail::plainBody($mailing->body),
            'html' => MemberMailingMail::htmlBody($mailing->body),
        ]);
    }

    public function update(MemberMailingRequest $request, MemberMailing $mailing): RedirectResponse
    {
        $this->mustBeGeneral($mailing);

        $error = DB::transaction(function () use ($request, $mailing): ?string {
            $locked = MemberMailing::query()->lockForUpdate()->find($mailing->id);
            if ($locked === null) {
                return 'Nothing changed: the e-mail is gone already.';
            }
            if (! $locked->isDraft()) {
                return self::LOCKED_MESSAGE;
            }
            SeenStamp::check($request, $locked, self::FORM_COLUMNS);
            $locked->fill($request->draftValues())->save();

            return null;
        });

        return $error === null
            ? $this->saved($mailing, $request)
            : redirect()->route('admin.members.mailings.edit', $mailing)->withErrors(['mailing' => $error]);
    }

    public function destroy(MemberMailing $mailing): RedirectResponse
    {
        $this->mustBeGeneral($mailing);

        $error = DB::transaction(function () use ($mailing): ?string {
            $locked = MemberMailing::query()->lockForUpdate()->find($mailing->id);
            if ($locked === null) {
                return 'Nothing changed: the e-mail is gone already.';
            }
            if (! $locked->isDraft()) {
                return self::LOCKED_MESSAGE;
            }
            $locked->delete();

            return null;
        });

        return $error === null
            ? redirect()->route('admin.members.mailings.index')->with('status', 'Draft deleted.')
            : redirect()->route('admin.members.mailings.edit', $mailing)->withErrors(['mailing' => $error]);
    }

    /** "Send a test to me": the saved version, once, to the signed-in admin's own address and nowhere else. */
    public function test(Request $request, MemberMailing $mailing): RedirectResponse
    {
        $this->mustBeGeneral($mailing);
        // The test belongs to the draft page: the address answers 404 as the page does.
        abort_unless($mailing->isDraft(), 404);
        $back = redirect()->route('admin.members.mailings.edit', $mailing);

        try {
            // The address comes from the account only. No name, no copy, no blind copy, never queued.
            Mail::to($request->user()->email)->send(new MemberMailingMail($mailing->subject, $mailing->body, true));
        } catch (Throwable $e) {
            Log::warning('A test of an e-mail to all members could not be sent.', ['mailing' => $mailing->id, 'error' => $e::class]);

            return $back->withErrors(['mailing' => 'The test could not be sent. Check the mail settings on the System page.']);
        }

        return $back->with('status', 'Test sent to your own address.');
    }

    /**
     * Names of the members the e-mail could not be sent to, sorted. Names only, never an address.
     *
     * @return list<string>
     */
    private function failedNames(MemberMailing $mailing): array
    {
        return $mailing->failures()->where('reason', MemberMailingFailure::UNUSABLE)->with('member')->get()
            ->map(fn ($failure) => (string) $failure->member?->full_name)->filter(fn ($name) => trim($name) !== '')
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    private function mustBeGeneral(MemberMailing $mailing): void
    {
        abort_unless($mailing->isGeneral(), 404);
    }

    private function saved(MemberMailing $mailing, MemberMailingRequest $request): RedirectResponse
    {
        $to = route('admin.members.mailings.edit', $mailing).($request->wantsPreview() ? '#preview' : '');

        return redirect($to)->with('status', 'Draft saved.');
    }
}
