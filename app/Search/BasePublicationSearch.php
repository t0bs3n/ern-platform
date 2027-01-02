<?php

namespace App\Search;

use App\Models\Publication;
use App\Support\Like;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** The filters and the order that both searches share. Only the word search differs. */
abstract class BasePublicationSearch implements PublicationSearch
{
    /** The columns the words are searched in. The abstract is searched for everyone but never shown (DECISIONS, R2-06). The keywords are shown to everyone (R2-27). */
    public const SEARCHED = ['title', 'authors', 'venue', 'summary', 'abstract', 'keywords'];

    /**
     * Adds the search words to the query. Returns true when the order by relevance was added.
     *
     * @param  Builder<Publication>  $builder
     * @param  list<string>  $words
     */
    abstract protected function matchWords(Builder $builder, array $words): bool;

    public function search(PublicationQuery $query, int $limit): Collection
    {
        $builder = $this->filtered($query);
        $byRelevance = $query->words() !== [] && $this->matchWords($builder, $query->words());

        if ($query->sort === 'old') {
            $builder->orderBy('year')->orderBy('title')->orderBy('publications.id');
        } else {
            if ($byRelevance) {
                $builder->orderByDesc('relevance');
            }
            // Newest first; entries of the first import (no date) after dated ones.
            $builder->orderByRaw('added_at IS NULL')->orderByDesc('added_at')->orderByDesc('year')->orderBy('title')->orderBy('publications.id');
        }

        // Sort the ids alone, then read the full rows of the page.
        $builder->getQuery()->columns = array_map(fn ($c) => $c === 'publications.*' ? 'publications.id' : $c, $builder->getQuery()->columns);
        $ids = $builder->limit(max(1, $limit))->toBase()->get()->pluck('id')->all();
        $rows = Publication::query()->published()->whereKey($ids)->get()->keyBy('id');

        return collect($ids)->map(fn ($id) => $rows->get($id))->filter()->values();
    }

    public function count(PublicationQuery $query): int
    {
        $builder = $this->filtered($query);
        if ($query->words() !== []) {
            $this->matchWords($builder, $query->words());
        }

        return $builder->toBase()->getCountForPagination();
    }

    public function newest(PublicationQuery $query, int $limit): Collection
    {
        $builder = $this->filtered($query)->whereNotNull('added_at');
        if ($query->words() !== []) {
            $this->matchWords($builder, $query->words());
        }

        return $builder->reorder()->orderByDesc('added_at')->orderByDesc('id')->limit(max(1, $limit))->get();
    }

    public function addedBetween(PublicationQuery $query, CarbonInterface $from, CarbonInterface $to, int $limit): Collection
    {
        return $this->window($query, $from, $to)->reorder()->orderByDesc('added_at')->orderByDesc('id')->limit(max(1, $limit))->get();
    }

    public function idsAddedBetween(PublicationQuery $query, CarbonInterface $from, CarbonInterface $to): array
    {
        return $this->window($query, $from, $to)->reorder()->pluck('publications.id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /** @return Builder<Publication> */
    private function window(PublicationQuery $query, CarbonInterface $from, CarbonInterface $to): Builder
    {
        $builder = $this->filtered($query)->whereNotNull('added_at')->where('added_at', '>', $from)->where('added_at', '<=', $to);
        if ($query->words() !== []) {
            $this->matchWords($builder, $query->words());
        }

        return $builder;
    }

    /** @return Builder<Publication> */
    private function filtered(PublicationQuery $query): Builder
    {
        $builder = Publication::query()->published()->select('publications.*');

        if ($query->type !== 'all') {
            $builder->whereIn('type', PublicationQuery::TYPE_GROUPS[$query->type][0]);
        }
        if ($query->topic !== null) {
            $builder->aboutTopic($query->topic);
        }
        if ($query->years !== null) {
            [$from, $to] = PublicationQuery::YEARS[$query->years];
            $builder->whereBetween('year', [$from, $to]);
        }
        if ($query->openAccess) {
            $builder->where('open_access', true);
        }
        if ($query->new) {
            $builder->where('added_at', '>=', now()->subDays(PublicationQuery::NEW_DAYS));
        }
        if ($query->language !== null) {
            $builder->where('language', $query->language);
        }
        if ($query->author !== '') {
            $builder->whereRaw("authors LIKE ? ESCAPE '!'", [Like::contains($query->author)]);
        }
        if ($query->theme !== null) {
            $builder->aboutTheme($query->theme);
        }
        if ($query->reviewed) {
            $builder->where('review', Publication::REVIEWED);
        }

        return $builder;
    }

    /**
     * Every word in title, authors, venue, summary, abstract or keywords, through LIKE.
     *
     * @param  Builder<Publication>  $builder
     * @param  list<string>  $words
     */
    protected function likeWords(Builder $builder, array $words): void
    {
        foreach ($words as $word) {
            $pattern = Like::contains($word);
            $builder->where(function (Builder $where) use ($pattern) {
                foreach (self::SEARCHED as $column) {
                    $where->orWhereRaw($column." LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }
    }
}
