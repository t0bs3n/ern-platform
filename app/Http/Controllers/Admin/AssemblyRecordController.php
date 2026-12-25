<?php

namespace App\Http\Controllers\Admin;

use App\Assembly\AssemblyRecord;
use App\Assembly\SignedMinutes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MinutesUploadRequest;
use App\Http\Requests\Admin\RecordNamesRequest;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The record of a General Assembly in the Assembly tab (R8-15): the result sheet, the names of the chair and the minute taker,
 * and the signed minutes. Every route sits behind `can:run-assembly`. The status is read again under a row lock before anything
 * is saved. The minutes file is downloaded through the members' address (one download for everybody).
 */
class AssemblyRecordController extends Controller
{
    /** What the form of the names shows and saves (App\Support\SeenStamp). */
    public const NAME_COLUMNS = ['chair_name', 'minute_taker_name'];

    public const NO_SHEET = 'The result sheet exists once the assembly has started.';

    public const NAMES_TOO_EARLY = 'The names can be saved once the invitation has gone out.';

    public function sheet(Assembly $assembly): View|RedirectResponse
    {
        if (! in_array($assembly->status, [Assembly::OPEN, Assembly::ENDED], true)) {
            return redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => self::NO_SHEET]);
        }

        return view('admin.assembly.result-sheet', ['assembly' => $assembly, 'record' => AssemblyRecord::of($assembly), 'admin' => true]);
    }

    public function names(RecordNamesRequest $request, Assembly $assembly): RedirectResponse
    {
        $names = $request->names();
        $error = DB::transaction(function () use ($request, $assembly, $names): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null) {
                return 'Nothing changed: the assembly is gone already.';
            }
            if ($locked->status === Assembly::CANCELED) {
                return AssemblyAdminController::CANCELED_MESSAGE;
            }
            if (! in_array($locked->status, [Assembly::INVITED, Assembly::OPEN, Assembly::ENDED], true)) {
                return self::NAMES_TOO_EARLY;
            }
            SeenStamp::check($request, $locked, self::NAME_COLUMNS);
            $locked->forceFill($names)->save();

            return null;
        });

        return $error === null
            ? redirect()->route('admin.assembly.edit', $assembly)->with('status', 'Names saved.')
            : redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => $error]);
    }

    public function minutes(MinutesUploadRequest $request, Assembly $assembly): RedirectResponse
    {
        $back = redirect()->to(route('admin.assembly.edit', $assembly).'#minutes');
        // The new file lies on the disk first, under a random name. Whatever happens next, it is removed again unless the row points to it.
        $path = SignedMinutes::store($request->file('minutes'), $assembly->id);
        if ($path === null) {
            return $back->withErrors(['minutes' => SignedMinutes::isPdf($request->file('minutes')) ? SignedMinutes::NOT_STORED : SignedMinutes::WRONG_TYPE]);
        }

        $replaced = null;
        $had = false;
        try {
            $error = DB::transaction(function () use ($assembly, $path, $request, &$replaced, &$had): ?string {
                $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
                if ($locked === null || $locked->status !== Assembly::ENDED) {
                    return SignedMinutes::NOT_ENDED;
                }
                $replaced = $locked->minutes_path;
                $had = is_string($replaced) && $replaced !== '';
                $locked->forceFill(['minutes_path' => $path, 'minutes_uploaded_at' => now('UTC')])->save();
                MemberAdminLog::write(MemberAdminLog::MINUTES_UPLOADED, $request->user()->id, null, null, 'assembly:'.$locked->id);

                return null;
            });
        } catch (\Throwable $e) {
            SignedMinutes::deleteFile($path);
            throw $e;
        }

        if ($error !== null) {
            SignedMinutes::deleteFile($path);

            return $back->withErrors(['minutes' => $error]);
        }
        // After the commit: the old file goes only when the row no longer points to it.
        if (SignedMinutes::belongsTo($replaced, $assembly->id) && $replaced !== $path) {
            SignedMinutes::deleteFile($replaced);
        }

        return $back->with('status', $had ? 'Signed minutes replaced.' : 'Signed minutes uploaded.');
    }
}
