<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeachingPermissionsRequest;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Teaching\PermissionTexts;
use App\Teaching\ProposalFiles;
use App\Teaching\ProposalNews;
use App\Teaching\SpeakerPermissions;
use App\Teaching\UnitDraft;
use App\Teaching\UnitPermissions;
use App\Teaching\UnitSlides;
use App\Teaching\WithdrawalRecord;
use App\Teaching\WithheldTalks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * "Save the permissions" in the editor (R3-05). The change takes effect at once and is not part of the draft.
 * Every decision is made on the locked row. Giving a permission back after the speaker withdrew it online
 * is for admins only, and only with a paper date after the withdrawal (security review P3).
 */
class TeachingUnitPermissionsController extends Controller
{
    public function update(TeachingPermissionsRequest $request, TeachingUnit $unit): RedirectResponse
    {
        $back = redirect()->to(route('admin.teaching.units.edit', $unit).'#permissions');
        $actor = $request->user()->id;
        $isAdmin = Gate::allows('administer');
        $stamp = (string) $request->validated('permissions_stamp');
        $date = $request->validated('permissions_paper_date');
        $wanted = $request->wanted();

        // Read before the transaction, so that the proposal is locked first, then the unit (the speaker's save uses the same order).
        $proposalId = $unit->lecture_proposal_id === null ? null : (int) $unit->lecture_proposal_id;

        $result = DB::transaction(function () use ($unit, $actor, $isAdmin, $stamp, $date, $wanted, $proposalId): array {
            $proposal = $proposalId === null ? null : LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->first();
            $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            if ((int) $locked->lecture_proposal_id !== (int) $proposalId) {
                return ['errors' => ['permissions' => UnitPermissions::STALE], 'stale' => true];
            }
            if (UnitDraft::isWithheld($locked)) {
                return ['errors' => ['permissions' => WithheldTalks::MESSAGE], 'stale' => false];
            }
            if (! hash_equals(UnitPermissions::fingerprint($locked), $stamp)) {
                return ['errors' => ['permissions' => UnitPermissions::STALE], 'stale' => true];
            }

            // Did the lecture team give something that was not given before, after the speaker withdrew online?
            $gives = false;
            foreach (array_keys(PermissionTexts::LABELS) as $key) {
                $gives = $gives || (($wanted[$key] ?? false) === true && $locked->getAttribute($key) !== true);
            }
            $afterWithdrawal = $locked->permission_withdrawn_at !== null;

            $result = UnitPermissions::change($locked, $wanted, is_string($date) ? $date : null, $isAdmin);
            if ($result['errors'] !== []) {
                return $result + ['stale' => false];
            }

            $withdrawals = [];
            foreach ($result['taken'] as $key) {
                $withdrawals[] = ['unit', (int) $locked->id, (int) $locked->created_at?->getTimestamp(), WithdrawalRecord::WORDS[$key], 'team'];
            }
            $proposalFiles = [];
            if ($proposal !== null) {
                $before = [];
                foreach (SpeakerPermissions::FLAGS as $key => $column) {
                    $before[$key] = $proposal->getAttribute($column) === true;
                }
                $proposalFiles = SpeakerPermissions::mirrorFromUnit($proposal, $locked);
                foreach (SpeakerPermissions::FLAGS as $key => $column) {
                    if ($before[$key] && $proposal->getAttribute($column) !== true) {
                        $withdrawals[] = ['proposal', (int) $proposal->id, (int) $proposal->created_at?->getTimestamp(), WithdrawalRecord::WORDS[$key], 'team'];
                    }
                }
            }
            TeachingLog::write(TeachingLog::PERMISSIONS, $actor, $locked->id, $proposal?->id, $result['detail']);

            return $result + ['stale' => false, 'proposalFiles' => $proposalFiles, 'withdrawals' => $withdrawals, 'notify' => $proposal !== null && $gives && $afterWithdrawal ? $proposal->id : null];
        });

        if ($result['errors'] !== []) {
            // After a stale form the page shows what is stored, never the old input.
            $back = $back->withErrors($result['errors']);

            return $result['stale'] ? $back : $back->withInput($request->only([...array_keys($wanted), 'permissions_paper_date', 'permissions_stamp']));
        }

        // After the commit, so that a file is never deleted and a line never written for a change that was rolled back.
        WithdrawalRecord::appendSafely($result['withdrawals']);
        UnitSlides::deleteFiles($result['files']);
        ProposalFiles::deleteFiles($result['proposalFiles']);

        $status = $result['recordingTakenAway'] ? UnitPermissions::RECORDING_OFFLINE : UnitPermissions::SAVED;
        if ($result['notify'] !== null) {
            // The speaker's own link keeps working: the notice holds no link and renews nothing (decision of 8 December 2026).
            $sent = ProposalNews::send($result['notify'], 'paper_permission');
            TeachingLog::write(TeachingLog::PAPER_NOTICE, $actor, $unit->id, $result['notify'], $sent ? 'sent' : 'failed');
            if (! $sent) {
                $status .= ' The e-mail could not be sent.';
            }
        }

        return $back->with('status', $status);
    }
}
