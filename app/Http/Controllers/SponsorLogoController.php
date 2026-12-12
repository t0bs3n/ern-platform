<?php

namespace App\Http\Controllers;

use App\Conference\SponsorLogo;
use App\Models\Conference;
use Illuminate\Http\Response;

/**
 * The logo of a shown sponsor (R4-18). Public, and the route has no session, so a cache may keep the answer for a day.
 * The conference and the sponsor are looked up by hand, never by route binding: an unknown short name, a draft conference,
 * an unknown id, a sponsor of another conference, one that is not shown, one without a logo and a missing file all answer
 * 404, alike. The file is always sent as `image/png` (the pipeline wrote it).
 */
class SponsorLogoController extends Controller
{
    public function show(string $slug, int $id): Response
    {
        $conference = Conference::query()->where('slug', $slug)->where('status', '!=', Conference::DRAFT)->first();
        $sponsor = $conference?->sponsors()->where('shown', true)->find($id);
        $bytes = $sponsor === null ? null : SponsorLogo::bytes($sponsor);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
