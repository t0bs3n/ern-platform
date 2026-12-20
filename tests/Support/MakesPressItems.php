<?php

namespace Tests\Support;

use App\Models\PressItem;
use App\Models\PressSource;
use Illuminate\Support\Str;

/** Invented press headlines for the R6-04 tests. The link is on the source's own website, the title ends in "(example)". */
trait MakesPressItems
{
    use MakesPressSources;

    /** @param array<string, mixed> $attributes */
    protected function makeItem(PressSource $source, array $attributes = []): PressItem
    {
        $slug = strtolower(Str::random(10));
        $url = $attributes['url'] ?? 'https://'.$source->siteHost().'/articles/'.$slug;

        $item = new PressItem;
        $item->forceFill($attributes + [
            'press_source_id' => $source->id,
            'guid_hash' => hash('sha256', 'guid-'.$slug),
            'url_hash' => hash('sha256', $url),
            'title' => 'Headline '.$slug.' (example)',
            'url' => $url,
            'category' => 'News',
            'published_at' => now()->subDay(),
            'found_at' => now()->subHours(5),
            'status' => PressItem::WAITING,
        ])->save();

        return $item->fresh();
    }
}
