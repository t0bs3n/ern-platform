<?php

namespace Database\Seeders;

use App\Models\Publication;
use App\Models\ReadingList;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * The three example reading lists of the mockup (js/30-db.js, LISTS), for local copies and tests.
 * On the server the Database Lead builds the lists (R2-09).
 */
class ReadingListSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $pubs = json_decode((string) file_get_contents(base_path('docs/mockup/data.json')), true)['pubs'];
        $titleOf = array_column($pubs, 't', 'id');
        $starter = array_values(array_map(fn ($p) => $p['id'], array_filter($pubs, fn ($p) => ! empty($p['starter']))));

        $lists = [
            ['starter', 'Starter reading list', 'A first reading list for newcomers to esports research, oldest first.', ReadingList::OLDEST_FIRST, $starter],
            ['mental-health', 'Mental health and wellbeing', 'Reviews and recent studies on the mental health of players.', ReadingList::NEWEST_FIRST,
                ['p-banyai-2019', 'p-leis-2020', 'p-pedraza-2020', 'p-kegelaers-2025', 'p-poulus-sharpe-2025', 'p-poulus-2026', 'p-van-ruysevelt-2026']],
            ['business', 'Esports as a business', 'Management, markets and audiences.', ReadingList::NEWEST_FIRST,
                ['p-seo-2013', 'p-funk-2018', 'p-hallmann-2018', 'p-scholz-2019', 'p-scholz-2020', 'p-mccauley-2020', 'p-rietz-2023']],
        ];

        foreach ($lists as $position => [$slug, $name, $note, $order, $ids]) {
            if (ReadingList::where('slug', $slug)->exists()) {
                continue;
            }
            $list = new ReadingList(['slug' => $slug, 'name' => $name, 'note' => $note, 'order' => $order, 'position' => ($position + 1) * 10]);
            $list->forceFill(['status' => ReadingList::PUBLISHED])->save();

            $titles = array_values(array_filter(array_map(fn ($id) => $titleOf[$id] ?? null, $ids)));
            $list->publications()->attach(Publication::whereIn('title', $titles)->pluck('id')->all(), ['added_at' => now()]);
        }
    }
}
