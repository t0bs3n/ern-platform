<?php

namespace App\Http\Controllers\Admin;

use App\Admin\Attention;
use App\Atlas\BuildStatus;
use App\Backup\BackupCopy;
use App\Backup\NewestBackup;
use App\Calendar\EventCalendar;
use App\Http\Controllers\Controller;
use App\Models\RestoreRoleDifference;
use App\Models\SystemValue;
use App\Support\DatabaseClock;
use App\Support\FormMailCap;
use App\Support\PhpLimits;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

/**
 * The admin area frame (R0-08). Every route sits in the `admin` middleware group
 * (signed in, a role beyond member); each tab checks its own gates on top.
 */
class AdminAreaController extends Controller
{
    /**
     * The tabs in mockup order: key => [label, gates of which one must pass].
     * Conference is open to the conference team, reviewers and the final editor.
     *
     * @var array<string, array{string, list<string>}>
     */
    public const TABS = [
        'overview' => ['Overview', ['open-admin-area']],
        'members' => ['Members', ['manage-members']],
        'assembly' => ['Assembly', ['run-assembly']],
        'conference' => ['Conference', ['manage-conference', 'review-submissions', 'decide-submissions']],
        'database' => ['Database', ['manage-database']],
        'teaching' => ['Teaching', ['manage-teaching']],
        'content' => ['Content', ['edit-content']],
        'system' => ['System', ['administer']],
    ];

    /**
     * The tabs the signed-in person may open, for the tab bar.
     *
     * @return array<string, array{string, list<string>}>
     */
    public static function visibleTabs(): array
    {
        return array_filter(self::TABS, fn (array $definition) => Gate::any($definition[1]));
    }

    public function overview(): View
    {
        return $this->tab('overview');
    }

    public function show(string $tab): View
    {
        abort_unless(array_key_exists($tab, self::TABS) && $tab !== 'overview', 404);

        return $this->tab($tab);
    }

    private function tab(string $tab): View
    {
        abort_unless(Gate::any(self::TABS[$tab][1]), 403);

        $data = ['tab' => $tab, 'label' => self::TABS[$tab][0]];

        if ($tab === 'overview') {
            $attention = app(Attention::class);
            $data['attention'] = $attention->forCurrentUser();
            $data['tiles'] = $attention->tilesForCurrentUser();
            $data['comingUp'] = app(EventCalendar::class)->upcoming()->take(4)->values();
        }

        if ($tab === 'system') {
            $data['version'] = (string) config('ern.version');
            $data['environment'] = app()->environment();
            $data['lastScheduledRun'] = SystemValue::time(SystemValue::LAST_SCHEDULED_RUN);
            // Shown to the admin so the proxy setting can be checked (R1-22). Never logged or stored.
            $data['address'] = (string) request()->ip();
            // The last restore (R1-32): when, which file, and the members whose rights differ from before.
            $data['lastRestoreAt'] = SystemValue::time(SystemValue::LAST_RESTORE_AT);
            $data['lastRestoreFile'] = (string) SystemValue::query()->find(SystemValue::LAST_RESTORE_FILE)?->value;
            $data['lastRestoreReapplied'] = (string) SystemValue::query()->find(SystemValue::LAST_RESTORE_REAPPLIED)?->value;
            // The newest complete backup, read from the files (R1-39). The warning shows on this page only.
            $backups = app(NewestBackup::class);
            $data['newestBackup'] = $backups->at();
            $data['backupOverdue'] = $backups->isOverdue($data['newestBackup'], true);
            // The encrypted copy and its transfer (R1-34): times, the key's fingerprint and fixed problem sentences. Never the address.
            $data['backupCopy'] = BackupCopy::status();
            // Whether the database connection runs in UTC (R1-60). Bind another DatabaseClock in a test to set the clocks.
            $data['databaseClock'] = app(DatabaseClock::class)->status();
            // The e-mails that anybody can set off with a form, against their daily cap (R1-45).
            $data['formMails'] = FormMailCap::sentToday().' of '.FormMailCap::cap();
            // The generated files of the atlas (R9-15).
            $data['atlas'] = BuildStatus::sentence();
            // The PHP limits in effect for this web request (R4-38). Bind another PhpLimits in a test to set the values.
            $data['phpLimits'] = app(PhpLimits::class)->rows();
            $data['roleDifferences'] = RestoreRoleDifference::with('member')->orderBy('member_id')->get();
        }

        return view('admin.tab', $data);
    }
}
