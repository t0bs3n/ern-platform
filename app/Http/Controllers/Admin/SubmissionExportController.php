<?php

namespace App\Http\Controllers\Admin;

use App\Conference\AbstractExportCsv;
use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\ContentLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Download the accepted abstracts" for the Book of Abstracts (R5-15). The route carries `can:manage-conference` and the limit of
 * ten an hour. The file is built completely first, then logged, then sent; it is never stored.
 */
class SubmissionExportController extends Controller
{
    public const NONE = 'There is no accepted abstract to download.';

    public function __invoke(Request $request, Conference $conference): Response|RedirectResponse
    {
        $counts = AbstractExportCsv::counts($conference, $request->user());
        if ($counts['file'] === 0) {
            return redirect()->to(route('admin.conference.submissions.index', $conference))->with('status', self::NONE);
        }

        $csv = AbstractExportCsv::build($conference, $request->user());
        ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::EXPORTED, $request->user()->id, $conference->id);
        // The file goes on to others without this page: its name says when an accepted abstract is missing from it.
        $name = $conference->slug.'-accepted-abstracts-'.now()->toDateString().($counts['own'] > 0 ? '-not-complete' : '').'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
