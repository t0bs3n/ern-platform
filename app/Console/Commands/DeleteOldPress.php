<?php

namespace App\Console\Commands;

use App\Models\ContentLog;
use App\Models\PressItem;
use App\Press\PressRetention;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes press headlines that ran out of their keeping period (R6-09, see `App\Press\PressRetention`). The ids are collected in
 * chunks and each chunk is deleted by one statement that repeats the rule, so a headline an editor showed in between stays. A chunk
 * that fails is logged with the status word and the class of the error only (never the message: it could hold bound values) and
 * the run goes on. One `deleted_by_rule` line holds the total (no actor), only when something was deleted. The output holds
 * counts only: no title, link, source or id.
 */
#[Signature('ern:delete-old-press')]
#[Description('Delete press headlines that ran out of their keeping period')]
class DeleteOldPress extends Command
{
    public function handle(): int
    {
        $now = CarbonImmutable::now('UTC');
        $counts = [PressItem::WAITING => 0, PressItem::LEFT_OUT => 0, PressItem::SHOWN => 0];
        $failed = 0;

        foreach (array_keys($counts) as $status) {
            PressRetention::dueQuery($status, $now)->select('id')->orderBy('id')->chunkById(500, function ($rows) use ($status, $now, &$counts, &$failed): void {
                $ids = $rows->pluck('id')->all();
                try {
                    $counts[$status] += PressRetention::dueQuery($status, $now)->whereIn('id', $ids)->delete();
                } catch (Throwable $e) {
                    Log::warning('Deleting old press headlines failed.', ['status' => $status, 'error' => class_basename($e)]);
                    $failed++;
                }
            });
        }

        $total = array_sum($counts);
        if ($total > 0) {
            ContentLog::write(ContentLog::KIND_PRESS, ContentLog::DELETED_BY_RULE, null, $total);
        }

        $this->info("Deleted {$total} old press headline(s): {$counts[PressItem::WAITING]} waiting, {$counts[PressItem::LEFT_OUT]} left out or taken down, {$counts[PressItem::SHOWN]} shown.");
        if ($failed > 0) {
            $this->error("{$failed} group(s) of headlines could not be deleted. The technical log names the error.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
