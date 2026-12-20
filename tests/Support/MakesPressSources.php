<?php

namespace Tests\Support;

use App\Models\PressSource;
use Illuminate\Support\Str;

/** Invented press sources for the R6-02 tests. Every host is under example.org, every name ends in "(example)". */
trait MakesPressSources
{
    /** @param array<string, mixed> $attributes */
    protected function makeSource(array $attributes = []): PressSource
    {
        $slug = strtolower(Str::random(8));
        $feed = $attributes['feed_url'] ?? 'https://press-'.$slug.'.example.org/feed';
        unset($attributes['feed_url']);

        $source = new PressSource;
        $source->forceFill($attributes + [
            'name' => 'Press '.$slug.' (example)',
            'feed_url' => $feed,
            'feed_hash' => PressSource::hashOf($feed),
            'site_url' => 'https://press-'.$slug.'.example.org',
            'status' => PressSource::ACTIVE,
        ])->save();

        return $source;
    }
}
