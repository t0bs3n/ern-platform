<?php

namespace App\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Applies the record of withdrawn permissions again after a restore (R3-32). The backup has the older state, so a
 * permission that a speaker or the lecture team withdrew after the backup would be back, and a unit could be public
 * again. Only withdrawals are applied: nothing is given back, nothing else is deleted.
 *
 * Every group (one proposal and its unit, or one unit alone) is one transaction. Lock order: the proposal, then its
 * unit, as everywhere else. A row that is missing, or whose creation time differs from the line (a database that
 * started fresh), is left alone. A unit with a withheld title is never saved (the model refuses it), as on the live
 * site. Files are deleted after the commit, and only the slides files that the cleared columns pointed to.
 */
final class ReapplyWithdrawals
{
    /** The moment of a backup is taken just before its commit state: lines this much earlier still count. */
    public const MARGIN_MINUTES = 5;

    private const PROPOSAL_COLUMNS = [
        'rec' => 'perm_recording',
        'share' => 'perm_slides_share',
        'adapt' => 'perm_slides_adapt',
    ];

    private const UNIT_COLUMNS = [
        'rec' => 'permission_recording',
        'share' => 'permission_slides_share',
        'adapt' => 'permission_slides_adapt',
    ];

    /**
     * @param  list<array{time: int, kind: string, id: int, created: int, permission: string, by: string}>  $entries
     * @return array{units: int, proposals: int}
     */
    public function __invoke(array $entries, CarbonInterface $backupTime): array
    {
        $from = CarbonImmutable::instance($backupTime)->subMinutes(self::MARGIN_MINUTES)->getTimestamp();
        $groups = [];
        foreach ($entries as $entry) {
            if ($entry['time'] < $from) {
                continue;
            }
            if ($entry['kind'] === 'proposal') {
                $groups['p'.$entry['id']][] = $entry;

                continue;
            }
            $unit = TeachingUnit::query()->whereKey($entry['id'])->first(['id', 'lecture_proposal_id', 'created_at']);
            if ($unit === null || (int) $unit->id !== $entry['id'] || (int) $unit->created_at?->getTimestamp() !== $entry['created']) {
                continue;
            }
            $groups[$unit->lecture_proposal_id === null ? 'u'.$unit->id : 'p'.$unit->lecture_proposal_id][] = $entry;
        }

        $counts = ['units' => 0, 'proposals' => 0];
        foreach ($groups as $key => $group) {
            $done = $this->applyGroup($key[0] === 'p' ? (int) substr($key, 1) : null, $group);
            $counts['units'] += $done['unit'] ? 1 : 0;
            $counts['proposals'] += $done['proposal'] ? 1 : 0;
            UnitSlides::deleteFiles($done['unitFiles']);
            ProposalFiles::deleteFiles($done['proposalFiles']);
        }

        return $counts;
    }

    /**
     * @param  list<array{time: int, kind: string, id: int, created: int, permission: string, by: string}>  $group
     * @return array{unit: bool, proposal: bool, unitFiles: list<string>, proposalFiles: list<string>}
     */
    private function applyGroup(?int $proposalId, array $group): array
    {
        return DB::transaction(function () use ($proposalId, $group): array {
            $result = ['unit' => false, 'proposal' => false, 'unitFiles' => [], 'proposalFiles' => []];

            $proposal = $proposalId === null ? null : LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->first();
            // The unit: the one linked to the proposal, or the one the lines name (a unit without a proposal).
            $unitId = null;
            if ($proposalId !== null) {
                $unitId = TeachingUnit::query()->where('lecture_proposal_id', $proposalId)->value('id');
            } else {
                foreach ($group as $entry) {
                    $unitId = $entry['id'];
                }
            }
            $unit = $unitId === null ? null : TeachingUnit::query()->whereKey($unitId)->lockForUpdate()->first();
            if ($unit !== null && $unit->lecture_proposal_id !== null && (int) $unit->lecture_proposal_id !== $proposalId) {
                $unit = null;
            }
            if ($unit !== null && UnitDraft::isWithheld($unit)) {
                $unit = null;
            }

            $proposalChanged = false;
            $unitChanged = false;
            foreach ($group as $entry) {
                $permission = $entry['permission'];
                $at = CarbonImmutable::createFromTimestampUTC($entry['time']);
                if ($entry['kind'] === 'proposal') {
                    if ($proposal === null || (int) $proposal->created_at?->getTimestamp() !== $entry['created']) {
                        continue;
                    }
                    $proposalChanged = $this->take($proposal, self::PROPOSAL_COLUMNS, $permission, $entry['by'], $at, $result['proposalFiles'], true) || $proposalChanged;
                    // The change follows to the linked unit, as the speaker's save does on the live site.
                    if ($unit !== null) {
                        $unitChanged = $this->take($unit, self::UNIT_COLUMNS, $permission, $entry['by'], $at, $result['unitFiles'], false) || $unitChanged;
                    }
                } else {
                    if ($unit === null || (int) $unit->id !== $entry['id'] || (int) $unit->created_at?->getTimestamp() !== $entry['created']) {
                        continue;
                    }
                    $unitChanged = $this->take($unit, self::UNIT_COLUMNS, $permission, $entry['by'], $at, $result['unitFiles'], false) || $unitChanged;
                }
            }

            // Clearing the slides can change a row although no flag changed: save whatever is different.
            if ($proposal?->isDirty()) {
                $proposal->save();
            }
            if ($unit?->isDirty()) {
                $unit->save();
            }
            if (($proposalChanged && $proposal !== null) || ($unitChanged && $unit !== null)) {
                $detail = $proposalChanged && $proposal !== null ? SpeakerPermissions::detail($proposal) : UnitPermissions::detail($unit);
                TeachingLog::write(TeachingLog::PERMISSIONS_AGAIN, null, $unit?->id, $proposal?->id, $detail);
            }
            $result['proposal'] = $proposalChanged && $proposal !== null;
            $result['unit'] = $unitChanged && $unit !== null;

            return $result;
        });
    }

    /**
     * Takes one permission away on a locked row (not saved here). Returns whether a flag changed. Taking sharing away
     * always takes adapting away and clears the slides, as the live site does.
     *
     * @param  array<string, string>  $columns
     * @param  list<string>  $files  collects the files to delete after the commit
     */
    private function take(LectureProposal|TeachingUnit $row, array $columns, string $permission, string $by, CarbonImmutable $at, array &$files, bool $isProposal): bool
    {
        $changed = false;
        $names = $permission === 'share' ? ['share', 'adapt'] : [$permission];
        foreach ($names as $name) {
            if ($row->getAttribute($columns[$name]) === true) {
                $row->forceFill([$columns[$name] => false]);
                $changed = true;
            }
        }
        if ($permission === 'share') {
            if ($isProposal) {
                if (is_string($row->slides_path) && $row->slides_path !== '') {
                    $files[] = $row->slides_path;
                }
                $row->forceFill(['slides_path' => null, 'slides_ext' => null, 'slides_uploaded_at' => null]);
            } else {
                array_push($files, ...UnitPermissions::dropSlides($row));
            }
        }
        // A withdrawal by the lecture team never sets the time (it does not on the live site either).
        if ($changed && $by === 'speaker') {
            $stored = $row->permission_withdrawn_at;
            if ($stored === null || $stored->lessThan($at)) {
                $row->forceFill(['permission_withdrawn_at' => $at]);
            }
        }

        return $changed;
    }
}
