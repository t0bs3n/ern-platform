<?php

namespace App\Http\Controllers\Admin;

use App\Content\LinkTeamMember;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeamMemberRequest;
use App\Members\MailingRecipients;
use App\Models\ContentLog;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\Input;
use App\Support\SeenStamp;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

/** Editors change the board and the volunteers on About Us (R1-04). Routes carry can:edit-content. */
class TeamMemberController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['group', 'name', 'affiliation', 'role_title', 'position', 'term_from', 'term_until'];

    public function create(): View
    {
        return view('admin.content.team-form', ['person' => new TeamMember(['group' => 'board'])]);
    }

    public function store(TeamMemberRequest $request): RedirectResponse
    {
        $person = new TeamMember($request->validated());
        $person->position ??= (int) TeamMember::where('group', $person->group)->max('position') + 10;
        DB::transaction(function () use ($person, $request) {
            $person->save();
            ContentLog::write(ContentLog::KIND_PERSON, ContentLog::CREATED, $request->user()->id, $person->id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$person->name);
    }

    public function edit(Request $request, TeamMember $person): View
    {
        $person->load('account');
        $q = Str::limit(trim(Input::text($request->query('q', ''))), 100, '');

        return view('admin.content.team-form', [
            'person' => $person,
            'q' => $q,
            'hits' => $q !== '' && ! $person->isLinked() ? $this->search($q) : null,
        ]);
    }

    public function update(TeamMemberRequest $request, TeamMember $person): RedirectResponse
    {
        $old = $person->position;
        $data = $request->validated();
        $person->load('account');
        // While linked, the name and the institution come from the profile: what is posted for them is ignored (R8-18).
        if ($person->isLinked()) {
            unset($data['name'], $data['affiliation']);
            $person->name = Str::limit($person->account->full_name, 120, '');
        }
        $person->fill($data);
        $person->position ??= $old;
        DB::transaction(function () use ($person, $request) {
            SeenStamp::checkStored($request, $person, self::FORM_COLUMNS);
            $person->save();
            ContentLog::write(ContentLog::KIND_PERSON, ContentLog::EDITED, $request->user()->id, $person->id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Saved: '.$person->name);
    }

    /** An editor links the entry to a current member (R8-18). The id comes from the search; anything else is refused alike. */
    public function link(Request $request, TeamMember $person, LinkTeamMember $links): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        $id = filter_var($request->input('user_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $error = $links->link($person, $id === false ? null : $id, $request->user());
        if ($error !== null) {
            return redirect()->route('admin.content.people.edit', $person)->withErrors(['user_id' => $error]);
        }

        return redirect()->route('admin.content.people.edit', $person)->with('status', "Linked. Name and institution now come from the member's profile.");
    }

    public function unlink(Request $request, TeamMember $person, LinkTeamMember $links): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        $links->unlink($person, $request->user());

        return redirect()->route('admin.content.people.edit', $person)->with('status', 'Unlinked. The name stays as it is now; add the institution if it should show.');
    }

    /**
     * Current members whose name holds every word of the search (the same rule as the attendance list of R8-10). At most 10.
     *
     * @return Collection<int, User>
     */
    private function search(string $q): Collection
    {
        $query = (new MailingRecipients)->query();
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%'.addcslashes($word, '\\%_').'%';
            $query->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like));
        }

        return $query->select(['id', 'first_name', 'last_name'])->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(10)->get();
    }

    public function destroy(Request $request, TeamMember $person, LinkTeamMember $links): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        $shown = $person->shownName();
        DB::transaction(function () use ($person, $request, $links) {
            $id = $person->id;
            // A linked entry is unlinked first, so the member's photo switch and the log stay right.
            $links->unlink($person, $request->user());
            $person->delete();
            ContentLog::write(ContentLog::KIND_PERSON, ContentLog::DELETED, $request->user()->id, $id);
        });

        return redirect()->route('admin.tab', 'content')->with('status', 'Removed from About Us: '.$shown);
    }
}
