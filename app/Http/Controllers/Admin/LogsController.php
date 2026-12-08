<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\TeamSignIn;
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

    public function index(string $log): View
    {
        abort_unless(in_array($log, self::LOGS, true), 404);

        $lines = match ($log) {
            'members' => MemberAdminLog::with(['actor:'.self::PERSON, 'member:'.self::PERSON]),
            'database' => DatabaseLog::with(['actor:'.self::PERSON, 'publication:id']),
            'content' => ContentLog::with('actor:'.self::PERSON),
            // The network value is never selected: it is personal data and nobody needs to read it.
            'sign-ins' => TeamSignIn::select(['id', 'member_id', 'created_at'])->with('member:'.self::PERSON),
        };

        return view('admin.system.logs', [
            'tab' => 'system',
            'log' => $log,
            'lines' => $lines->orderByDesc('id')->paginate(50),
        ]);
    }
}
