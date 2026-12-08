<?php

namespace Tests\Feature\Teaching;

use App\Models\TeachingUnit;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Invented units and slides files for the package tests (R3-09). The disk must be faked by the test. */
trait MakesPackageUnits
{
    /** @param  array<string, mixed>  $attrs */
    private function unit(array $attrs = [], bool $ready = true): TeachingUnit
    {
        $forced = array_intersect_key($attrs, array_flip(['published_at', 'status', 'permission_recording', 'draft', 'permission_slides_share', 'permission_slides_adapt', 'slides_path', 'slides_ext', 'version_minor']));
        $factory = $ready ? TeachingUnit::factory()->ready() : TeachingUnit::factory()->recordingOnly();
        $unit = $factory->create(array_diff_key($attrs, $forced) + [
            'title' => 'A lecture on invented things',
            'recording_minutes' => 15,
            'outcomes' => "Explain an invented idea\nCompare two invented cases",
            'questions_before' => "Which invented claim is strongest?\nWhat would change your mind?",
            'questions_seminar' => 'How would you test the invented claim?',
            'activity' => 'Sort ten invented cards.',
            'transcript' => "0:05 Welcome to the invented talk.\n1:10 The second invented passage.",
        ]);
        if ($forced !== []) {
            $unit->forceFill($forced)->save();
        }

        return $unit->fresh();
    }

    /** Puts a real file on the private disk, in the unit's own folder, and points the unit to it. */
    private function withSlides(TeachingUnit $unit, string $ext = 'pdf', string $content = "%PDF-1.4\ninvented slides\n", bool $share = true): string
    {
        $path = 'teaching/units/'.$unit->id.'/slides-'.Str::random(40).'.'.$ext;
        Storage::disk('local')->put($path, $content);
        $unit->forceFill(['slides_path' => $path, 'slides_ext' => $ext, 'permission_slides_share' => $share])->save();

        return $path;
    }
}
