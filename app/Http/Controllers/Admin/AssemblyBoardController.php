<?php

namespace App\Http\Controllers\Admin;

use App\Assembly\BoardPlan;
use App\Assembly\BoardUpdate;
use App\Http\Controllers\Controller;
use App\Models\Assembly;
use App\Models\AssemblyVote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Update the board list" (R8-20). The address sits behind `can:run-assembly`, `can:administer` and the fresh password check, in that
 * order, so a wrong role gets 403 and never sees the password page. The preview (GET) reads and changes nothing. The application (POST)
 * takes the chosen elections and the fingerprint of the preview; `BoardUpdate` locks and checks everything again. Votes are read only
 * through the assembly, so a vote of another assembly is a refusal and never a page.
 */
class AssemblyBoardController extends Controller
{
    private const BAD_ANSWER = 'Choose one of the offered answers.';

    public function show(Request $request, Assembly $assembly, BoardUpdate $update): View
    {
        $elections = $assembly->status === Assembly::ENDED
            ? $assembly->votes()->electsPeople()->where('status', AssemblyVote::CONFIRMED)->get()
            : collect();
        $use = $this->use($request);
        if ($use === null) {
            // Without a choice in the address, the election form preselects what each election was made for.
            $set = $elections->filter(fn (AssemblyVote $e) => in_array($e->board_part, [BoardUpdate::WHOLE, BoardUpdate::CHAIR1, BoardUpdate::CHAIR2], true));
            $preset = $set->mapWithKeys(fn (AssemblyVote $e) => [$e->id => $e->board_part])->all();
        }
        $refusal = null;
        $plan = null;
        if (is_string($use)) {
            $refusal = $use;
            $use = null;
        } elseif ($use !== null && $assembly->status === Assembly::ENDED) {
            $result = $update->plan($assembly, $use);
            is_string($result) ? $refusal = $result : $plan = $result;
        }

        return view('admin.assembly.board', [
            'assembly' => $assembly,
            'elections' => $elections,
            'use' => $use ?? $preset ?? [],
            'plan' => $plan instanceof BoardPlan ? $plan : null,
            'refusal' => $refusal,
            'notEnded' => $assembly->status !== Assembly::ENDED,
        ]);
    }

    public function apply(Request $request, Assembly $assembly, BoardUpdate $update): RedirectResponse
    {
        $use = $this->use($request);
        $fingerprint = $request->input('fingerprint');
        if (! is_array($use) || ! is_string($fingerprint) || preg_match('/^[0-9a-f]{64}$/', $fingerprint) !== 1) {
            return redirect()->route('admin.assembly.board', $assembly)->withErrors(['board' => is_string($use) ? $use : BoardUpdate::CHANGED]);
        }

        $error = $update->apply($assembly, $use, $fingerprint, $request->user());
        if ($error !== null) {
            return redirect()->route('admin.assembly.board', [$assembly, 'use' => $use])->withErrors(['board' => $error]);
        }

        return redirect()->route('admin.assembly.edit', $assembly)->with('status', BoardUpdate::DONE);
    }

    /**
     * The chosen answers: vote id => answer. Null when the request holds none, a sentence when it holds something that is not an answer.
     *
     * @return array<int, string>|string|null
     */
    private function use(Request $request): array|string|null
    {
        $raw = $request->input('use');
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw) || count($raw) > 50) {
            return self::BAD_ANSWER;
        }
        $use = [];
        foreach ($raw as $id => $value) {
            if (! ctype_digit((string) $id) || ! is_string($value) || ! isset(BoardUpdate::CHOICES[$value])) {
                return self::BAD_ANSWER;
            }
            $use[(int) $id] = $value;
        }

        return $use;
    }
}
