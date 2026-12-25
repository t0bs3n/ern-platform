<?php

namespace App\Http\Controllers\Admin;

use App\Conference\SubmissionConflicts;
use App\Http\Controllers\Controller;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\TeamSignIn;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The Logs list on the System tab (R1-39): read-only, admins only (route middleware `can:administer`).
 * Four separate lists, newest first, 50 a page. Rows are never changed, so the id order is the time order.
 */
class LogsController extends Controller
{
    /** The log words of the address: /admin/system/logs/{log}. */
    public const LOGS = ['members', 'database', 'content', 'sign-ins'];

    private const PERSON = 'id,first_name,last_name,membership_ended_at';

    public function index(Request $request, string $log): View
    {
        abort_unless(in_array($log, self::LOGS, true), 404);

        $lines = match ($log) {
            'members' => MemberAdminLog::with(['actor:'.self::PERSON, 'member:'.self::PERSON]),
            'database' => DatabaseLog::with(['actor:'.self::PERSON, 'publication:id']),
            'content' => $this->contentLog($request->user()),
            // The network value is never selected: it is personal data and nobody needs to read it.
            'sign-ins' => TeamSignIn::select(['id', 'member_id', 'created_at'])->with('member:'.self::PERSON),
        };

        return view('admin.system.logs', [
            'tab' => 'system',
            'log' => $log,
            'lines' => $lines->orderByDesc('id')->paginate(50),
        ]);
    }

    /**
     * The content log without the lines about the admin's own submissions, or those with their declared conflict (R5-43): they name the reviewers and show that a decision
     * exists before it is sent. Nobody handles their own submission, admins included (release 5, R5-41).
     *
     * @return Builder<ContentLog>
     */
    private function contentLog(User $admin): Builder
    {
        return ContentLog::with('actor:'.self::PERSON)->where(fn (Builder $query) => $query
            ->where('kind', '!=', ContentLog::KIND_SUBMISSION)
            // The item of this one line is a count, not a submission.
            ->orWhere('action', ContentLog::DELETED_BY_RULE)
            // The item of the download is the conference (R1-86).
            ->orWhere('action', ContentLog::EXPORTED)
            ->orWhereNotIn('item_id', SubmissionConflicts::hiddenFrom($admin)->select('id')));
    }
}
