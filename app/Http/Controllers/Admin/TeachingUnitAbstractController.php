<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ConferenceAbstract;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Teaching\AbstractLink;
use App\Teaching\UnitDraft;
use App\Teaching\WithheldTalks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * "From the abstract" in the unit editor (R4-21): link a published abstract, or remove the link. Outside the draft:
 * a change takes effect at once. Behind `can:manage-teaching` like every address of the editor. Every decision is
 * made on the locked rows, and the log line holds ids only.
 */
class TeachingUnitAbstractController extends Controller
{
    public const LINKED = 'The abstract is linked.';

    public const REMOVED = 'The link to the abstract is removed.';

    public const NOTHING = 'There is no link to remove.';

    public const SAME = 'This abstract is linked already.';

    public function link(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $input = Validator::make($request->all(), [
            'abstract_id' => ['bail', 'required', 'integer', 'min:1', Rule::exists('conference_abstracts', 'id')],
        ], ['abstract_id.*' => AbstractLink::NOT_PUBLIC]);
        if ($input->fails()) {
            return $this->back($request, $unit)->withErrors(['abstract' => $input->errors()->first()]);
        }
        $id = (int) $input->validated()['abstract_id'];

        try {
            $error = DB::transaction(function () use ($unit, $id, $request): ?string {
                $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
                if (UnitDraft::isWithheld($locked)) {
                    return WithheldTalks::MESSAGE;
                }
                $abstract = ConferenceAbstract::query()->whereKey($id)->lockForUpdate()->with('conference:id,status')->first(['id', 'conference_id', 'title', 'status']);
                if (! AbstractLink::mayLink($abstract)) {
                    return $abstract !== null && $abstract->isWithheld() ? AbstractLink::WITHHELD : AbstractLink::NOT_PUBLIC;
                }
                if ((int) $locked->conference_abstract_id === $id) {
                    return self::SAME;
                }
                if (TeachingUnit::query()->where('conference_abstract_id', $id)->whereKeyNot($locked->id)->exists()) {
                    return AbstractLink::TAKEN;
                }
                $locked->forceFill(['conference_abstract_id' => $id])->save();
                TeachingLog::write(TeachingLog::ABSTRACT_LINKED, $request->user()->id, $locked->id, null, 'abstract '.$id);

                return null;
            });
        } catch (UniqueConstraintViolationException) {
            $error = AbstractLink::TAKEN;
        }

        return $error === null
            ? $this->back($request, $unit)->with('status', self::LINKED)
            : $this->back($request, $unit)->withErrors(['abstract' => $error]);
    }

    public function unlink(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $removed = DB::transaction(function () use ($unit, $request): bool {
            $locked = TeachingUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->conference_abstract_id === null) {
                return false;
            }
            $locked->forceFill(['conference_abstract_id' => null])->save();
            TeachingLog::write(TeachingLog::ABSTRACT_LINKED, $request->user()->id, $locked->id, null, 'removed');

            return true;
        });

        return $this->back($request, $unit)->with('status', $removed ? self::REMOVED : self::NOTHING);
    }

    /** Back to the card, keeping the search of the card. */
    private function back(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $q = $request->input('aq');
        $q = is_string($q) && mb_check_encoding($q, 'UTF-8') ? mb_substr(trim(preg_replace('/\s+/u', ' ', $q) ?? ''), 0, 200) : '';

        return redirect()->to(route('admin.teaching.units.edit', ['unit' => $unit] + ($q === '' ? [] : ['aq' => $q])).'#abstract');
    }
}
