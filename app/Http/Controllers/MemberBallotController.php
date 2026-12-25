<?php

namespace App\Http\Controllers;

use App\Assembly\BallotNotStored;
use App\Assembly\CastBallot;
use App\Assembly\Eligibility;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

/**
 * Casting a ballot from the member's page (R8-13). The member is always the signed-in account: the form carries no member id.
 * Who may vote is decided only inside `CastBallot`. The raw input is read here without the framework's validator (its exception
 * would send the input back through the session). The choice is never flashed, logged, cached or put in an address. This class
 * never names the voter or ballot tables.
 */
class MemberBallotController extends Controller
{
    /** The last characters of the last field. A script fills the field up before it, so that every ballot has the same length (R1-86). */
    public const END = 'end';

    public function cast(Request $request, string $assembly, string $vote, CastBallot $caster): RedirectResponse|Response
    {
        $assembly = Assembly::visibleToMembers()->findOrFail($assembly);
        $vote = AssemblyVote::query()->where('assembly_id', $assembly->id)->findOrFail($vote);
        $me = $request->user();

        try {
            // A lost connection can cut the form off anywhere. Its last field says that everything before it is there (R1-86).
            $end = $request->input('ballot_end');
            // The vote's own kind decides the method. A post whose fields belong to the other kind goes to the other method,
            // which refuses it and stores nothing.
            if (! is_string($end) || ! str_ends_with($end, self::END)) {
                $error = $caster->refuse($me, $vote, CastBallot::NOT_COMPLETE);
            } elseif ($vote->kind === AssemblyVote::QUESTION) {
                $error = $request->has('ballot_candidates') || $request->has('ballot_abstain')
                    ? $caster->election($me, $vote, [])
                    : $caster->question($me, $vote, $request->input('ballot_answer'));
            } else {
                $error = $request->has('ballot_answer')
                    ? $caster->question($me, $vote, null)
                    : match (true) {
                        $request->has('ballot_abstain') => $caster->election($me, $vote, []),
                        in_array($request->input('ballot_candidates', []), [null, '', []], true) => $caster->refuse($me, $vote, CastBallot::CHOICE_NONE),
                        default => $caster->election($me, $vote, $request->input('ballot_candidates')),
                    };
            }
        } catch (BallotNotStored) {
            // No member, no vote and no choice in the log line.
            Log::warning('A ballot could not be stored.');

            return $this->again($request, $assembly, $vote, 'Your vote was not stored. Please press "Cast my vote" again.', 503);
        }

        $to = redirect()->to(route('members.assemblies.show', $assembly->id).'#vote-'.$vote->id);
        if ($error === null) {
            return $to->with('status', 'Your vote is counted.');
        }
        // A second try (double click, second tab): the card says the vote is counted.
        if ($error === Eligibility::VOTED) {
            return $to;
        }

        return $this->again($request, $assembly, $vote, $error, 422);
    }

    /**
     * The page answered directly, never through a redirect: the refusal stands at the top, and for a refused choice the ticks are
     * shown again as plain page data. Nothing goes into the session. Not stored by any cache.
     */
    private function again(Request $request, Assembly $assembly, AssemblyVote $vote, string $message, int $status): Response
    {
        view()->share('errors', (new ViewErrorBag)->put('vote_'.$vote->id, new MessageBag(['ballot' => [$message]])));

        return response()->view('members.assemblies.show', MemberAssemblyController::page($request, $assembly, [$vote->id => $this->ticks($request, $vote)]) + ['formerr' => 'counted'], $status)
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * The ticks to show again: only the ids that are candidates of this vote, as whole numbers.
     *
     * @return list<int>
     */
    private function ticks(Request $request, AssemblyVote $vote): array
    {
        $given = $request->input('ballot_candidates', []);
        if (! is_array($given) || $request->has('ballot_abstain')) {
            return [];
        }
        $ids = [];
        foreach ($given as $id) {
            if (is_string($id) && preg_match('/^[0-9]{1,10}$/', $id) === 1) {
                $ids[] = (int) $id;
            }
        }

        // Compared here, never in the question to the database: if the database fails, the values of its question go to the log.
        $candidates = $ids === [] ? [] : AssemblyCandidate::query()->where('vote_id', $vote->id)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_intersect($candidates, $ids));
    }
}
