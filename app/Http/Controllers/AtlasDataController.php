<?php

namespace App\Http\Controllers;

use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The generated files of the atlas for its page (R9-17): public, no session and no cookie. */
class AtlasDataController extends Controller
{
    /** The page names the build, so a new build has a new address. Short, because a browser must not keep a name for long after an objection. */
    private const SECONDS = 300;

    public function show(Request $request, string $build, string $file): Response
    {
        // Asked at every request, and before a path is made from the address.
        abort_unless(in_array($file, AtlasFiles::NAMES, true) && BuildStatus::isOpen($build), 404);

        $packed = in_array('gzip', $request->getEncodings(), true);
        // Read at once: an objection can delete the folder at any moment.
        $content = @file_get_contents(AtlasFiles::path($build, $file.($packed ? '.gz' : '')));
        abort_if($content === false, 404);

        return response($content, 200, [
            'Content-Type' => 'application/json',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'private, max-age='.self::SECONDS,
            'Vary' => 'Accept-Encoding',
            'X-Robots-Tag' => 'noindex',
        ] + ($packed ? ['Content-Encoding' => 'gzip'] : []));
    }
}
