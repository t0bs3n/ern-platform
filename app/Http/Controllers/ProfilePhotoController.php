<?php

namespace App\Http\Controllers;

use App\Members\ProfilePhoto;
use App\Models\User;
use App\Support\ImageRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * The profile photo (R8-17). Every action on the photo works on the signed-in member only: no address or form here carries a
 * member id. The photos are served from here, never from a public folder. Routes carry auth and can:use-member-area.
 */
class ProfilePhotoController extends Controller
{
    public const TOO_LARGE = 'The photo is too large. Choose one under 5 MB.';

    public const TOO_MANY_PIXELS = 'The photo is too large. Choose one up to 4,000 by 4,000 pixels.';

    public const NO_FILE = 'Choose a photo first.';

    public const NOT_A_PHOTO = 'This file is not a JPG or PNG photo.';

    public function store(Request $request, ProfilePhoto $photos): RedirectResponse
    {
        $file = $request->file('photo');
        if (! $file instanceof UploadedFile) {
            return $this->refused($file === null ? self::NO_FILE : self::NOT_A_PHOTO);
        }

        try {
            $photos->save($request->user(), $file);
        } catch (ImageRefused $e) {
            return $this->refused(match ($e->reason) {
                ImageRefused::FILE_TOO_LARGE => self::TOO_LARGE,
                ImageRefused::IMAGE_TOO_LARGE => self::TOO_MANY_PIXELS,
                default => self::NOT_A_PHOTO,
            });
        }

        return redirect()->route('members.profile')->with('status', 'Photo saved.');
    }

    public function destroy(Request $request, ProfilePhoto $photos): RedirectResponse
    {
        $photos->remove($request->user());

        return redirect()->route('members.profile')->with('status', 'Photo removed.');
    }

    /** The signed-in member's own photo. */
    public function own(Request $request): Response
    {
        return $this->image($request->user()->photo_path);
    }

    /** The photo of a listed member. A member who is not listed answers exactly like an address that does not exist. */
    public function directory(string $slug): Response
    {
        $path = User::inDirectory()->where('slug', $slug)->value('photo_path');

        return $this->image(is_string($path) ? $path : null);
    }

    private function image(?string $path): Response
    {
        $bytes = ProfilePhoto::bytes($path);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function refused(string $message): RedirectResponse
    {
        // Never withInput(): the file is not kept in the session.
        return redirect()->route('members.profile')->withErrors(['photo' => $message]);
    }
}
