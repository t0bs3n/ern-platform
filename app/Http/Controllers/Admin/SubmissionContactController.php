<?php

namespace App\Http\Controllers\Admin;

use App\Conference\SubmissionContact;
use App\Conference\SubmissionContactRefused;
use App\Conference\SubmissionForm;
use App\Http\Controllers\Controller;
use App\Mail\SubmissionAddressChanged;
use App\Models\Conference;
use App\Models\Submission;
use App\Rules\SendableAddress;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * A new private link and a changed name or address of a submission (R5-13). The routes carry `can:manage-conference` and
 * `can:changeContact,submission` (the conference team and admins; never their own submission, never a draft). The work, the
 * checks under the row lock, the log lines and the link e-mail (sent inside the transaction, so a failure changes nothing) are in
 * App\Conference\SubmissionContact. The notice to the old address goes after the commit. Every answer is a redirect to the
 * submission's page, never back(). The token is never flashed, logged, put in the session or shown.
 */
class SubmissionContactController extends Controller
{
    public function link(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        try {
            SubmissionContact::renewLink($submission, $request->user());
        } catch (SubmissionContactRefused $refused) {
            return $this->refused($refused, $conference, $submission);
        }

        return $this->back($conference, $submission)->with('status', 'A new private link was sent to the corresponding author. The old link no longer works.');
    }

    public function contact(Request $request, Conference $conference, Submission $submission): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:'.SubmissionForm::NAME],
            'email' => ['bail', 'required', 'string', 'max:255', 'email:rfc', new SendableAddress],
            'contact_hash' => ['required', 'string', 'size:64'],
        ], [
            'name.*' => 'Enter the corresponding author’s name, at most '.SubmissionForm::NAME.' characters.',
            'email.max' => 'At most 255 characters.',
            'email.*' => 'Enter a valid e-mail address.',
            'contact_hash.*' => SubmissionContact::STALE,
        ]);
        if ($input->fails()) {
            $errors = $input->errors()->toArray();
            // A missing or bad hash is shown in the box's own error line.
            if (isset($errors['contact_hash'])) {
                $errors['contact'] = $errors['contact_hash'];
                unset($errors['contact_hash']);
            }

            return $this->back($conference, $submission)->withInput($request->only('name', 'email'))->withErrors($errors);
        }
        $values = $input->validated();

        try {
            $change = SubmissionContact::changeContact($submission, $values['name'], $values['email'], $values['contact_hash'], $request->user());
        } catch (SubmissionContactRefused $refused) {
            return $this->refused($refused, $conference, $submission, $request->only('name', 'email'));
        }

        if (! $change->changedAnything()) {
            return $this->back($conference, $submission)->with('status', 'Nothing was changed.');
        }
        if (! $change->emailChanged) {
            return $this->back($conference, $submission)->with('status', 'The name is saved.');
        }

        // After the commit: the old address gets a fixed notice with no link and no new address.
        [$name, $reference] = SubmissionContact::labels($submission);
        try {
            Mail::to($change->oldEmail)->send(new SubmissionAddressChanged($name, $reference));
        } catch (Throwable $e) {
            Log::warning('A notice about a submission address could not be sent.', ['submission' => $submission->id, 'error' => $e::class]);

            return $this->back($conference, $submission)->with('status', 'The address is saved and the new link was sent, but the notice to the old address could not be sent.');
        }

        return $this->back($conference, $submission)->with('status', 'Saved. The new address got a new private link, and the old address got a notice.');
    }

    /** @param  array<string, mixed>  $input */
    private function refused(SubmissionContactRefused $refused, Conference $conference, Submission $submission, array $input = []): RedirectResponse
    {
        abort_if($refused->abort !== null, $refused->abort ?? 403);

        $back = $this->back($conference, $submission)->withErrors([$refused->field => $refused->getMessage()]);

        return $input === [] ? $back : $back->withInput($input);
    }

    private function back(Conference $conference, Submission $submission): RedirectResponse
    {
        return redirect()->to(route('admin.conference.submissions.show', [$conference, $submission]).'#contact');
    }
}
