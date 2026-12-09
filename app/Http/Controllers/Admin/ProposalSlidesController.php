<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProposal;
use App\Teaching\ProposalFiles;
use App\Teaching\UnitSlides;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Download to check" for the slides a speaker uploaded (R3-23). The lecture team and admins only (the group's gate).
 * The file is read only from the proposal's own folder under a name this code made, answered with a fixed type, and
 * only ever as a download with the sandbox policy. The speaker's original file name is not stored, so it cannot be shown.
 */
class ProposalSlidesController extends Controller
{
    public function download(LectureProposal $proposal): StreamedResponse
    {
        $path = $proposal->slides_path;
        $ext = $proposal->slides_ext;
        $disk = Storage::disk('local');
        if (! ProposalFiles::belongsTo($path, $proposal->id) || ! is_string($ext) || ! isset(UnitSlides::LABELS[$ext])
            || ! str_ends_with((string) $path, '.'.$ext) || ! $disk->exists($path)) {
            abort(404);
        }

        return $disk->download($path, 'slides-proposal-'.$proposal->id.'.'.$ext, [
            'Content-Type' => UnitSlides::contentType($ext),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
            'Content-Security-Policy' => UnitSlides::DOWNLOAD_CSP,
        ]);
    }
}
