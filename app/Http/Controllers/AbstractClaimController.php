<?php

namespace App\Http\Controllers;

use App\Conference\AuthorClaims;
use App\Conference\ClaimRefused;
use App\Models\ConferenceAbstract;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A member claims an abstract as one of its authors, and takes the claim back (R4-35). The routes carry `auth` and
 * `can:use-member-area`. The claimant is always the signed-in member: no member id is read from the request. The
 * conference team decides in Admin\ConferenceClaimController. No e-mail is sent about a claim (decided by Tobi on 12 December 2026).
 */
class AbstractClaimController extends Controller
{
    public const TOO_MANY = 'You sent ten claims in the last hour. Please try again later.';

    public function store(Request $request, AuthorClaims $claims): RedirectResponse
    {
        $abstract = self::publicAbstract($request->input('abstract'));
        abort_if($abstract === null, 404);

        try {
            $claims->claim($request->user(), $abstract, $request->input('author'), $request->input('note'));
        } catch (ClaimRefused $e) {
            return redirect(self::abstractAddress($abstract))
                ->withInput($request->only(['author', 'note']))
                ->withErrors([$e->field => $e->getMessage()]);
        }

        return redirect(self::abstractAddress($abstract))
            ->with('status', 'Thank you. The conference team checks your claim. You see the answer here and under My details.');
    }

    /** "Withdraw my claim", "Remove the link" and "Remove my claim": the member's own claim only; another member's claim answers 404. */
    public function destroy(Request $request, string $claim): RedirectResponse
    {
        $row = $request->user()->abstractClaims()->whereKey($claim)->firstOrFail();
        $wasConfirmed = $row->isConfirmed();
        $abstract = ConferenceAbstract::public()->with('conference')->find($row->conference_abstract_id);
        $row->delete();

        $message = $wasConfirmed ? 'The link is removed.' : 'Your claim is withdrawn.';
        // Fixed routes, never back(): the abstract page if it is still public, otherwise the profile.
        $to = $request->input('back') === 'abstract' && $abstract !== null
            ? self::abstractAddress($abstract)
            : route('members.profile').'#abstract-claims';

        return redirect($to)->with('status', $message);
    }

    /** The answer of the limit `abstract-claim`: back to the abstract page, or to the profile when it is not public. */
    public static function tooMany(Request $request): RedirectResponse
    {
        $abstract = self::publicAbstract($request->input('abstract'));
        $to = $abstract !== null ? self::abstractAddress($abstract) : route('members.profile');

        return redirect($to)->withErrors(['claim' => self::TOO_MANY]);
    }

    private static function publicAbstract(mixed $id): ?ConferenceAbstract
    {
        $id = Input::text($id);
        if (preg_match('/^\d{1,18}$/', $id) !== 1) {
            return null;
        }

        return ConferenceAbstract::public()->with('conference')->find((int) $id);
    }

    private static function abstractAddress(ConferenceAbstract $abstract): string
    {
        return route('conferences.abstract', [$abstract->conference->slug, $abstract->id]).'#author-claim';
    }
}
