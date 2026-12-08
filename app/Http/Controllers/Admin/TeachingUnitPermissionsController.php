<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeachingPermissionsRequest;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Teaching\UnitDraft;
use App\Teaching\UnitPermissions;
use App\Teaching\UnitSlides;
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

        $result = DB::transaction(function () use ($unit, $actor, $isAdmin, $stamp, $date, $wanted): array {
            $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            if (UnitDraft::isWithheld($locked)) {
                return ['errors' => ['permissions' => WithheldTalks::MESSAGE], 'stale' => false];
            }
            if (! hash_equals(UnitPermissions::fingerprint($locked), $stamp)) {
                return ['errors' => ['permissions' => UnitPermissions::STALE], 'stale' => true];
            }

            $result = UnitPermissions::change($locked, $wanted, is_string($date) ? $date : null, $isAdmin);
            if ($result['errors'] === []) {
                TeachingLog::write(TeachingLog::PERMISSIONS, $actor, $locked->id, null, $result['detail']);
            }

            return $result + ['stale' => false];
        });

        if ($result['errors'] !== []) {
            // After a stale form the page shows what is stored, never the old input.
            $back = $back->withErrors($result['errors']);

            return $result['stale'] ? $back : $back->withInput($request->only([...array_keys($wanted), 'permissions_paper_date', 'permissions_stamp']));
        }

        // After the commit, so that a file is never deleted for a change that was rolled back.
        UnitSlides::deleteFiles($result['files']);

        return $back->with('status', $result['recordingTakenAway'] ? UnitPermissions::RECORDING_OFFLINE : UnitPermissions::SAVED);
    }
}
