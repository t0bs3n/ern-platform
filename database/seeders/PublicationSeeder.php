<?php

namespace Database\Seeders;

use App\Atlas\Topics;
use App\Models\Publication;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The 47 publications of the mockup as example data (R2-01). Their authors are real and public,
 * which the mockup README allows. Local and tests only: the server gets its entries from the
 * import (R2-06). Called by DatabaseSeeder, never by ContentSeeder.
 */
class PublicationSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $path = base_path('docs/mockup/data.json');
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data['pubs'] ?? null)) {
            throw new RuntimeException('docs/mockup/data.json has no publications.');
        }

        foreach ($data['pubs'] as $pub) {
            if (Publication::where('doi', strtolower((string) ($pub['doi'] ?? '')))->whereNotNull('doi')->exists()
                || Publication::where('title', $pub['t'])->exists()) {
                continue;
            }
            $added = filled($pub['added'] ?? null) ? $pub['added'].' 09:00:00' : null;

            (new Publication)->fill([
                'type' => $pub['type'],
                'title' => $pub['t'],
                'authors' => $pub['au'],
                'year' => (int) $pub['y'],
                'venue' => $pub['v'],
                'doi' => $pub['doi'] ?: null,
                'language' => 'en',
                'open_access' => (bool) ($pub['oa'] ?? false),
                'summary' => $pub['sum'] ?: null,
                'source' => filled($pub['doi'] ?? null) ? 'crossref' : 'manual',
                'added_at' => $added,
                'checked_at' => $added,
            ])->forceFill([
                'review' => Publication::REVIEWED,
                // One of the six earlier topics of the mockup: only old saved searches still read it.
                'topic' => isset(Topics::EARLIER[$pub['field'] ?? '']) ? $pub['field'] : null,
            ])->save();
        }
    }
}
