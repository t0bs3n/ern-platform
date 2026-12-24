<?php

namespace App\Http\Controllers\Admin;

use App\Conference\AuthorClaims;
use App\Conference\ClaimRefused;
use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\ConferenceAbstractClaim;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The "Author claims" part of the Conference tab (R4-35), for the conference team (the routes carry `can:manage-conference`).
 * A claim of another conference answers 404. Nobody decides on their own claim. No e-mail is sent about a decision.
 */
class ConferenceClaimController extends Controller
{
    public function index(Request $request, Conference $conference): View
    {
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, ConferenceAbstractClaim::STATUSES, true) ? $status : ConferenceAbstractClaim::OPEN;

        $claims = ConferenceAbstractClaim::query()
            ->whereHas('conferenceAbstract', fn ($q) => $q->where('conference_id', $conference->id))
            ->where('status', $status)
            ->with(['conferenceAbstract:id,conference_id,position,title,authors', 'member:id,first_name,last_name,institution,approved_at,membership_ended_at,membership_end_requested_at,listed_in_directory'])
            ->orderBy('created_at')->orderBy('id')
            ->get();

        $counts = [];
        foreach (ConferenceAbstractClaim::STATUSES as $one) {
            $counts[$one] = ConferenceAbstractClaim::query()->where('status', $one)
                ->whereHas('conferenceAbstract', fn ($q) => $q->where('conference_id', $conference->id))->count();
        }

        return view('admin.conference.claims.index', [
            'conference' => $conference,
            'claims' => $claims,
            'status' => $status,
            'counts' => $counts,
        ]);
    }

    public function confirm(Request $request, Conference $conference, string $claim, AuthorClaims $claims): RedirectResponse
    {
        try {
            $claims->confirm((int) $claim, $conference, $request->user());
        } catch (ClaimRefused $e) {
            return $this->back($request, $conference)->withErrors(['claim' => $e->getMessage()]);
        }

        return $this->back($request, $conference)->with('status', 'Claim confirmed.');
    }

    public function refuse(Request $request, Conference $conference, string $claim, AuthorClaims $claims): RedirectResponse
    {
        try {
            $claims->refuse((int) $claim, $conference, $request->user(), $request->input('reason'));
        } catch (ClaimRefused $e) {
            if ($e->field === 'reason') {
                // The text stays in the field of this claim only.
                return $this->back($request, $conference)->withInput(['reason' => Input::text($request->input('reason')), 'claim' => $claim])->withErrors(['reason' => $e->getMessage()]);
            }

            return $this->back($request, $conference)->withErrors(['claim' => $e->getMessage()]);
        }

        return $this->back($request, $conference)->with('status', 'Claim refused.');
    }

    /** The list the person came from: only a known status is kept, so the address is built from fixed words. */
    private function back(Request $request, Conference $conference): RedirectResponse
    {
        $status = $request->input('status');
        $query = is_string($status) && in_array($status, ConferenceAbstractClaim::STATUSES, true) ? ['status' => $status] : [];

        return redirect()->route('admin.conference.claims.index', ['conference' => $conference] + $query);
    }
}
