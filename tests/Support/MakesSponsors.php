<?php

namespace Tests\Support;

use App\Conference\SponsorLogo;
use App\Models\Conference;
use App\Models\ConferenceSponsor;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Invented sponsors for the R4-18 tests. Every name ends in "(example)". */
trait MakesSponsors
{
    /** @param array<string, mixed> $attributes */
    protected function makeSponsor(Conference $conference, array $attributes = [], bool $withFile = false): ConferenceSponsor
    {
        $sponsor = new ConferenceSponsor(array_intersect_key($attributes, array_flip(['name', 'level', 'link', 'agreed_on', 'position'])) + [
            'name' => 'Example Sponsor '.Str::random(5).' (example)', 'level' => 'sponsor', 'link' => null, 'agreed_on' => '2026-10-01', 'position' => 0,
        ]);
        $sponsor->conference_id = $conference->id;
        $sponsor->forceFill(['shown' => $attributes['shown'] ?? true]);
        $sponsor->save();

        if ($withFile) {
            $logo = TestImages::pngBytes(TestImages::draw(300, 100));
            $path = 'sponsors/'.$conference->id.'/'.Str::random(40).'.png';
            Storage::disk(SponsorLogo::DISK)->put($path, $logo);
            $sponsor->forceFill(['logo_path' => $path, 'logo_width' => 300, 'logo_height' => 100])->save();
        }
        if (array_key_exists('logo_path', $attributes)) {
            $sponsor->forceFill(['logo_path' => $attributes['logo_path'], 'logo_width' => 300, 'logo_height' => 100])->save();
        }

        return $sponsor->fresh();
    }
}
