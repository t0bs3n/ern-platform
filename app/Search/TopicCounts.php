<?php

namespace App\Search;

use App\Atlas\Topics;
use App\Models\Publication;
use App\Models\WorkTopic;
use Illuminate\Database\Query\JoinClause;

/**
 * How many public entries each topic and each theme has (R9-04), for the filters of the search page.
 * One query each, whatever the number of topics. The other filters do not count in, as before.
 */
final class TopicCounts
{
    /** @return array<string, int> All topics in the order of the list, also those without an entry. */
    public static function topics(): array
    {
        $found = WorkTopic::query()
            ->join('publications', 'publications.id', '=', 'work_topics.work_id')
            ->where('work_topics.work_type', 'publication')
            ->where('publications.status', Publication::PUBLISHED)
            ->groupBy('work_topics.topic')
            ->selectRaw('work_topics.topic, count(*) as n')
            ->pluck('n', 'topic');

        return collect(Topics::keys())->mapWithKeys(fn (string $key) => [$key => (int) ($found[$key] ?? 0)])->all();
    }

    /** @return array<string, int> The themes that entries of this topic have, in the order of the list. */
    public static function themes(string $topic): array
    {
        $found = Publication::query()->published()->aboutTopic($topic)
            ->join('work_themes', fn (JoinClause $join) => $join->on('work_themes.work_id', '=', 'publications.id')->where('work_themes.work_type', 'publication'))
            ->groupBy('work_themes.theme')
            ->selectRaw('work_themes.theme, count(*) as n')
            ->pluck('n', 'theme');

        return collect(Topics::themeKeys())->filter(fn (string $key) => isset($found[$key]))->mapWithKeys(fn (string $key) => [$key => (int) $found[$key]])->all();
    }
}
