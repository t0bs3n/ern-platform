<?php

namespace App\Atlas;

use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The public works of one topic, theme or country, counted for the plain pages of the atlas (R9-22). It counts in the
 * database what the drawing counts in the files, by the same rule (PublicWorks).
 */
final class WorkPart
{
    private const TABLES = ['topic' => 'work_topics', 'theme' => 'work_themes', 'country' => 'work_countries'];

    public function __construct(private readonly string $kind, private readonly string $key) {}

    /** The works since this year count as newer research, as in the drawing. */
    public static function recent(): int
    {
        return now()->utc()->year - 3;
    }

    /** All public works as `work_type`, `work_id`, `citations`, `method`, `reviewed` and `recent`. */
    public static function works(): Builder
    {
        $publications = DB::table('publications')->whereIn('publications.id', PublicWorks::publications()->select('publications.id'))
            ->selectRaw("'publication' as work_type, publications.id as work_id, coalesce(citations, 0) as citations, method, case when review = ? then 1 else 0 end as reviewed, case when year >= ? then 1 else 0 end as recent", [Publication::REVIEWED, self::recent()]);
        // An abstract was accepted by the conference: it counts as reviewed.
        $abstracts = DB::table('conference_abstracts')->join('conferences', 'conferences.id', '=', 'conference_abstracts.conference_id')
            ->whereIn('conference_abstracts.id', PublicWorks::abstracts()->select('conference_abstracts.id'))
            ->selectRaw("'abstract' as work_type, conference_abstracts.id as work_id, 0 as citations, conference_abstracts.method, 1 as reviewed, case when conferences.start_date >= ? then 1 else 0 end as recent", [self::recent().'-01-01']);

        return DB::query()->fromSub($publications->unionAll($abstracts), 'works');
    }

    /** @return array{works: int, reviewed: int, recent: int} */
    public function numbers(): array
    {
        $row = $this->only(self::works(), 'works')->selectRaw('count(*) as n, coalesce(sum(reviewed), 0) as reviewed, coalesce(sum(recent), 0) as recent')->first();

        return ['works' => (int) $row->n, 'reviewed' => (int) $row->reviewed, 'recent' => (int) $row->recent];
    }

    /** @return array<string, int> Method => works, most works first. */
    public function methods(): array
    {
        return self::most($this->only(self::works(), 'works')->whereNotNull('method')->groupBy('method')->selectRaw('method, count(*) as n')->pluck('n', 'method'), Methods::keys());
    }

    /**
     * How many of these works each topic, theme or country has.
     *
     * @param  'topic'|'theme'|'country'  $kind
     * @return array<string, int> Most works first, then in the order of the list.
     */
    public function count(string $kind): array
    {
        $table = self::TABLES[$kind];
        $counts = $this->only(PublicWorks::rows($table), $table)->groupBy($kind)->selectRaw($kind.', count(*) as n')->pluck('n', $kind);
        if ($kind === $this->kind) {
            $counts->forget($this->key);
        }

        return self::most($counts, match ($kind) {
            'topic' => Topics::keys(),
            'theme' => Topics::themeKeys(),
            'country' => collect(Countries::codes())->sort()->values()->all(),
        });
    }

    /** @return Collection<int, Researcher> The public people with the most works here, each with the number `here`. */
    public function people(int $most = 10): Collection
    {
        $here = $this->only(PublicWorks::rows('work_researchers'), 'work_researchers')->groupBy('researcher_id')->selectRaw('researcher_id as person, count(*) as here');

        return People::public()->joinSub($here, 'part', 'part.person', '=', 'researchers.id')->addSelect('part.here')->withCasts(['here' => 'integer'])
            ->orderByDesc('part.here')->orderByDesc('counted.public_works')->orderBy('researchers.slug')->limit($most)->get();
    }

    /** @return Builder Type and id of the works, most cited first, in the order of the drawing. */
    public function byCitations(): Builder
    {
        return $this->only(self::works(), 'works')->select('work_type', 'work_id')->orderByDesc('citations')->orderByDesc('work_type')->orderBy('work_id');
    }

    private function only(Builder $query, string $table): Builder
    {
        return $query->whereExists(fn (Builder $own) => $own->selectRaw('1')->from(self::TABLES[$this->kind].' as own')
            ->whereColumn('own.work_type', $table.'.work_type')->whereColumn('own.work_id', $table.'.work_id')->where('own.'.$this->kind, $this->key));
    }

    /**
     * @param  Collection<string, mixed>  $counts
     * @param  list<string>  $order  Only what is in the fixed list shows.
     * @return array<string, int>
     */
    private static function most(Collection $counts, array $order): array
    {
        $found = [];
        foreach ($order as $key) {
            if (isset($counts[$key])) {
                $found[$key] = (int) $counts[$key];
            }
        }
        // The sort of PHP keeps the order of equal numbers.
        arsort($found);

        return $found;
    }
}
