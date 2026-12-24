<?php

namespace Database\Seeders;

use App\Atlas\Countries;
use App\Atlas\Topics;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * As many works, people and links as the real literature database has, all invented (R9-26), to measure how quick the pages are:
 * `php artisan migrate:fresh && php artisan db:seed --class=VolumeSeeder`, in an empty local database. Not part of DatabaseSeeder.
 */
class VolumeSeeder extends Seeder
{
    use LocalOnly;

    private const WORDS = ['invented', 'esports', 'players', 'training', 'performance', 'streaming', 'audience', 'motivation', 'health', 'coaching', 'teams', 'learning',
        'community', 'économie', 'analysis', 'model', 'survey', 'review', 'gender', 'governance', 'education', 'anxiety', 'cognition', 'market', 'spectators', 'fairness',
        'sleep', 'reaction', 'loyalty', 'sponsorship', 'Prüfung', 'league', 'identity', 'media', 'law', 'betting'];

    private const NAMES = ['Alder', 'Brookmoor', 'Castell', 'Dunmere', 'Eastvale', 'Fennimore', 'Glasswater', 'Hollis', 'Ingleby', 'Juniper', 'Kestrel', 'Lindqvist',
        'Møller', 'Northcote', 'Osterfeld', 'Pemberley', 'Quillon', 'Ravenscar', 'Stormont', 'Thornbury'];

    public function __construct(private readonly int $works = 12300, private readonly int $people = 1300, private readonly int $links = 95000) {}

    public function run(): void
    {
        $this->ensureLocal();
        if (Publication::query()->exists() || Researcher::query()->exists()) {
            $this->command?->error('This needs an empty database: php artisan migrate:fresh');

            return;
        }
        // Always the same numbers, so that two runs can be compared.
        $dice = new Randomizer(new Mt19937(926));
        DB::transaction(function () use ($dice): void {
            $this->people($dice);
            $this->works($dice);
            $this->links($dice);
            $this->member();
        });
    }

    private function people(Randomizer $dice): void
    {
        $rows = [];
        for ($i = 1; $i <= $this->people; $i++) {
            $family = self::NAMES[$i % 20].($i > 20 ? '-'.self::NAMES[intdiv($i, 20) % 20] : '');
            $name = ['Ada', 'Bo', 'Cem', 'Dana', 'Eli', 'Fay', 'Gus', 'Hana'][$dice->getInt(0, 7)].' '.$family;
            $rows[] = [
                'id' => $i, 'name' => $name, 'family_name' => $family, 'match_name' => Str::lower(Str::ascii($family.' '.$name)), 'slug' => 'volume-person-'.$i,
                'institution' => 'University of '.self::NAMES[$dice->getInt(0, 19)].' (example)', 'state' => Researcher::SHOWN, 'literature_key' => 'volume-p'.$i,
            ];
        }
        $this->insert('researchers', $rows, true);
    }

    private function works(Randomizer $dice): void
    {
        [$topics, $codes] = [Topics::keys(), Countries::codes()];
        $rows = $inTopics = $inThemes = $inCountries = $by = [];
        for ($i = 1; $i <= $this->works; $i++) {
            // A group of six writes together, the first groups much more than the others.
            $group = (int) floor(($dice->getInt(0, 9999) / 10000) ** 1.6 * intdiv($this->people, 6));
            $writers = array_values(array_unique(array_map(fn () => $group * 6 + $dice->getInt(1, 6), range(1, $dice->getInt(1, 4)))));
            $hidden = $i % 5 === 1;
            // Every hundredth entry occurs twice, for the page of the duplicates.
            $twin = $i % 100 === 0 ? $rows[$i - 2] : null;
            $rows[] = [
                'id' => $i, 'slug' => 'volume-'.$i, 'type' => ['article', 'article', 'chapter', 'proceedings', 'thesis', 'preprint'][$i % 6],
                'title' => $twin['title'] ?? ucfirst($this->words($dice, $dice->getInt(6, 16))).' ('.$i.')',
                'authors' => $twin['authors'] ?? Arr::join(array_map(fn (int $id) => self::NAMES[$id % 20].', A.', $writers), ', ', ', & '), 'year' => 2026 - (int) floor(($dice->getInt(0, 999) / 1000) ** 2 * 20),
                'venue' => 'Journal of Invented Studies '.$dice->getInt(1, 400).' (example)', 'doi' => $i % 3 ? '10.99999/volume.'.$i : null,
                'abstract' => $i % 7 === 0 ? $this->words($dice, 180) : null, 'language' => 'en', 'keywords' => null,
                'status' => $hidden ? Publication::HIDDEN : Publication::PUBLISHED, 'review' => $hidden ? Publication::UNCLEAR : ($i % 4 ? Publication::OPEN : Publication::REVIEWED),
                'source' => 'literature', 'literature_id' => 'volume-'.$i, 'citations' => (int) floor(($dice->getInt(1, 1000) / 1000) ** 8 * 900), 'open_access' => $i % 2, 'method' => $i % 3 ? 'survey' : null,
            ];
            $work = ['work_type' => 'publication', 'work_id' => $i];
            foreach (array_unique([$topics[$i % 20], $topics[$dice->getInt(0, 19)]]) as $topic) {
                $inTopics[] = $work + ['topic' => $topic];
                $themes = Topics::themesOf($topic);
                $inThemes[] = $work + ['theme' => $themes[$dice->getInt(0, count($themes) - 1)]];
            }
            foreach (array_unique([$codes[$dice->getInt(0, 30)], $codes[$dice->getInt(0, 60)]]) as $code) {
                $inCountries[] = $work + ['country' => $code];
            }
            foreach ($writers as $n => $id) {
                if ($id <= $this->people) {
                    $by[] = $work + ['researcher_id' => $id, 'position' => $n + 1];
                }
            }
        }
        $this->insert('publications', $rows, true);
        $this->insert('work_topics', $inTopics);
        $this->insert('work_themes', $inThemes);
        $this->insert('work_countries', $inCountries);
        $this->insert('work_researchers', $by);
    }

    private function links(Randomizer $dice): void
    {
        $rows = [];
        while (count($rows) < $this->links) {
            [$from, $to] = [$dice->getInt(1, $this->works), $dice->getInt(1, $this->works)];
            if ($from !== $to) {
                $rows[$from.'-'.$to] = ['from_id' => 'volume-'.$from, 'to_id' => 'volume-'.$to, 'kind' => count($rows) % 3 ? 'cites' : 'similar'];
            }
        }
        $this->insert('work_links', array_values($rows));
    }

    /** Somebody with a full library, for "Download my data". */
    private function member(): void
    {
        $member = User::factory()->create(['first_name' => 'Vera', 'last_name' => 'Volume', 'email' => 'volume@example.test', 'password' => Hash::make(config('ern.seed_password') ?: Str::random(40)), 'listed_in_directory' => true]);
        $member->savedPublications()->attach(range(1, min(2000, $this->works)));
    }

    private function words(Randomizer $dice, int $count): string
    {
        $words = [];
        for ($i = 0; $i < $count; $i++) {
            $words[] = self::WORDS[$dice->getInt(0, count(self::WORDS) - 1)];
        }

        return implode(' ', $words);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function insert(string $table, array $rows, bool $dated = false): void
    {
        $times = $dated ? ['created_at' => now(), 'updated_at' => now()] : [];
        foreach (array_chunk($rows, 500) as $part) {
            DB::table($table)->insert(array_map(fn (array $row) => $row + $times, $part));
        }
    }
}
