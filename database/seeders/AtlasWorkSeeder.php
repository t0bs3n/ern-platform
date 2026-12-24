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

    /**
     * The 40 invented people (R9-08): name, family name, as the author line writes them. The first 14 write most of the
     * works. ResearcherSeeder makes a record of each and connects it with the works that authorsOf() names.
     */
    public const PEOPLE = [
        ['Alva Quillmere', 'Quillmere', 'Quillmere, A.'], ['Bram C. Tarnbrook', 'Tarnbrook', 'Tarnbrook, B. C.'],
        ['Daria Osterhazel', 'Osterhazel', 'Osterhazel, D.'], ['Emre Fenwillow', 'Fenwillow', 'Fenwillow, E.'],
        ['Farah Marrowby', 'Marrowby', 'Marrowby, F.'], ['Goran Ilvermoor', 'Ilvermoor', 'Ilvermoor, G.'],
        ['Hedda I. Sandhollow', 'Sandhollow', 'Sandhollow, H. I.'], ['Jonne Brackenridge-Vale', 'Brackenridge-Vale', 'Brackenridge-Vale, J.'],
        ['Kerstin Lindenquay', 'Lindenquay', 'Lindenquay, K.'], ['Luca Oakmantle', 'Oakmantle', 'Oakmantle, L.'],
        ['Mirela Pellwater', 'Pellwater', 'Pellwater, M.'], ['Noor Rushforde', 'Rushforde', 'Rushforde, N.'],
        ['Ondine Thornabel', 'Thornabel', 'Thornabel, O.'], ['Piet Wexlight', 'Wexlight', 'Wexlight, P.'],
        // 14 has four works, one of them hidden. 15 has exactly three.
        ['Robin Fernhollow', 'Fernhollow', 'Fernhollow, R.'], ['Robin Fernhollow', 'Fernhollow', 'Fernhollow, R.'],
        ['Søren Ørbekk', 'Ørbekk', 'Ørbekk, S.'], ['Kim van der Mistel', 'van der Mistel', 'van der Mistel, K.'],
        ['Ji-ho Baekrim', 'Baekrim', 'Baekrim, J.-h.'], ['見本 花子', '見本', '見本, 花.'],
        ['Tilda Ashgrove', 'Ashgrove', 'Ashgrove, T.'], ['Ugo Bellmarsh', 'Bellmarsh', 'Bellmarsh, U.'],
        ['Vesna Copperfield-Moss', 'Copperfield-Moss', 'Copperfield-Moss, V.'], ['Wim Dunmeadow', 'Dunmeadow', 'Dunmeadow, W.'],
        ['Xenia Elderquist', 'Elderquist', 'Elderquist, X.'], ['Yusuf Foxhaven', 'Foxhaven', 'Foxhaven, Y.'],
        ['Zoë Glimmerstedt', 'Glimmerstedt', 'Glimmerstedt, Z.'], ['Aino Hollowbeck', 'Hollowbeck', 'Hollowbeck, A.'],
        ['Benno Ironwick', 'Ironwick', 'Ironwick, B.'], ['Celia Juniperus', 'Juniperus', 'Juniperus, C.'],
        ['Dov Kestrelman', 'Kestrelman', 'Kestrelman, D.'], ['Edda Larkspire', 'Larkspire', 'Larkspire, E.'],
        ['Finn Mossgarten', 'Mossgarten', 'Mossgarten, F.'], ['Greta Nettlefold', 'Nettlefold', 'Nettlefold, G.'],
        ['Hugo Otterbourne', 'Otterbourne', 'Otterbourne, H.'], ['Ines Plumhurst', 'Plumhurst', 'Plumhurst, I.'],
        ['Jaro Quenthorpe', 'Quenthorpe', 'Quenthorpe, J.'], ['Kaja Ravensholt', 'Ravensholt', 'Ravensholt, K.'],
        // 38 is held, because 39 objected.
        ['R. Silverquist', 'Silverquist', 'Silverquist, R.'], ['Rowan Silverquist', 'Silverquist', 'Silverquist, R.'],
    ];

    /** Which works the people have that the seeder needs with exact numbers. Works from number 48 on are hidden. */
    private const EXACT = [14 => [0, 1, 24, 48], 15 => [2, 12, 36], 38 => [3, 4, 5, 6], 39 => [7, 8, 9, 10, 11]];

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

    /**
     * Who wrote work number $i, as places in PEOPLE. The first author gives the work its address.
     *
     * @return list<int>
     */
    public static function authorsOf(int $i): array
    {
        $people = array_slice(array_values(array_unique([$i % 14, ($i + 1) % 14, ($i * 3 + 5) % 14])), 0, 1 + $i % 3);
        foreach (self::EXACT as $person => $works) {
            if (in_array($i, $works, true)) {
                $people[] = $person;
            }
        }
        $people[] = 16 + $i % 22;

        return $people;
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
        $people = array_map(fn (int $n) => self::PEOPLE[$n][2], self::authorsOf($i));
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
