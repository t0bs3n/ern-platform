<?php

namespace App\Http\Controllers\Admin;

use App\Assembly\ApplyMakeOrdinary;
use App\Assembly\BoardUpdate;
use App\Assembly\Confirm;
use App\Assembly\VoteControl;
use App\Assembly\VoteSetup;
use App\Assembly\VoteTopic;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssemblyVoteRequest;
use App\Members\MailingRecipients;
use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The votes of a General Assembly in the Assembly tab (R8-12). Every route sits behind `can:run-assembly` and the bindings are
 * scoped, so a vote of another assembly and a candidate of another vote answer 404. The work is done by `VoteSetup` (drafts) and
 * `VoteControl` (open, close, cancel) and `Confirm` (confirm a result, record an acceptance). While a vote is open these pages show "N of M have voted"
 * and nothing about choices: no count per answer or candidate, no name of a voter, and `Tally` is never called here. The counts of a closed or confirmed vote
 * are read from the stored columns (R8-14).
 */
class AssemblyVoteController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['title', 'topic', 'places', 'board_part'];

    public const MAX_HITS = 20;

    private const SEARCHES = ['subject', 'candidate', 'left-out'];

    public function create(Request $request, Assembly $assembly): View|RedirectResponse
    {
        $kind = $request->query('kind', AssemblyVote::QUESTION);
        abort_unless(in_array($kind, [AssemblyVote::QUESTION, AssemblyVote::ELECTION], true), 404);
        if (! in_array($assembly->status, [Assembly::INVITED, Assembly::OPEN], true)) {
            return $this->back($assembly)->withErrors(['assembly' => VoteSetup::NOT_PREPARABLE]);
        }

        return view('admin.assembly.vote', $this->data($assembly, null, (string) $kind));
    }

    public function store(AssemblyVoteRequest $request, Assembly $assembly, VoteSetup $setup): RedirectResponse
    {
        $result = $setup->create($assembly, $request->kind(), $request->values());
        if (is_string($result)) {
            return redirect()->route('admin.assembly.votes.create', [$assembly, 'kind' => $request->kind()])->withInput()->withErrors(['vote' => $result]);
        }

        return redirect()->route('admin.assembly.votes.edit', [$assembly, $result])->with('status', 'Vote saved.');
    }

    public function edit(Request $request, Assembly $assembly, AssemblyVote $vote, VoteControl $control): View
    {
        return view('admin.assembly.vote', array_merge($this->data($assembly, $vote, (string) $vote->kind), $this->search($request, $assembly, $vote), [
            'progress' => $vote->isOpen() || $vote->status === AssemblyVote::CLOSED ? $control->progress($vote) : null,
            'entitledNow' => $vote->isDraft() && $assembly->isOpen() ? $control->entitled($vote) : null,
            'apply' => $vote->topic === VoteTopic::MakeOrdinary->value && ! $vote->isElection() && $vote->hasResult()
                ? ['refusal' => ApplyMakeOrdinary::refusal($vote, $vote->subject, $assembly), 'subject' => $vote->subject]
                : null,
        ]));
    }

    public function update(AssemblyVoteRequest $request, Assembly $assembly, AssemblyVote $vote, VoteSetup $setup): RedirectResponse
    {
        $unchanged = fn (AssemblyVote $draft) => SeenStamp::check($request, $draft, self::FORM_COLUMNS);

        return $this->answer($assembly, $vote, $setup->update($assembly, $vote, $request->values(), $unchanged), 'Vote saved.', true);
    }

    public function subject(Request $request, Assembly $assembly, AssemblyVote $vote, VoteSetup $setup): RedirectResponse
    {
        $raw = $request->input('member');
        $empty = $raw === null || $raw === '';
        $id = $empty ? null : $this->id($raw);
        $error = ! $empty && $id === null ? VoteTopic::NOT_A_MEMBER : $setup->setSubject($assembly, $vote, $id);

        return $this->answer($assembly, $vote, $error, $id === null ? 'The member was removed from the vote.' : 'Vote saved.');
    }

    public function addCandidate(Request $request, Assembly $assembly, AssemblyVote $vote, VoteSetup $setup): RedirectResponse
    {
        $id = $this->id($request->input('member'));

        return $this->answer($assembly, $vote, $id === null ? VoteSetup::NOT_ELECTABLE : $setup->addCandidate($assembly, $vote, $id), 'Vote saved.');
    }

    public function removeCandidate(Assembly $assembly, AssemblyVote $vote, AssemblyCandidate $candidate, VoteSetup $setup): RedirectResponse
    {
        return $this->answer($assembly, $vote, $setup->removeCandidate($assembly, $vote, $candidate->id), 'Vote saved.');
    }

    public function leaveOut(Request $request, Assembly $assembly, AssemblyVote $vote, VoteSetup $setup): RedirectResponse
    {
        $id = $this->id($request->input('member'));

        return $this->answer($assembly, $vote, $id === null ? VoteTopic::NOT_A_MEMBER : $setup->leaveOut($assembly, $vote, $id), 'Vote saved.');
    }

    public function takeBack(Assembly $assembly, AssemblyVote $vote, int $member, VoteSetup $setup): RedirectResponse
    {
        return $this->answer($assembly, $vote, $setup->takeBack($assembly, $vote, $member), 'Vote saved.');
    }

    public function open(Request $request, Assembly $assembly, AssemblyVote $vote, VoteControl $control): RedirectResponse
    {
        return $this->answer($assembly, $vote, $control->open($assembly, $vote, $request->user()), 'The vote is open.');
    }

    public function close(Request $request, Assembly $assembly, AssemblyVote $vote, VoteControl $control): RedirectResponse
    {
        return $this->answer($assembly, $vote, $control->close($assembly, $vote, $request->user()), 'The vote is closed.');
    }

    /** The page "Confirm this result?" (behind the fresh password check). */
    public function confirmPage(Assembly $assembly, AssemblyVote $vote): View|RedirectResponse
    {
        if (! $vote->isClosed()) {
            return $this->answer($assembly, $vote, AssemblyVote::NOT_CLOSED, '');
        }

        return view('admin.assembly.vote-confirm', ['assembly' => $assembly, 'vote' => $vote, 'candidates' => $vote->candidates()->get()]);
    }

    public function confirm(Request $request, Assembly $assembly, AssemblyVote $vote, Confirm $confirm): RedirectResponse
    {
        return $this->answer($assembly, $vote, $confirm->confirm($assembly, $vote, $request->user()), 'The result is confirmed.');
    }

    /** "Make <name> an ordinary member" (R8-16): the member is the subject of the vote, never read from the form. */
    public function apply(Request $request, Assembly $assembly, AssemblyVote $vote, ApplyMakeOrdinary $apply): RedirectResponse
    {
        $name = $vote->subject()->first()?->full_name ?? '';
        $error = $apply->apply($assembly, $vote, $request->user());

        return $this->answer($assembly, $vote, $error, $name.' is now an ordinary member.');
    }

    /** "Accepted the election": a ticked box sets the mark, an empty one removes it. */
    public function accepted(Request $request, Assembly $assembly, AssemblyVote $vote, AssemblyCandidate $candidate, Confirm $confirm): RedirectResponse
    {
        return $this->answer($assembly, $vote, $confirm->accept($assembly, $vote, $candidate, $request->boolean('accepted'), $request->user()), 'Saved.');
    }

    public function confirmCancel(Assembly $assembly, AssemblyVote $vote): View|RedirectResponse
    {
        if (! in_array($vote->status, [AssemblyVote::DRAFT, AssemblyVote::OPEN], true)) {
            return $this->answer($assembly, $vote, VoteControl::CANNOT_CANCEL, '');
        }

        return view('admin.assembly.vote-cancel', ['assembly' => $assembly, 'vote' => $vote]);
    }

    public function cancel(Request $request, Assembly $assembly, AssemblyVote $vote, VoteControl $control): RedirectResponse
    {
        return $this->answer($assembly, $vote, $control->cancel($assembly, $vote, $request->user()), 'The vote was canceled.');
    }

    private function back(Assembly $assembly): RedirectResponse
    {
        return redirect()->route('admin.assembly.edit', $assembly);
    }

    /** The redirect after an action: back to the vote page with the message or the refusal. */
    private function answer(Assembly $assembly, AssemblyVote $vote, ?string $error, string $done, bool $withInput = false): RedirectResponse
    {
        $to = redirect()->route('admin.assembly.votes.edit', [$assembly, $vote]);
        if ($error === null) {
            return $to->with('status', $done);
        }

        return ($withInput ? $to->withInput() : $to)->withErrors(['vote' => $error]);
    }

    /** A member number from a form: digits only, or null. */
    private function id(mixed $value): ?int
    {
        return (is_int($value) || is_string($value)) && preg_match('/^\d{1,18}$/', (string) $value) === 1 ? (int) $value : null;
    }

    /** @return array<string, mixed> */
    private function data(Assembly $assembly, ?AssemblyVote $vote, string $kind): array
    {
        return [
            'assembly' => $assembly,
            'vote' => $vote,
            'kind' => $kind,
            'topics' => VoteTopic::offeredFor($assembly),
            'subject' => $vote?->subject,
            'candidates' => $vote === null ? collect() : $vote->candidates()->get(),
            'leftOut' => $vote === null ? collect() : User::query()
                ->whereIn('id', AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->where('board', false)->select('user_id'))
                ->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get(),
            'boardOut' => $this->boardOut($vote),
            'boardUnlinked' => $vote !== null && $vote->isDraft() && VoteTopic::fromVote($vote->topic)?->leavesOutBoard()
                ? TeamMember::query()->currentBoard(TeamMember::today())->whereNull('user_id')->get()->map(fn (TeamMember $entry) => $entry->name)->all()
                : [],
            'progress' => null,
            'entitledNow' => null,
            ...$this->boardWarning($assembly, $vote),
            'apply' => null,
            'q' => '',
            'for' => '',
            'hits' => collect(),
        ];
    }

    /**
     * The warning on the draft of a 1st Chair or 2nd Chair election (R8-37): no confirmed election of the whole board yet, or candidates
     * who were not elected to the board in one. A warning only, never a block. Accounts decide, never names.
     *
     * @return array{noWholeBoard: bool, notOnBoard: list<string>}
     */
    private function boardWarning(Assembly $assembly, ?AssemblyVote $vote): array
    {
        $none = ['noWholeBoard' => false, 'notOnBoard' => []];
        if ($vote === null || ! $vote->isDraft() || ! $vote->isElection() || ! in_array($vote->board_part, [BoardUpdate::CHAIR1, BoardUpdate::CHAIR2], true)) {
            return $none;
        }
        $wholeIds = AssemblyVote::query()->where('assembly_id', $assembly->id)->where('board_part', BoardUpdate::WHOLE)
            ->where('status', AssemblyVote::CONFIRMED)->electsPeople()->pluck('id')->all();
        if ($wholeIds === []) {
            return ['noWholeBoard' => true, 'notOnBoard' => []];
        }
        $elected = AssemblyCandidate::query()->whereIn('vote_id', $wholeIds)->where('outcome', AssemblyCandidate::ELECTED)
            ->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $names = $vote->candidates()->get()
            ->filter(fn (AssemblyCandidate $candidate) => $candidate->user_id === null || ! in_array((int) $candidate->user_id, $elected, true))
            ->map(fn (AssemblyCandidate $candidate) => $candidate->name)->values()->all();

        return ['noWholeBoard' => false, 'notOnBoard' => $names];
    }

    /**
     * The names of the board members left out of a discharge vote: a draft shows the board in office now, a vote that was opened
     * shows who was fixed at opening. Linked entries show the account's name.
     *
     * @return list<string>
     */
    private function boardOut(?AssemblyVote $vote): array
    {
        if ($vote === null || ! VoteTopic::fromVote($vote->topic)?->leavesOutBoard()) {
            return [];
        }
        $ids = $vote->isDraft()
            ? VoteTopic::boardAccountIds()
            : AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->where('board', true)->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        return User::query()->whereIn('id', $ids)->orderBy('last_name')->orderBy('first_name')->orderBy('id')->get()
            ->map(fn (User $user) => $user->full_name)->all();
    }

    /** @return array{q: string, for: string, hits: Collection<int, User>} */
    private function search(Request $request, Assembly $assembly, AssemblyVote $vote): array
    {
        $raw = $request->query('q');
        $q = is_string($raw) ? mb_substr(trim($raw), 0, 100) : '';
        $for = $request->query('for');
        $for = is_string($for) && in_array($for, self::SEARCHES, true) ? $for : '';
        $hits = collect();
        if ($vote->isDraft() && $q !== '' && $for !== '') {
            $hits = $this->hits($vote, $for, $q);
        }

        return ['q' => $q, 'for' => $for, 'hits' => $hits];
    }

    /**
     * Current members whose name holds every word of the search, who fit the box that searched. At most MAX_HITS.
     *
     * @return Collection<int, User>
     */
    private function hits(AssemblyVote $vote, string $for, string $q): Collection
    {
        $query = (new MailingRecipients)->query();
        if ($for === 'subject') {
            if ($vote->topic === VoteTopic::MakeOrdinary->value) {
                $query->where('membership_kind', MembershipKind::Extraordinary->value);
            }
        } elseif ($for === 'candidate') {
            $query->where('membership_kind', MembershipKind::Ordinary->value)
                ->whereNotIn('id', $vote->candidates()->whereNotNull('user_id')->select('user_id'));
        } else {
            $query->whereNotIn('id', AssemblyVoteExclusion::query()->where('vote_id', $vote->id)->select('user_id'));
            if (VoteTopic::fromVote($vote->topic)?->leavesOutBoard()) {
                $query->whereNotIn('id', VoteTopic::boardAccountIds());
            }
            if ($vote->subject_user_id !== null) {
                $query->where('id', '!=', $vote->subject_user_id);
            }
        }
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%'.addcslashes($word, '\\%_').'%';
            $query->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like));
        }

        return $query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(self::MAX_HITS)->get();
    }
}
