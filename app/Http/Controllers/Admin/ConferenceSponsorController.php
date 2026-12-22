<?php

namespace App\Http\Controllers\Admin;

use App\Conference\SponsorLogo;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ConferenceSponsorRequest;
use App\Models\Conference;
use App\Models\ConferenceSponsor;
use App\Models\ContentLog;
use App\Support\ImageRefused;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

/**
 * The sponsors of a conference (R4-18), for the conference team (the routes carry `can:manage-conference`).
 * A logo goes through CleanImage::fit and is stored by SponsorLogo. The order of a save: check every field, clean the
 * picture, write the new file, then change the row and write the log lines in one transaction. A replaced or removed
 * file is deleted after the commit, a new file whose save failed is deleted at once.
 */
class ConferenceSponsorController extends Controller
{
    /** The columns the form shows and saves (R4-40). */
    public const FORM_COLUMNS = ['name', 'level', 'link', 'agreed_on', 'position', 'shown'];

    public const NOT_A_LOGO = 'The logo must be a PNG or JPEG file. SVG files are not accepted.';

    public const TOO_MANY_PIXELS = 'The logo is too large. Choose one up to 4,000 by 4,000 pixels.';

    public function index(Conference $conference): View
    {
        return view('admin.conference.sponsors.index', [
            'conference' => $conference,
            'groups' => $conference->sponsorsInOrder(false)->groupBy('level'),
        ]);
    }

    public function create(Conference $conference): View
    {
        return view('admin.conference.sponsors.form', ['conference' => $conference, 'sponsor' => new ConferenceSponsor(['position' => 0])]);
    }

    public function store(ConferenceSponsorRequest $request, Conference $conference): RedirectResponse
    {
        $sponsor = new ConferenceSponsor;
        $sponsor->conference_id = $conference->id;

        return $this->save($request, $conference, $sponsor);
    }

    public function edit(Conference $conference, ConferenceSponsor $sponsor): View
    {
        return view('admin.conference.sponsors.form', ['conference' => $conference, 'sponsor' => $sponsor]);
    }

    public function update(ConferenceSponsorRequest $request, Conference $conference, ConferenceSponsor $sponsor): RedirectResponse
    {
        return $this->save($request, $conference, $sponsor);
    }

    /** "Remove the logo": the file goes after the commit. */
    public function removeLogo(Request $request, Conference $conference, ConferenceSponsor $sponsor): RedirectResponse
    {
        DB::transaction(function () use ($request, $conference, $sponsor) {
            $row = ConferenceSponsor::query()->whereKey($sponsor->id)->lockForUpdate()->firstOrFail();
            $old = $row->logo_path;
            $row->forceFill(['logo_path' => null, 'logo_width' => null, 'logo_height' => null])->save();
            ContentLog::write(ContentLog::KIND_SPONSOR, ContentLog::EDITED, $request->user()->id, $row->id);
            DB::afterCommit(fn () => SponsorLogo::deleteFile($old, $conference->id));
        });

        return redirect()->route('admin.conference.sponsors.edit', [$conference, $sponsor])->with('status', 'Logo removed.');
    }

    public function confirmDelete(Conference $conference, ConferenceSponsor $sponsor): View
    {
        return view('admin.conference.sponsors.delete', ['conference' => $conference, 'sponsor' => $sponsor]);
    }

    public function destroy(Request $request, Conference $conference, ConferenceSponsor $sponsor): RedirectResponse
    {
        DB::transaction(function () use ($request, $conference, $sponsor) {
            $row = ConferenceSponsor::query()->whereKey($sponsor->id)->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $old = $row->logo_path;
            $row->delete();
            ContentLog::write(ContentLog::KIND_SPONSOR, ContentLog::DELETED, $request->user()->id, $row->id);
            DB::afterCommit(fn () => SponsorLogo::deleteFile($old, $conference->id));
        });

        return redirect()->route('admin.conference.sponsors.index', $conference)->with('status', 'Removed: '.$sponsor->name.'.');
    }

    private function save(ConferenceSponsorRequest $request, Conference $conference, ConferenceSponsor $sponsor): RedirectResponse
    {
        $data = $request->validated();
        $isNew = ! $sponsor->exists;
        $upload = $request->file('logo');

        $stored = null;
        if ($upload instanceof UploadedFile) {
            try {
                $stored = SponsorLogo::store($conference->id, $upload);
            } catch (ImageRefused $e) {
                // Never withInput() for the file: it is not kept in the session.
                return back()->withInput($request->except('logo'))->withErrors(['logo' => match ($e->reason) {
                    ImageRefused::FILE_TOO_LARGE => ConferenceSponsorRequest::LOGO_TOO_LARGE,
                    ImageRefused::IMAGE_TOO_LARGE => self::TOO_MANY_PIXELS,
                    default => self::NOT_A_LOGO,
                }]);
            }
        }

        try {
            $row = DB::transaction(function () use ($request, $conference, $sponsor, $data, $stored, $isNew) {
                $row = $isNew ? $sponsor : ConferenceSponsor::query()->whereKey($sponsor->id)->lockForUpdate()->firstOrFail();
                if (! $isNew) {
                    SeenStamp::check($request, $row, self::FORM_COLUMNS);
                }
                $oldPath = $row->logo_path;
                $wasShown = (bool) $row->shown;
                $oldAgreed = $row->agreed_on?->toDateString();

                $row->fill([
                    'name' => trim($data['name']),
                    'level' => $data['level'],
                    'link' => filled($data['link'] ?? null) ? trim($data['link']) : null,
                    'agreed_on' => $data['agreed_on'] ?? null,
                    'position' => (int) ($data['position'] ?? 0),
                ]);
                $row->forceFill(['shown' => $request->boolean('shown')]);
                if ($stored !== null) {
                    $row->forceFill(['logo_path' => $stored['path'], 'logo_width' => $stored['width'], 'logo_height' => $stored['height']]);
                }
                $row->save();

                $actor = $request->user()->id;
                ContentLog::write(ContentLog::KIND_SPONSOR, $isNew ? ContentLog::CREATED : ContentLog::EDITED, $actor, $row->id);
                if ($oldAgreed !== $row->agreed_on?->toDateString()) {
                    ContentLog::write(ContentLog::KIND_SPONSOR, ContentLog::AGREEMENT, $actor, $row->id);
                }
                if ($wasShown !== (bool) $row->shown) {
                    ContentLog::write(ContentLog::KIND_SPONSOR, $row->shown ? ContentLog::PUBLISHED : ContentLog::HIDDEN, $actor, $row->id);
                }
                if ($stored !== null) {
                    DB::afterCommit(fn () => SponsorLogo::deleteFile($oldPath, $conference->id));
                }

                return $row;
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                SponsorLogo::deleteFile($stored['path'], $conference->id);
            }
            throw $e;
        }

        $message = $isNew
            ? 'Added: '.$row->name.'.'.($row->shown ? '' : ' It is not shown on the site yet.')
            : 'Saved: '.$row->name.'.';

        return redirect()->route('admin.conference.sponsors.index', $conference)->with('status', $message);
    }
}
