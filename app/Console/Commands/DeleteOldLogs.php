<?php

namespace App\Console\Commands;

use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use App\Models\MembershipDecision;
use App\Models\TeachingLog;
use App\Models\TeamSignIn;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Deletes log lines after their keeping period and technical log files after their days (R1-39).
 * The list of tables is fixed on purpose: nothing else is ever touched (not the backups, not
 * the erasure list). The record of a membership decision goes 3 years after the membership ended, or after a refusal (R1-72). `teaching_log` is on the list since R3-01. Reports numbers only.
 */
#[Signature('ern:delete-old-logs')]
#[Description('Delete log lines and technical log files after their keeping period')]
class DeleteOldLogs extends Command
{
    /** The framework's own default when the setting is missing or wrong (SEC-14). */
    private const DEFAULT_FILE_DAYS = 14;

    public function handle(): int
    {
        $members = MemberAdminLog::where('created_at', '<', now()->subYears(MemberAdminLog::KEEP_YEARS))->delete();
        $database = DatabaseLog::where('created_at', '<', now()->subYears(DatabaseLog::KEEP_YEARS))->delete();
        $content = ContentLog::where('created_at', '<', now()->subYears(ContentLog::KEEP_YEARS))->delete();
        $teaching = TeachingLog::where('created_at', '<', now()->subYears(TeachingLog::KEEP_YEARS))->delete();
        $signIns = TeamSignIn::where('created_at', '<', now()->subDays(TeamSignIn::KEEP_DAYS))->delete();
        $decisions = $this->deleteOldDecisions();
        $files = $this->deleteOldFiles();

        $this->info("Deleted {$members} line(s) of the members log, {$database} of the database log, {$content} of the content log, {$teaching} of the teaching log, {$signIns} sign-in(s), {$decisions} membership decision(s) and {$files} log file(s).");

        return self::SUCCESS;
    }

    /** An approval: while the membership lasts, plus 3 years. A refusal: 3 years. */
    private function deleteOldDecisions(): int
    {
        $limit = now()->subYears(MembershipDecision::KEEP_YEARS);

        return MembershipDecision::query()->where('decision', MembershipDecision::DECLINED)->where('created_at', '<', $limit)->delete()
            + MembershipDecision::query()->where('decision', MembershipDecision::APPROVED)
                ->whereIn('member_id', User::query()->where('membership_ended_at', '<', $limit)->select('id'))->delete();
    }

    /**
     * The daily driver of the framework keeps the newest N files, not N days. With rare errors a file
     * can be months old, so files older than the configured days are deleted here as well. Only files
     * named exactly <base>-YYYY-MM-DD.log in the configured log folder: never laravel.log, never a folder.
     */
    private function deleteOldFiles(): int
    {
        $path = (string) config('logging.channels.daily.path');
        if ($path === '') {
            return 0;
        }
        $folder = dirname($path);
        $base = basename($path, '.log');
        $days = (int) config('logging.channels.daily.max_files');
        if ($days < 1) {
            $days = self::DEFAULT_FILE_DAYS;
        }
        $limit = today()->subDays($days);
        $deleted = 0;

        foreach (glob($folder.'/'.$base.'-*.log') ?: [] as $file) {
            if (! is_file($file) || is_link($file)) {
                continue;
            }
            $name = basename($file);
            if (! preg_match('/^'.preg_quote($base, '/').'-(\d{4}-\d{2}-\d{2})\.log$/', $name, $m)) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $m[1]);
            if ($date === false || $date->format('Y-m-d') !== $m[1]) {
                continue;
            }
            if ($date < $limit->toDateTimeImmutable() && @unlink($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }
}
