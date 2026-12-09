<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssemblyRequest;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The General Assemblies in the Assembly tab (R8-07). Every route sits behind `can:run-assembly`.
 * The status is read again under a row lock before anything changes. The log line holds the id, never the title.
 */
class AssemblyAdminController extends Controller
{
    public const LOCKED_MESSAGE = 'The invitation has gone out. Nothing was saved. To change date, place or agenda, cancel this assembly and invite again.';

    public const CANCELED_MESSAGE = 'This assembly was canceled. It can no longer be changed.';

    public function index(): View
    {
        return view('admin.assembly.index', [
            'assemblies' => Assembly::query()->orderByDesc('starts_at')->orderByDesc('id')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.assembly.edit', ['assembly' => null]);
    }

    public function store(AssemblyRequest $request): RedirectResponse
    {
        $assembly = DB::transaction(function () use ($request): Assembly {
            $assembly = (new Assembly)->forceFill($request->draftValues() + ['status' => Assembly::DRAFT, 'created_by' => $request->user()->id]);
            $assembly->save();
            MemberAdminLog::write(MemberAdminLog::ASSEMBLY_CREATED, $request->user()->id, null, null, 'assembly:'.$assembly->id);

            return $assembly;
        });

        return redirect()->route('admin.assembly.edit', $assembly)->with('status', 'Assembly saved.');
    }

    public function edit(Assembly $assembly): View
    {
        return view('admin.assembly.edit', ['assembly' => $assembly]);
    }

    public function update(AssemblyRequest $request, Assembly $assembly): RedirectResponse
    {
        $error = DB::transaction(function () use ($request, $assembly): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null) {
                return 'Nothing changed: the assembly is gone already.';
            }
            if ($locked->status === Assembly::CANCELED) {
                return self::CANCELED_MESSAGE;
            }
            if (! $locked->isDraft()) {
                // A draft form sent after the invitation went out must change nothing, not even the title.
                if ($request->carriesLockedInput()) {
                    return self::LOCKED_MESSAGE;
                }
                $locked->forceFill($request->openValues())->save();

                return null;
            }
            // The request was validated for a draft form, or for the short form of an assembly that was a draft a moment ago.
            if (! $assembly->isDraft()) {
                return 'The assembly changed in the meantime. Reload the page.';
            }
            $locked->forceFill($request->draftValues())->save();

            return null;
        });

        return $error === null
            ? redirect()->route('admin.assembly.edit', $assembly)->with('status', 'Assembly saved.')
            : redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => $error]);
    }

    public function destroy(Assembly $assembly): RedirectResponse
    {
        $error = DB::transaction(function () use ($assembly): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null) {
                return 'Nothing changed: the assembly is gone already.';
            }
            if (! $locked->isDraft()) {
                return 'Only a draft can be deleted.';
            }
            $locked->delete();

            return null;
        });

        return $error === null
            ? redirect()->route('admin.assembly.index')->with('status', 'Draft deleted.')
            : redirect()->route('admin.assembly.index')->withErrors(['assembly' => $error]);
    }

    public function confirmCancel(Assembly $assembly): View|RedirectResponse
    {
        if ($assembly->status !== Assembly::INVITED) {
            return redirect()->route('admin.assembly.edit', $assembly)->withErrors(['assembly' => 'Only an invited assembly can be canceled.']);
        }

        return view('admin.assembly.cancel', ['assembly' => $assembly]);
    }

    public function cancel(Request $request, Assembly $assembly): RedirectResponse
    {
        $error = DB::transaction(function () use ($request, $assembly): ?string {
            $locked = Assembly::query()->lockForUpdate()->find($assembly->id);
            if ($locked === null || $locked->status !== Assembly::INVITED) {
                return 'Only an invited assembly can be canceled.';
            }
            $locked->forceFill(['status' => Assembly::CANCELED])->save();
            MemberAdminLog::write(MemberAdminLog::ASSEMBLY_CANCELED, $request->user()->id, null, null, 'assembly:'.$locked->id);

            return null;
        });
        $to = redirect()->route('admin.assembly.edit', $assembly);

        return $error === null
            ? $to->with('status', 'Assembly canceled. Tell the members with an e-mail to all members.')
            : $to->withErrors(['assembly' => $error]);
    }
}
