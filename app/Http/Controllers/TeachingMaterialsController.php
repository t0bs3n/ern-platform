<?php

namespace App\Http\Controllers;

use App\Models\TeachingUnit;
use App\Teaching\Package;
use App\Teaching\PackageZip;
use App\Teaching\UnitSlides;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The downloads of the teaching package (R3-09): one file, or the whole package as a zip. The routes run without
 * session and cookie, like `events.ics`. The rights are checked on every request and nothing is cached, so a
 * draft, an offline unit, a withheld unit and a unit right after a withdrawal all answer 404.
 *
 * The slides of the speaker come only from the PUBLISHED file, only with the permission to share, and only from
 * the unit's own folder. `UnitSlides::downloadPath()` is never used here: it prefers the draft file, and that
 * would publish slides nobody has reviewed. The name the speaker's file had is not stored and never used.
 */
class TeachingMaterialsController extends Controller
{
    public function file(string $slug, string $file): Response
    {
        $unit = $this->unit($slug);
        $slidesPath = $this->slidesPath($unit);
        $files = Package::files($unit, $slidesPath !== null);

        $found = null;
        foreach ($files as $candidate) {
            if ($candidate['name'] === $file && $candidate['listed'] && $candidate['ready']) {
                $found = $candidate;
            }
        }
        if ($found === null) {
            // Permission and type are in order but the file is gone: say so in the log (no names), the visitor sees a 404.
            if ($slidesPath === null && Package::sharesSlides($unit) && $file === 'slides.'.$unit->slides_ext && $unit->status === TeachingUnit::READY) {
                report(new RuntimeException('The slides file of teaching unit '.$unit->id.' is missing.'));
            }
            abort(404);
        }

        $name = Package::folder((string) $unit->slug).'-'.$found['name'];
        if ($found['slides']) {
            return Storage::disk(PackageZip::DISK)->download((string) $slidesPath, $name, [
                ...self::headers(UnitSlides::contentType((string) $unit->slides_ext)),
                'Content-Disposition' => self::disposition($name),
            ]);
        }

        return response((string) $found['text'], 200, [
            ...self::headers('text/plain; charset=utf-8'),
            'Content-Disposition' => self::disposition($name),
        ]);
    }

    public function package(string $slug, PackageZip $zip): Response
    {
        $unit = $this->unit($slug);
        abort_unless($unit->status === TeachingUnit::READY, 404);

        if (! $zip->available()) {
            return $this->unavailable($unit);
        }

        $slidesPath = $this->slidesPath($unit);
        $files = Package::files($unit, $slidesPath !== null);

        try {
            $temp = $zip->build($unit, $files, $slidesPath === null ? null : Storage::disk(PackageZip::DISK)->path($slidesPath));
        } catch (Throwable $e) {
            report($e);

            return $this->unavailable($unit);
        }

        $name = Package::folder((string) $unit->slug).'.zip';

        $response = response()->download($temp, $name, self::headers('application/zip'))->deleteFileAfterSend(true);
        // The same quoted form as the single files (the framework leaves the quotes out for a plain name).
        $response->headers->set('Content-Disposition', self::disposition($name));
        // A file response asks for "public" by itself. A package is never kept by a shared cache.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** A public unit or a 404. Reads only the published columns, never the draft. */
    private function unit(string $slug): TeachingUnit
    {
        $unit = TeachingUnit::public()->where('slug', $slug)->firstOrFail(Package::DOWNLOAD_COLUMNS);
        abort_unless($unit->isPublic(), 404);

        return $unit;
    }

    /**
     * The path of the real slides on the private disk, or null. All must hold: the permission to share, an allowed
     * type, a path this application made, the unit's own folder, the same type in the path, and the file there.
     */
    private function slidesPath(TeachingUnit $unit): ?string
    {
        $path = $unit->slides_path;
        if (! Package::sharesSlides($unit) || ! UnitSlides::isStoredPath($path)) {
            return null;
        }
        if (! str_starts_with($path, 'teaching/units/'.$unit->id.'/') || pathinfo($path, PATHINFO_EXTENSION) !== $unit->slides_ext) {
            return null;
        }

        return Storage::disk(PackageZip::DISK)->exists($path) ? $path : null;
    }

    /** @return array<string, string> */
    private static function headers(string $type): array
    {
        return [
            'Content-Type' => $type,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => UnitSlides::DOWNLOAD_CSP,
        ];
    }

    /** The name holds only the folder name (slug characters a-z, 0-9 and hyphen) and a fixed file name, so it needs no escaping. */
    private static function disposition(string $name): string
    {
        return 'attachment; filename="'.$name.'"';
    }

    private function unavailable(TeachingUnit $unit): Response
    {
        return response()->view('teaching.package-unavailable', ['address' => route('teaching.show', $unit->slug)], 503, [
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
