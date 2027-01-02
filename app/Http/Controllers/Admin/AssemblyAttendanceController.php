<?php

namespace App\Http\Controllers\Admin;

use App\Assembly\AssemblyRecord;
use App\Assembly\Attendance;
use App\Http\Controllers\Controller;
use App\Members\MailingRecipients;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Starting and ending a General Assembly and its attendance list in the Assembly tab (R8-10). Every route sits behind
 * `can:run-assembly`. The work is done by `App\Assembly\Attendance`, which locks the assembly and reads its status inside the lock.
 * Nothing here touches votes.
 */
class AssemblyAttendanceController extends Controller
{
    public const MAX_HITS = 20;

    public function open(Request $request, Assembly $assembly, Attendance $attendance): RedirectResponse
    {
        $error = $attendance->open($assembly, $request->user());

        return $error === null
            ? redirect()->route('admin.assembly.edit', $assembly)->with('status', 'The assembly has started.')
            : redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => $error]);
    }

    public function end(Request $request, Assembly $assembly, Attendance $attendance): RedirectResponse
    {
        $error = $attendance->end($assembly, $request->user());

        return $error === null
            ? redirect()->route('admin.assembly.edit', $assembly)->with('status', 'The assembly has ended.')
            : redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => $error]);
    }

    public function show(Request $request, Assembly $assembly, Attendance $attendance): View
    {
        $raw = $request->query('q');
        $q = is_string($raw) ? mb_substr(trim($raw), 0, 100) : '';
        $hits = collect();
        if ($assembly->isOpen() && $q !== '') {
            $hits = $this->search($assembly, $q);
        }

        return view('admin.assembly.attendance', [
            'assembly' => $assembly,
            'rows' => AssemblyAttendance::query()->where('assembly_id', $assembly->id)->orderBy('name')->orderBy('id')->get(),
            'counts' => $attendance->counts($assembly),
            'madeOrdinary' => AssemblyRecord::madeOrdinary($assembly),
            'q' => $q,
            'hits' => $hits,
        ]);
    }

    public function add(Request $request, Assembly $assembly, Attendance $attendance): RedirectResponse
    {
        $id = $request->input('member');
        $member = (is_int($id) || is_string($id)) && preg_match('/^\d{1,18}$/', (string) $id) === 1 ? User::query()->find((int) $id) : null;
        $to = redirect()->route('admin.assembly.attendance', $assembly);
        if ($member === null) {
            return $to->withErrors(['attendance' => Attendance::CANNOT_ADD]);
        }
        $error = $attendance->checkIn($assembly, $member, $request->user());

        return $error === null
            ? $to->with('status', $member->full_name.' is on the attendance list.')
            : $to->withErrors(['attendance' => $error]);
    }

    public function remove(Request $request, Assembly $assembly, AssemblyAttendance $attendance, Attendance $list): RedirectResponse
    {
        abort_unless($attendance->assembly_id === $assembly->id, 404);
        $wasPresent = $attendance->left_at === null;
        $error = $list->leave($assembly, $attendance, $request->user());
        $to = redirect()->route('admin.assembly.attendance', $assembly);

        if ($error !== null) {
            return $to->withErrors(['attendance' => $error]);
        }

        return $to->with('status', $attendance->name.($wasPresent ? ' was removed from the attendance list.' : ' was not on the attendance list.'));
    }

    /**
     * Current members whose name holds every word of the search, who are not on the list now. At most MAX_HITS.
     *
     * @return Collection<int, User>
     */
    private function search(Assembly $assembly, string $q): Collection
    {
        $query = (new MailingRecipients)->query()
            ->whereNotIn('id', AssemblyAttendance::query()->where('assembly_id', $assembly->id)->whereNull('left_at')->whereNotNull('user_id')->select('user_id'));
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $like = '%'.addcslashes($word, '\\%_').'%';
            $query->where(fn ($w) => $w->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like));
        }

        return $query->orderBy('last_name')->orderBy('first_name')->orderBy('id')->limit(self::MAX_HITS)->get();
    }
}
