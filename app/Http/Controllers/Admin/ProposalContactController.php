<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\MyLecturesLink;
use App\Mail\ProposalAddressChanged;
use App\Models\LectureProposal;
use App\Rules\SendableAddress;
use App\Teaching\ProposalContact;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalRefused;
use App\Teaching\ProposalWorkflow;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * A new private link and a changed name or address of a proposal (R3-18). The routes sit behind `can:manage-teaching`.
 * The new link is stored first and mailed after the commit, at once and never queued, to the bare address. The token
 * is never flashed, logged, put in the session or shown. A failed mail is logged with the error class only.
 * A failure message is a plain `status` note, not a validation error, because the change itself was saved.
 */
class ProposalContactController extends Controller
{
    public function link(Request $request, LectureProposal $proposal): RedirectResponse
    {
        [$token, $email] = ProposalContact::renewLink($proposal->id, $request->user()->id);

        if (! $this->sendLink($proposal, $email, $token, MyLecturesLink::RENEWED)) {
            return $this->toProposal($proposal)->with('status', 'The old link no longer works, but the e-mail could not be sent. Try again later.');
        }

        return $this->toProposal($proposal)->with('status', 'A new private link was sent to the speaker. The old link no longer works.');
    }

    public function contact(Request $request, LectureProposal $proposal): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:150'],
            'email' => ['bail', 'required', 'string', 'max:255', 'email:rfc', new SendableAddress],
            'contact_hash' => ['required', 'string', 'size:64'],
        ], [
            'name.required' => 'Enter the speaker’s name.',
            'name.*' => 'Enter the speaker’s name, at most 150 characters.',
            'email.max' => 'At most 255 characters.',
            'email.*' => 'Enter a valid e-mail address.',
            'contact_hash.*' => ProposalWorkflow::STALE,
        ]);
        if ($input->fails()) {
            return $this->toProposal($proposal)->withInput($request->only('name', 'email'))->withErrors($input);
        }
        $values = $input->validated();

        try {
            $change = ProposalContact::changeContact($proposal->id, $values['name'], $values['email'], $values['contact_hash'], $request->user()->id);
        } catch (ProposalRefused $e) {
            return $this->toProposal($proposal)->withInput($request->only('name', 'email'))->withErrors([$e->field => $e->getMessage()]);
        }

        if (! $change->changedAnything()) {
            return $this->toProposal($proposal)->with('status', 'Nothing was changed.');
        }
        if (! $change->emailChanged) {
            return $this->toProposal($proposal)->with('status', 'The name is saved.');
        }

        $fresh = $proposal->fresh();
        $linkSent = $this->sendLink($proposal, (string) $fresh->email, (string) $change->token, MyLecturesLink::ADDRESS);
        $noticeSent = $this->send($proposal, $change->oldEmail, new ProposalAddressChanged);

        if (! $linkSent) {
            return $this->toProposal($proposal)->with('status', 'The address is saved, but the e-mail with the new link could not be sent. Press “Make a new private link” to try again.');
        }
        if (! $noticeSent) {
            return $this->toProposal($proposal)->with('status', 'The address is saved and the new link was sent, but the notice to the old address could not be sent.');
        }

        return $this->toProposal($proposal)->with('status', 'Saved. The new address got a new private link, and the old address got a notice.');
    }

    private function sendLink(LectureProposal $proposal, string $email, #[\SensitiveParameter] string $token, string $reason): bool
    {
        $zone = (string) ($proposal->series?->timezone ?: 'Europe/Oslo');
        $links = [[
            'sent_on' => $proposal->created_at->copy()->setTimezone($zone)->format('j F Y'),
            'url' => ProposalLink::url($token),
        ]];

        return $this->send($proposal, $email, new MyLecturesLink($links, $reason));
    }

    /** Sends at once to the bare address. A failure is logged with the error class only: no address, no message text. */
    private function send(LectureProposal $proposal, string $email, Mailable $mail): bool
    {
        try {
            Mail::to($email)->send($mail);

            return true;
        } catch (Throwable $e) {
            Log::warning('An e-mail from the Teaching tab could not be sent.', ['error' => $e::class]);

            return false;
        }
    }

    private function toProposal(LectureProposal $proposal): RedirectResponse
    {
        return redirect()->route('admin.teaching.proposals.show', $proposal);
    }
}
