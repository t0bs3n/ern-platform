<?php

namespace App\Atlas;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Makes the three files the atlas page reads (R9-15, docs/DATA_MODEL.md, "The generated files"). Everything is read in one
 * snapshot, so all numbers fit each other. Only named columns are read: no abstract text, no ORCID, no id of the
 * literature database and nobody who is not public can get into a file by accident.
 */
class AtlasBuilder
{
    /** Places in the list of one work in works.json. */
    public const FIELDS = [
        'title', 'year', 'authors', 'venue', 'address', 'doi', 'citations', 'type', 'reviewed', 'open_access',
        'topics', 'themes', 'method', 'countries', 'people',
    ];

    /** The space between two circles of the drawing. */
    private const GAP = 4;

    private float $until = 0;

    private string $build = '';

    /** @var array<string, array<string, int>> kind => key => place in its list */
    private array $places = [];

    /** @var array<string, array<int, int>> kind => place => number of works */
    private array $tally = [];

    /** @var array<int, int> "a * 100000 + b" => number of works two people wrote together */
    private array $pairs = [];

    /** @var array<int, array<int, int>> the same for two topics */
    private array $shared = [];

    public function __construct(private readonly int $seconds = 180, private readonly int $portion = 500) {}

    /**
     * Makes one build and checks it. It does not open it: that is BuildStatus::publish().
     *
     * @return array{build: string, marks: array{epoch: ?string, stale: ?string}, works: int, reviewed: int}
     *
     * @throws BuildFailed
     */
    public function make(): array
    {
        $this->until = microtime(true) + $this->seconds;
        $this->build = AtlasFiles::newName();
        $this->tally = $this->pairs = $this->shared = [];
        $before = umask(0077);
        try {
            // Read before the folder is there: a close() from now on changes this word and takes the folder away.
            $epoch = BuildStatus::marks()['epoch'];
            AtlasFiles::make($this->build);
            if (DB::transactionLevel() === 0 && in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            [$marks, $meta, $publicWorks] = DB::transaction(function (): array {
                // The marks are the first read: whatever changes after them makes this build old or closes it.
                $marks = BuildStatus::marks();

                return [$marks, ...$this->write()];
            });
            foreach (AtlasFiles::NAMES as $name) {
                $this->goOn();
                AtlasFiles::pack($this->build, $name);
            }
            $this->goOn();
            BuildCheck::run($this->build, $meta, $publicWorks);
        } catch (\Throwable $e) {
            // Closed while it was made: whatever went wrong comes from that. A missing folder alone proves nothing, it is
            // missing on a full web space too.
            $closed = ! $this->isThere() && isset($epoch) && rescue(fn () => BuildStatus::marks()['epoch'] !== $epoch, false, report: false);
            AtlasFiles::delete([$this->build]);

            throw $closed ? new BuildFailed('closed') : $e;
        } finally {
            umask($before);
        }

        return ['build' => $this->build, 'marks' => $marks, 'works' => $meta['counts']['works'], 'reviewed' => $meta['counts']['reviewed']];
    }

    /** @return array{array<string, mixed>, list<int>} the content of meta.json, and the number of works of each person in it */
    private function write(): array
    {
        $publications = PublicWorks::publications()->orderBy('publications.id')->pluck('citations', 'publications.id');
        $abstracts = PublicWorks::abstracts()->orderBy('conference_abstracts.id')->pluck('conference_abstracts.id');
        $count = $publications->count();
        $numbers = [
            'publication' => array_flip($publications->keys()->all()),
            'abstract' => $abstracts->mapWithKeys(fn (int $id, int $at) => [$id => $count + $at])->all(),
        ];
        $citations = array_map(intval(...), $publications->values()->all());

        $people = People::public()->get(['researchers.id', 'name', 'institution', 'map_x', 'map_y', 'slug', 'public_works'])
            ->sort(fn ($a, $b) => [$b->public_works, $a->slug] <=> [$a->public_works, $b->slug])->values();
        $countries = PublicWorks::rows('work_countries')->groupBy('country')->selectRaw('country, count(*) as works')->pluck('works', 'country')
            ->filter(fn ($works, string $code) => Countries::exists($code))->map(fn ($works) => (int) $works)
            ->sortKeys()->sortDesc();
        $this->places = [
            'topic' => array_flip(Topics::keys()), 'theme' => array_flip(Topics::themeKeys()), 'method' => array_flip(Methods::keys()),
            'type' => array_flip(array_keys(Publication::TYPES)), 'country' => array_flip($countries->keys()->all()),
            'person' => array_flip($people->pluck('id')->all()),
        ];

        $links = new WorkLinks($numbers['publication'], $numbers['abstract']);
        $works = new LineFile(AtlasFiles::path($this->build, 'works.json'));
        $linked = new LineFile(AtlasFiles::path($this->build, 'links.json'));
        $counts = array_fill_keys(['works', 'reviewed', 'with_topic', 'with_method', 'with_country', 'with_year'], 0);
        $years = null;
        foreach ($this->portions($numbers) as $portion) {
            $this->goOn();
            $between = $links->of(array_keys($portion), $citations);
            foreach ($portion as $number => $work) {
                $works->add($work);
                $linked->add($between[$number]);
                $counts['works']++;
                $counts['reviewed'] += $work[8];
                $counts['with_topic'] += (int) ($work[10] !== []);
                $counts['with_method'] += (int) ($work[12] !== -1);
                $counts['with_country'] += (int) ($work[13] !== []);
                if ($work[1] !== null) {
                    $counts['with_year']++;
                    $years = [min($years[0] ?? $work[1], $work[1]), max($years[1] ?? $work[1], $work[1])];
                }
                $this->count($work);
            }
        }
        $works->end();
        $linked->end();

        $meta = $this->meta($counts, $years, $countries->all(), $people);
        AtlasFiles::write($this->build, 'meta.json', LineFile::json($meta));

        return [$meta, $people->map(fn ($person) => (int) $person->public_works)->all()];
    }

    /**
     * The works in the order of the file, a portion at a time.
     *
     * @param  array<string, array<int, int>>  $numbers
     * @return \Generator<array<int, list<mixed>>>
     */
    private function portions(array $numbers): \Generator
    {
        $types = $this->places['type'];
        foreach (array_chunk(array_keys($numbers['publication']), $this->portion) as $ids) {
            $rows = $this->rows('publication', $ids);
            $portion = [];
            foreach (Publication::query()->whereKey($ids)->orderBy('id')->get([
                'id', 'title', 'year', 'authors', 'venue', 'slug', 'doi', 'citations', 'type', 'review', 'open_access', 'method',
            ]) as $work) {
                $portion[$numbers['publication'][$work->id]] = [
                    (string) $work->title, $work->year, ShortAuthors::ofLine((string) $work->authors), (string) $work->venue,
                    '/database/'.$work->slug, $work->doi, (int) $work->citations, $types[$work->type] ?? $types['other'],
                    (int) ($work->review === Publication::REVIEWED), (int) $work->open_access, ...$this->sorted($rows, $work->id, $work->method),
                ];
            }
            yield $portion;
        }

        $conferences = Conference::query()->get(['id', 'name', 'slug', 'start_date'])->keyBy('id');
        foreach (array_chunk(array_keys($numbers['abstract']), $this->portion) as $ids) {
            $rows = $this->rows('abstract', $ids);
            $portion = [];
            foreach (ConferenceAbstract::query()->whereKey($ids)->orderBy('id')->get(['id', 'conference_id', 'title', 'authors', 'method']) as $work) {
                $conference = $conferences[$work->conference_id];
                $portion[$numbers['abstract'][$work->id]] = [
                    (string) $work->title, $conference->start_date?->year, ShortAuthors::ofNames($work->authors ?? []), (string) $conference->name,
                    '/conferences/'.$conference->slug.'/abstracts/'.$work->id, null, 0, $types['abstract'],
                    1, 1, ...$this->sorted($rows, $work->id, $work->method),
                ];
            }
            yield $portion;
        }
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, array<int, list<int>>> kind => work => places in the lists
     */
    private function rows(string $type, array $ids): array
    {
        $rows = [];
        foreach (['topic' => 'work_topics', 'theme' => 'work_themes', 'country' => 'work_countries', 'person' => 'work_researchers'] as $kind => $table) {
            $column = $kind === 'person' ? 'researcher_id' : $kind;
            $query = DB::table($table)->where('work_type', $type)->whereIn('work_id', $ids);
            foreach ($query->when($kind === 'person', fn ($people) => $people->orderBy('position')->orderBy('researcher_id'))->get(['work_id', $column]) as $row) {
                $place = $this->places[$kind][$row->{$column}] ?? null;
                if ($place !== null) {
                    $rows[$kind][$row->work_id][] = $place;
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, array<int, list<int>>>  $rows
     * @return array{list<int>, list<int>, int, list<int>, list<int>} The last five places of a work. People stay in the order of the authors.
     */
    private function sorted(array $rows, int $id, ?string $method): array
    {
        $list = function (string $kind) use ($rows, $id): array {
            $places = $rows[$kind][$id] ?? [];
            sort($places);

            return $places;
        };

        return [$list('topic'), $list('theme'), $this->places['method'][$method ?? ''] ?? -1, $list('country'), $rows['person'][$id] ?? []];
    }

    /** @param  list<mixed>  $work */
    private function count(array $work): void
    {
        foreach (['topic' => 10, 'theme' => 11] as $kind => $field) {
            foreach ($work[$field] as $place) {
                $this->tally[$kind][$place] = ($this->tally[$kind][$place] ?? 0) + 1;
            }
        }
        foreach (self::twos($work[10]) as [$a, $b]) {
            $this->shared[$a][$b] = ($this->shared[$a][$b] ?? 0) + 1;
        }
        foreach (self::twos($work[14]) as [$a, $b]) {
            $this->pairs[$a * 100000 + $b] = ($this->pairs[$a * 100000 + $b] ?? 0) + 1;
        }
    }

    /**
     * @param  list<int>  $places
     * @return \Generator<array{int, int}> Every two of them, the smaller first.
     */
    private static function twos(array $places): \Generator
    {
        sort($places);
        foreach ($places as $at => $a) {
            foreach (array_slice($places, $at + 1) as $b) {
                yield [$a, $b];
            }
        }
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array{int, int}|null  $years
     * @param  array<string, int>  $countries
     * @param  Collection<int, Researcher>  $people
     * @return array<string, mixed>
     */
    private function meta(array $counts, ?array $years, array $countries, Collection $people): array
    {
        $topics = $this->places['topic'];
        $works = fn (int $place): int => $this->tally['topic'][$place] ?? 0;
        ksort($this->pairs);
        $relations = [];
        foreach ($this->shared as $a => $others) {
            foreach ($others as $b => $shared) {
                $strength = round($shared / ($works($a) + $works($b) - $shared), 4);
                if ($strength > 0) {
                    $relations[] = [$a, $b, $strength];
                }
            }
        }
        sort($relations);
        $dots = Countries::map();

        return [
            'format' => AtlasFiles::FORMAT, 'day' => now()->utc()->format('Y-m-d'), 'counts' => $counts, 'years' => $years,
            'topics' => array_map(fn (string $key) => [$key, Topics::label($key), Topics::short($key), Topics::about($key), $works($topics[$key])], Topics::keys()),
            'themes' => array_map(fn (string $key) => [$key, Topics::themeLabel($key), $topics[Topics::topicOfTheme($key) ?? ''] ?? -1], Topics::themeKeys()),
            // An object also when it is empty.
            'earlier' => (object) array_map(fn (string $key) => $this->places['theme'][$key], Topics::earlierThemeKeys()),
            'methods' => array_map(fn (string $key) => [$key, Methods::label($key), Methods::short($key), Methods::phrase($key)], Methods::keys()),
            'types' => array_map(null, array_keys(Publication::TYPES), array_values(Publication::TYPES)),
            'countries' => array_map(fn (string $code, int $number) => [$code, Countries::label($code), ...Countries::place($code), $number], array_keys($countries), $countries),
            'people' => $people->map(fn ($person) => [(string) $person->name, (string) $person->institution, $person->map_x, $person->map_y, $person->slug])->all(),
            'coauthors' => array_map(fn (int $pair, int $number) => [intdiv($pair, 100000), $pair % 100000, $number], array_keys($this->pairs), $this->pairs),
            'relations' => $relations,
            'layouts' => array_map(fn (array $layout) => self::circles($layout, array_map($works, $topics)), Topics::layouts()),
            'map' => [...$dots['map'], 'dots' => $dots['dots']],
        ];
    }

    /**
     * The circles keep their places; the area stands for the number of works. As large as they can be without touching,
     * leaving the frame or getting larger than the largest one that was drawn.
     *
     * @param  array{width: int, height: int, topics: array<string, array{float, float, float}>}  $layout
     * @param  array<string, int>  $works
     * @return array{width: int, height: int, topics: list<array{float, float, float}>}
     */
    public static function circles(array $layout, array $works): array
    {
        $scale = INF;
        $largest = max(array_column($layout['topics'], 2));
        $before = [];
        foreach (Topics::keys() as $key) {
            [$x, $y] = $layout['topics'][$key];
            $size = sqrt($works[$key] ?? 0);
            if ($size > 0) {
                $scale = min($scale, min($largest, $x, $y, $layout['width'] - $x, $layout['height'] - $y) / $size);
                foreach ($before as [$otherX, $otherY, $other]) {
                    $scale = min($scale, max(0, hypot($x - $otherX, $y - $otherY) - self::GAP) / ($size + $other));
                }
                $before[] = [$x, $y, $size];
            }
        }

        return ['width' => $layout['width'], 'height' => $layout['height'], 'topics' => array_map(fn (string $key) => [
            $layout['topics'][$key][0], $layout['topics'][$key][1],
            ($works[$key] ?? 0) > 0 ? floor($scale * sqrt($works[$key]) * 10) / 10 : 0,
        ], Topics::keys())];
    }

    private function isThere(): bool
    {
        clearstatcache();

        return is_dir(AtlasFiles::path($this->build));
    }

    /** Between two portions: is there time left, is the site open, and is this build still wanted? */
    private function goOn(): void
    {
        if (! $this->isThere() || app()->isDownForMaintenance()) {
            throw new BuildFailed('closed');
        }
        if (microtime(true) >= $this->until) {
            throw new BuildFailed('time');
        }
    }
}
