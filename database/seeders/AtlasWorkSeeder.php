<?php

namespace Database\Seeders;

use App\Atlas\Methods;
use App\Atlas\Topics;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * 60 invented works as they come from the literature database (R9-03), in all four states of the review, and topics
 * for twelve ERNC26 abstracts. Every person, title and venue is invented. Local and tests only.
 */
class AtlasWorkSeeder extends Seeder
{
    use LocalOnly;

    private const PEOPLE = [
        'Quillmere, A.', 'Tarnbrook, B. C.', 'Osterhazel, D.', 'Fenwillow, E.', 'Marrowby, F.', 'Ilvermoor, G.', 'Sandhollow, H. I.',
        'Brackenridge-Vale, J.', 'Lindenquay, K.', 'Oakmantle, L.', 'Pellwater, M.', 'Rushforde, N.', 'Thornabel, O.', 'Wexlight, P.',
    ];

    private const COUNTRIES = ['DE', 'US', 'GB', 'KR', 'JP', 'SE', 'BR', 'AU', 'CA', 'ES', 'FI', 'CN', 'ZA', 'PL'];

    private const TITLES = ['%s in amateur esports teams', 'What players say about %s', '%s: a survey of three invented leagues'];

    public function run(): void
    {
        $this->ensureLocal();

        for ($i = 0; $i < 60; $i++) {
            $this->work($i);
        }

        $abstracts = ConferenceAbstract::query()->whereRelation('conference', 'slug', 'ernc26')->where('status', ConferenceAbstract::PUBLISHED)
            ->doesntHave('workTopics')->inBookOrder()->limit(12)->get();
        foreach ($abstracts as $i => $abstract) {
            $topic = Topics::keys()[($i * 3) % 20];
            $abstract->setTopics([$topic]);
            $abstract->setThemes(array_slice(Topics::themesOf($topic), 0, 1));
            $abstract->setCountries([self::COUNTRIES[$i]]);
            $abstract->setMethod(Methods::keys()[$i % 7]);
            $abstract->save();
        }
    }

    private function work(int $i): void
    {
        $id = sprintf('seed-w%03d', $i + 1);
        if (Publication::where('literature_id', $id)->exists()) {
            return;
        }

        $topic = Topics::keys()[$i % 20];
        $type = array_keys(Publication::TYPES)[$i % 10];
        $doi = $i % 6 === 5 ? null : sprintf('10.9999/atlas.%03d', $i + 1);
        $review = match (true) {
            $i < 20 => Publication::REVIEWED,
            $i < 48 => Publication::OPEN,
            $i < 56 => Publication::UNCLEAR,
            default => Publication::OUT,
        };
        $people = array_map(fn (int $n) => self::PEOPLE[$n % 14], [$i, $i + 1, $i * 3 + 5]);
        $people = array_slice(array_values(array_unique($people)), 0, 1 + $i % 3);
        $last = array_pop($people);

        $work = Publication::createWithUniqueSlug([
            'type' => $type,
            // One title with signs that a page must never take for markup.
            'title' => $i === 7 ? 'The "clutch" moment & other <b>bold</b> calls: an invented study' : sprintf(self::TITLES[intdiv($i, 20)], Topics::short($topic)),
            'authors' => ($people === [] ? '' : implode(', ', $people).', & ').$last,
            'year' => 2014 + $i % 13,
            'venue' => $i % 11 === 5 ? '' : match ($type) {
                'thesis' => 'Doctoral dissertation, University of Harbor Lights (example)',
                'book', 'chapter', 'report', 'working_paper' => 'Harbor Lights Press (example)',
                'proceedings', 'abstract' => 'Proceedings of the Invented Games Conference (example)',
                'preprint' => 'Invented Preprint Server (example)',
                default => 'Journal of Invented Esports Studies (example), '.(1 + $i % 9).'('.(1 + $i % 4).')',
            },
            'doi' => $doi,
            'url' => $doi === null ? 'https://example.org/atlas/'.$id : null,
            'language' => $i % 9 === 4 ? 'de' : 'en',
            'topic' => null,
            'open_access' => $i % 2 === 0,
            'source' => 'literature',
            'added_at' => null,
            'checked_at' => null,
        ], [
            'literature_id' => $id,
            'status' => in_array($review, [Publication::UNCLEAR, Publication::OUT], true) ? Publication::HIDDEN : Publication::PUBLISHED,
            'review' => $review,
            'reviewed_at' => $review === Publication::REVIEWED || $review === Publication::OUT ? '2026-12-01 10:00:00' : null,
            'method' => Methods::keys()[$i % 8] ?? null,
            'citations' => $i % 5 === 0 ? null : ($i * 7) % 120,
            'citations_on' => $i % 5 === 0 ? null : '2026-12-01',
        ]);

        // A few works have no topic, some have two or three.
        $topics = in_array($i, [23, 37, 45], true) ? [] : array_slice([$topic, Topics::keys()[($i + 7) % 20], Topics::keys()[($i + 12) % 20]], 0, 1 + ($i % 4 === 0 ? 2 : $i % 2));
        $games = array_values(array_filter(Topics::themeKeys(), fn (string $key) => Topics::topicOfTheme($key) === null));
        $work->setTopics($topics);
        $work->setThemes($topics === [] ? [] : [Topics::themesOf($topic)[0], ...($i % 4 === 0 ? [$games[$i % 20]] : [])]);
        $work->setCountries(array_unique([self::COUNTRIES[$i % 14], self::COUNTRIES[($i * ($i % 3)) % 14]]));
    }
}
