<?php

namespace App\Press;

use App\Models\ContentLog;
use App\Models\PressItem;
use App\Teaching\WithdrawalRecord;
use Illuminate\Support\Facades\DB;

/**
 * The editor's check of press headlines (R6-04). Every change runs in one transaction with the row locked and its status read again,
 * so two quick clicks or two editors change a headline once. A button that finds the headline in another state changes nothing and
 * writes nothing (Skipped). Taking a headline away never depends on its link. Callers check the role (can:edit-content) first.
 *
 * waiting or left_out -> shown ("Show to members"), waiting -> left_out ("Leave out"), shown -> left_out ("Take down").
 * A take-down also writes one line in the record file after the commit, so that a restore takes it down again (R6-10).
 */
class PressCheck
{
    public function show(int $id, int $editor): PressCheckOutcome
    {
        return DB::transaction(function () use ($id, $editor) {
            $item = PressItem::query()->with('source')->whereKey($id)->lockForUpdate()->first();
            if ($item === null) {
                return PressCheckOutcome::Missing;
            }
            if (! in_array($item->status, [PressItem::WAITING, PressItem::LEFT_OUT], true)) {
                return PressCheckOutcome::Skipped;
            }
            if ($item->safeUrl() === null) {
                return PressCheckOutcome::LinkRefused;
            }
            $this->decide($item, PressItem::SHOWN, $editor, ContentLog::PUBLISHED);

            return PressCheckOutcome::Done;
        });
    }

    public function leaveOut(int $id, int $editor): PressCheckOutcome
    {
        return DB::transaction(function () use ($id, $editor) {
            $item = PressItem::query()->whereKey($id)->lockForUpdate()->first();
            if ($item === null) {
                return PressCheckOutcome::Missing;
            }
            if ($item->status !== PressItem::WAITING) {
                return PressCheckOutcome::Skipped;
            }
            $this->decide($item, PressItem::LEFT_OUT, $editor, ContentLog::LEFT_OUT);

            return PressCheckOutcome::Done;
        });
    }

    public function takeDown(int $id, int $editor): PressCheckOutcome
    {
        $found = null;
        $outcome = DB::transaction(function () use ($id, $editor, &$found) {
            $item = PressItem::query()->whereKey($id)->lockForUpdate()->first();
            if ($item === null) {
                return PressCheckOutcome::Missing;
            }
            if ($item->status !== PressItem::SHOWN) {
                return PressCheckOutcome::Skipped;
            }
            $this->decide($item, PressItem::LEFT_OUT, $editor, ContentLog::HIDDEN);
            $found = $item->found_at?->getTimestamp();

            return PressCheckOutcome::Done;
        });
        if ($outcome === PressCheckOutcome::Done && $found !== null) {
            WithdrawalRecord::appendPressSafely([[$id, $found]]);
        }

        return $outcome;
    }

    /**
     * "Show all on this page": only the posted ids, only headlines still waiting, only with a link that passes the check.
     * A headline collected after the page was drawn is never in the list. The rest is skipped and counted.
     *
     * @param  list<int>  $ids  distinct ids
     * @return array{shown: int, skipped: int}
     */
    public function showMany(array $ids, int $editor): array
    {
        $ids = array_values(array_unique($ids));
        sort($ids);
        $shown = DB::transaction(function () use ($ids, $editor) {
            $count = 0;
            $items = PressItem::query()->with('source')->whereIn('id', $ids)->where('status', PressItem::WAITING)
                ->orderBy('id')->lockForUpdate()->get();
            foreach ($items as $item) {
                if ($item->safeUrl() === null) {
                    continue;
                }
                $this->decide($item, PressItem::SHOWN, $editor, ContentLog::PUBLISHED);
                $count++;
            }

            return $count;
        });

        return ['shown' => $shown, 'skipped' => count($ids) - $shown];
    }

    private function decide(PressItem $item, string $status, int $editor, string $action): void
    {
        $item->forceFill(['status' => $status, 'decided_by' => $editor, 'decided_at' => now()])->save();
        ContentLog::write(ContentLog::KIND_PRESS, $action, $editor, $item->id);
    }
}
