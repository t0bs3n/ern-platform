<?php

namespace App\Http\Controllers;

use App\Members\ProfilePhoto;
use App\Models\TeamMember;
use Illuminate\Http\Response;

/**
 * The photo of a linked person on About Us (R8-18). The address is public, because About Us is. The photo is sent only for an entry
 * that is linked to a current member who switched "Show my photo on About Us" on and has a stored file. Every other case answers 404, alike.
 * Cached in public for 5 minutes (decided by Tobi on 9 December 2026), so a removed photo is gone from the page quickly.
 */
class AboutPhotoController extends Controller
{
    public function show(int $person): Response
    {
        $entry = TeamMember::query()->withAccount()->find($person);
        abort_unless($entry !== null && $entry->showsPhoto(), 404);

        $bytes = ProfilePhoto::bytes($entry->account->photo_path);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
