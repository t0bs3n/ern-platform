<?php

namespace App\Conference;

use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractAgreement;
use App\Models\ContentLog;
use App\Teaching\ReapplyWithdrawals;
use App\Teaching\WithheldTalkException;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Applies the take-downs on abstracts again after a restore (R4-37, decided by Tobi on 13 December 2026). The backup
 * has the older state, so a recording whose presenters withdrew their agreement, or an abstract hidden on an author's
 * request, would be public again after the restore, and a deleted abstract would be back.
 *
 * The LAST line of an abstract decides, per part (the agreement; the visibility). It is applied only when it takes
 * something away (withdrawn, hidden) and lies at or after the backup time minus the margin. The restore never ticks an
 * agreement and never publishes: what was given after the backup is lost like any other change, and the team does it
 * again. A deleted line after the cut-off wins over the rest: the row is deleted again through the model.
 *
 * Every abstract is one transaction with the row locked. A row that is missing, or whose creation time differs from the
 * line (a database that started fresh), is left alone. Ids and counts only, no title, no name.
 */
final class ReapplyAbstractTakeDowns
{
    /**
     * @param  list<array{time: int, id: int, created: int, word: string}>  $entries  in record order
     * @return array{withdrawn: int, hidden: int, deleted: int}
     */
    public function __invoke(array $entries, CarbonInterface $backupTime): array
    {
        $from = CarbonImmutable::instance($backupTime)->subMinutes(ReapplyWithdrawals::MARGIN_MINUTES)->getTimestamp();

        // Per abstract (id and creation time): the last word of each part, and whether a delete came after the cut-off.
        $groups = [];
        foreach ($entries as $entry) {
            $key = $entry['id'].'-'.$entry['created'];
            $groups[$key] ??= ['id' => $entry['id'], 'created' => $entry['created'], 'agreement' => null, 'visibility' => null, 'deleted' => false];
            if ($entry['word'] === 'deleted') {
                $groups[$key]['deleted'] = $groups[$key]['deleted'] || $entry['time'] >= $from;

                continue;
            }
            $part = in_array($entry['word'], ['withdrawn', 'agreed'], true) ? 'agreement' : 'visibility';
            $groups[$key][$part] = ['word' => $entry['word'], 'time' => $entry['time']];
        }

        $counts = ['withdrawn' => 0, 'hidden' => 0, 'deleted' => 0];
        foreach ($groups as $group) {
            $takeAgreement = $group['agreement'] !== null && $group['agreement']['word'] === 'withdrawn' && $group['agreement']['time'] >= $from;
            $takeVisibility = $group['visibility'] !== null && $group['visibility']['word'] === 'hidden' && $group['visibility']['time'] >= $from;
            if (! $group['deleted'] && ! $takeAgreement && ! $takeVisibility) {
                continue;
            }
            try {
                $done = DB::transaction(fn (): array => $this->apply($group, $takeAgreement, $takeVisibility));
            } catch (WithheldTalkException) {
                // Cannot happen for a take-down (clearing is allowed). Kept as a guard: this abstract is skipped.
                continue;
            }
            foreach ($done as $name => $changed) {
                $counts[$name] += $changed ? 1 : 0;
            }
        }

        return $counts;
    }

    /**
     * @param  array{id: int, created: int, agreement: array{word: string, time: int}|null, visibility: array{word: string, time: int}|null, deleted: bool}  $group
     * @return array{withdrawn: bool, hidden: bool, deleted: bool}
     */
    private function apply(array $group, bool $takeAgreement, bool $takeVisibility): array
    {
        $done = ['withdrawn' => false, 'hidden' => false, 'deleted' => false];
        $row = ConferenceAbstract::query()->whereKey($group['id'])->lockForUpdate()->first();
        if ($row === null || (int) $row->created_at?->getTimestamp() !== $group['created']) {
            return $done;
        }

        if ($group['deleted']) {
            // Slot, agenda rows, claims and agreements go by their keys, as on the live site.
            $row->delete();
            ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::DELETED, null, $row->id);
            $done['deleted'] = true;

            return $done;
        }

        // The hide first: on a withheld title it empties the recording fields.
        if ($takeVisibility && $row->status !== ConferenceAbstract::HIDDEN) {
            AbstractTakeDown::hide($row);
            $row->save();
            ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::HIDDEN_AGAIN, null, $row->id);
            $done['hidden'] = true;
        }

        // A withheld title never carries an agreement (the hide has emptied the fields): no history row for it.
        if ($takeAgreement && ! $row->isWithheld() && $row->recording_agreed === true) {
            // Link, transcript, source and date stay, as on the live site: the team can tick again.
            $row->forceFill(['recording_agreed' => false])->save();
            $history = new ConferenceAbstractAgreement;
            $history->forceFill([
                'conference_abstract_id' => $row->id,
                'agreed' => false,
                'source' => null,
                'agreed_on' => null,
                'changed_by' => null,
                'created_at' => CarbonImmutable::createFromTimestampUTC($group['agreement']['time']),
            ])->save();
            ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::AGREEMENT_AGAIN, null, $row->id);
            $done['withdrawn'] = true;
        }

        return $done;
    }
}
