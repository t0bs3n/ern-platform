<?php

namespace Database\Seeders;

/**
 * The public news posts of the old website (R1-71): titles, dates and summaries in content/news.json, the full text of each in
 * content/news/<slug>.md. Read once from the old website on 22 December 2026. The site itself never calls it.
 */
final class NewsPosts
{
    /** @return list<array{title: string, slug: string, category: string, summary: string, published_at: string, old_address: string, body: string}> */
    public static function all(): array
    {
        $posts = json_decode((string) file_get_contents(__DIR__.'/content/news.json'), true, flags: JSON_THROW_ON_ERROR);

        return array_map(fn (array $post): array => $post + [
            'body' => trim((string) file_get_contents(__DIR__.'/content/news/'.$post['slug'].'.md')),
        ], $posts);
    }
}
