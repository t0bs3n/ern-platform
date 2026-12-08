<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\TeachingSlidesRequest;
use App\Models\TeachingUnit;
use App\Teaching\DraftSaver;
use App\Teaching\UnitDraft;
use App\Teaching\UnitSlides;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The speaker's slides in the draft (R3-05): add or replace, remove, and download to check. Every change goes
 * through DraftSaver, so it uses the same lock, the same stale check and the same log line as the editor.
 */
class TeachingUnitSlidesController extends Controller
{
    public const NOT_ALLOWED = 'The speaker has not allowed the slides to be shared. Record the permission first.';

    public function store(TeachingSlidesRequest $request, TeachingUnit $unit): RedirectResponse
    {
        $back = $this->back($unit);
        if ($unit->permission_slides_share !== true) {
            return $back->withErrors(['slides' => self::NOT_ALLOWED]);
        }

        // The type is read from the content. A file that passed the rules but has another type is refused all the same.
        $path = UnitSlides::store($request->file('slides'), $unit->id);
        if ($path === null) {
            return $back->withErrors(['slides' => UnitSlides::WRONG_TYPE]);
        }
        $extension = (string) pathinfo($path, PATHINFO_EXTENSION);

        $replaced = null;
        try {
            $error = DraftSaver::save($request, $unit, $request->validated('draft_saved_at'), function (TeachingUnit $locked) use ($path, $extension, &$replaced) {
                // Decided on the locked row, not on what the page showed.
                if ($locked->permission_slides_share !== true) {
                    return self::NOT_ALLOWED;
                }
                $draft = UnitDraft::merge($locked, []);
                $replaced = self::draftOnlyFile($locked);
                $draft['slides_path'] = $path;
                $draft['slides_ext'] = $extension;

                return $draft;
            });
        } catch (WithheldTalkException) {
            $error = WithheldTalks::MESSAGE;
        } catch (\Throwable $e) {
            // Whatever went wrong, the new file belongs to no draft: never leave it behind.
            UnitSlides::deleteFiles([$path]);
            throw $e;
        }

        if ($error !== null) {
            UnitSlides::deleteFiles([$path]);

            return $back->withErrors(['slides' => $error]);
        }
        UnitSlides::deleteFiles([$replaced]);

        return $back->with('status', 'The slides are in the draft. They go public only when you publish.');
    }

    public function destroy(Request $request, TeachingUnit $unit): RedirectResponse
    {
        $back = $this->back($unit);
        $input = Validator::make($request->all(), ['draft_saved_at' => ['present', 'nullable', 'integer']], ['draft_saved_at.*' => DraftSaver::STALE]);
        if ($input->fails()) {
            return $back->withErrors(['slides' => $input->errors()->first()]);
        }

        $replaced = null;
        try {
            $error = DraftSaver::save($request, $unit, $input->validated()['draft_saved_at'], function (TeachingUnit $locked) use (&$replaced) {
                if (UnitSlides::state($locked) === null) {
                    return 'Nothing changed: there are no slides.';
                }
                $draft = UnitDraft::merge($locked, []);
                $replaced = self::draftOnlyFile($locked);
                if ($locked->slides_path === null) {
                    unset($draft['slides_path'], $draft['slides_ext']);
                } else {
                    // null means: remove the published file when the draft is published.
                    $draft['slides_path'] = null;
                    $draft['slides_ext'] = null;
                }

                return $draft;
            });
        } catch (WithheldTalkException) {
            $error = WithheldTalks::MESSAGE;
        }

        if ($error !== null) {
            return $back->withErrors(['slides' => $error]);
        }
        UnitSlides::deleteFiles([$replaced]);

        return $back->with('status', 'The slides are removed from the draft. The published slides stay until you publish.');
    }

    public function download(TeachingUnit $unit): StreamedResponse
    {
        $found = UnitSlides::downloadPath($unit);
        $disk = Storage::disk('local');
        if ($found === null || ! UnitSlides::isStoredPath($found['path']) || ! $disk->exists($found['path'])) {
            abort(404);
        }

        // Fixed type, never sniffed, never stored, and sandboxed: the file is only ever a download.
        return $disk->download($found['path'], 'slides-'.$unit->slug.($found['draft'] ? '-draft' : '').'.'.$found['ext'], [
            'Content-Type' => UnitSlides::contentType($found['ext']),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => "sandbox; default-src 'none'",
        ]);
    }

    /** The draft's file when it is not the published one: the only file that goes when the draft changes. */
    private static function draftOnlyFile(TeachingUnit $locked): ?string
    {
        $draft = is_array($locked->draft) ? $locked->draft : [];
        $path = $draft['slides_path'] ?? null;

        return is_string($path) && $path !== $locked->slides_path ? $path : null;
    }

    private function back(TeachingUnit $unit): RedirectResponse
    {
        return redirect()->to(route('admin.teaching.units.edit', $unit).'#slides');
    }
}
