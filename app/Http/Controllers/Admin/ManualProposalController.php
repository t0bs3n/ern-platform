<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ManualProposalRequest;
use App\Http\Requests\LectureProposalRequest;
use App\Mail\ProposalAdded;
use App\Models\LectureSeries;
use App\Teaching\ManualProposal;
use App\Teaching\ProposalLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Add a proposal by hand (R3-20). The routes sit behind `can:manage-teaching`. The private link goes only into the
 * e-mail, which is sent at once to the bare address, after the commit and never queued. The token is never flashed,
 * logged, put in the session or shown. A failed mail is logged with the error class only.
 */
class ManualProposalController extends Controller
{
    public function create(): Response
    {
        $series = LectureSeries::orderByDesc('year')->get();
        $default = $series->firstWhere('takes_proposals', true) ?? $series->first();

        return response()->view('admin.teaching.proposal-new', [
            'seriesOptions' => $series->mapWithKeys(fn (LectureSeries $s) => [$s->id => 'Autumn series '.$s->year])->all(),
            'defaultSeries' => $default?->id,
            'limits' => LectureProposalRequest::LIMITS,
            'duplicate' => session('duplicate'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(ManualProposalRequest $request): RedirectResponse
    {
        $values = $request->validated();
        $email = mb_strtolower(trim((string) $values['email']));

        $existing = ManualProposal::duplicateOf($email, (string) $values['title']);
        if ($existing !== null && (int) $request->input('confirm_duplicate') !== $existing->id) {
            return redirect()->route('admin.teaching.proposals.create')->withInput()->with('duplicate', $existing->id);
        }

        $seriesId = filled($values['lecture_series_id'] ?? null) ? (int) $values['lecture_series_id'] : null;
        [$proposal, $token] = ManualProposal::add($values, (int) $values['start_step'], $seriesId, $request->user()->id);

        $status = 'Added. No e-mail was sent. Press “Make a new private link” when the speaker should get the link.';
        if ($request->input('send_link') === '1') {
            $status = $this->send($email, $token)
                ? 'Added. The speaker got an e-mail with the private link.'
                : 'Added, but the e-mail could not be sent. Press “Make a new private link” to try again.';
        }

        return redirect()->route('admin.teaching.proposals.show', $proposal)->with('status', $status);
    }

    /** Sends at once to the bare address. A failure is logged with the error class only: no address, no message text. */
    private function send(string $email, #[\SensitiveParameter] string $token): bool
    {
        try {
            Mail::to($email)->send(new ProposalAdded(ProposalLink::url($token)));

            return true;
        } catch (Throwable $e) {
            Log::warning('An e-mail from the Teaching tab could not be sent.', ['error' => $e::class]);

            return false;
        }
    }
}
