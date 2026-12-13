<?php

namespace Database\Seeders;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\Publication;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Invented abstracts for local copies and tests (R4-03): 24 for ERNC26 and 12 for ERNC27. Everything is written
 * by hand from the fixed lists below, never with Faker, so the result is the same on every run and can be
 * checked. No title, name or text comes from a real Book of Abstracts, and every institution ends in "(example)".
 * The real ERNC26 book reaches the live site only through the import (R4-08, SEC-04), never staging.
 *
 * Two ERNC26 rows carry exactly the two withheld titles of docs/DECISIONS.md section 3, so the guard can be
 * seen working: they are published and have no recording, transcript, "in preparation" or agreement. No row
 * has any recording field: an example video id could be a real video. Called by DatabaseSeeder only, never
 * by ContentSeeder. Seeding twice adds nothing: a `ref` that exists is skipped.
 */
class ConferenceSeeder extends Seeder
{
    use LocalOnly;

    private const FIRST = [
        'Orlin', 'Tamsin', 'Bexley', 'Corvin', 'Daphne', 'Eldon', 'Fenna', 'Garrick', 'Hesper', 'Ilsa', 'Jorund', 'Kestrel',
        'Lorcan', 'Mirela', 'Nestor', 'Odalys', 'Pavel', 'Quilla', 'Rowan', 'Selwyn', 'Thessaly', 'Ulric', 'Verity', 'Wystan',
    ];

    private const LAST = [
        'Alderwick', 'Brightmoor', 'Castellane', 'Dunmere', 'Eastcombe', 'Fairbourne', 'Grayhallow', 'Holtby', 'Ingleby',
        'Juniper', 'Kettlewell', 'Lowmarsh', 'Marlowe-Quint', 'Northcote', 'Oakhurst', 'Pennybrook', 'Quarrell', 'Ravensmoor',
        'Stonecroft', 'Thistledown', 'Underhill', 'Vexley', 'Wrenfield', 'Yarrowby',
    ];

    private const INSTITUTIONS = [
        'University of Northmere (example)', 'Lakeside Institute of Play (example)', 'Harbor Vale University (example)',
        'Eastfield College of Media (example)', 'Institute for Invented Studies (example)', 'Westmarch University (example)',
        'Pinewood School of Communication (example)', 'Riverbend University (example)', 'Summit Ridge Institute (example)',
        'Coastline University of Applied Sciences (example)', 'Meadowbrook College (example)', 'Stillwater University (example)',
    ];

    /** Invented subjects, one per abstract that is not a withheld talk (34 in all). */
    private const SUBJECTS = [
        'the lantern leagues of Harbor Vale', 'rituals before the kettle cup final', 'spectators of the invented tide series',
        'coaching habits in the Marlow circuit', 'the midnight ladder at Stillwater', 'volunteers behind the pebble open',
        'cheering styles in the riverbend arena', 'fan letters to the meadow squad', 'rookie camps of the northern lanterns',
        'rule changes in the glass bridge cup', 'travel stories of the cedar tour', 'student clubs at the summit ridge',
        'commentary booths of the lakeside games', 'rankings in the copper kettle series', 'the winter bracket of Eastfield',
        'mentors in the pine hollow league', 'team songs of the coastline cup', 'practice rooms of the invented academy',
        'the borrowed stage of the orchard finals', 'sponsor banners at the tin whistle open', 'shared screens in the village hall',
        'rookie referees of the willow circuit', 'the slow season of the harbor series', 'match diaries from the quiet league',
        'newcomers in the lighthouse ladder', 'tournament food stalls of the fair isle cup', 'the long queue at the paper crane open',
        'family nights at the maple court', 'replay habits among the stonebridge crews', 'rival towns in the thistle trophy',
        'the last row of the amber arena', 'tutorial videos of the bluebell scene', 'old rankings of the foghorn league',
        'small prizes in the weather vane cup',
    ];

    private const TITLE_FORMS = [
        'Watching %s: an invented case study',
        'Notes on %s',
        'What we learned from %s',
        'Seasons of change in %s',
        'Between play and work in %s',
        'Questions about %s',
    ];

    private const KEYWORDS = [
        'fandom', 'community', 'rituals', 'coaching', 'spectatorship', 'volunteers', 'governance', 'learning',
        'media', 'identity', 'travel', 'rules',
    ];

    private const JOURNALS = [
        'Journal of Invented Play (example)', 'Review of Imaginary Games (example)', 'Annals of Example Culture (example)',
        'Studies in Make-Believe Sport (example)',
    ];

    private const REFERENCE_TITLES = [
        'Gathering around small screens', 'How a crowd learns the rules', 'Practice and patience in teams',
        'Who keeps the score', 'Stories told after the match', 'Quiet work behind the stage',
    ];

    private const SENTENCES = [
        'Introduction' => [
            'Communities around this case have grown quickly, and little is written about how they organize themselves.',
            'Observers often describe the scene as new, yet its habits resemble older ones.',
            'This talk starts from a simple puzzle: why do people keep coming back?',
        ],
        'Purpose' => [
            'The aim is to describe what participants do and what they say about it.',
            'We ask how newcomers find a place and how long it takes.',
            'The purpose is to offer a first, careful map of the case.',
        ],
        'Methods' => [
            'We combined short interviews with notes taken at events and a review of public posts.',
            'Twelve invented participants took part in a series of group conversations.',
            'The material was read several times and sorted by recurring themes.',
        ],
        'Results' => [
            'Three themes stand out: shared routines, mutual help and a strong sense of place.',
            'Most participants named a mentor or a friend who made the first step easier.',
            'Differences between groups were smaller than expected.',
        ],
        'Practical Implications' => [
            'Organizers can plan welcoming moments and keep the rules easy to find.',
            'Clubs may gain from naming a contact person for newcomers.',
            'Small changes in how events are announced could reach more people.',
        ],
        'Conclusion' => [
            'The case shows that care for the community matters as much as the games themselves.',
            'More work is needed, and we invite others to compare their own cases.',
            'We close with three questions for future research.',
        ],
    ];

    public function run(): void
    {
        $this->ensureLocal();

        $this->seed('ernc26', 'EX26', 24, true);
        $this->seed('ernc27', 'EX27', 12, false);
        $this->claims();
    }

    /**
     * Two invented author claims (R4-35), only when the invented members of MemberSeeder are there: one confirmed (the
     * link shows on the abstract page and the researcher page) and one that waits for the conference team. Both
     * members and both abstracts are invented. A claim that exists is skipped.
     */
    private function claims(): void
    {
        $rows = [['Rafael', 'Monteiro', 'EX26-02', ConferenceAbstractClaim::CONFIRMED], ['Ji-ho', 'Baek', 'EX26-06', ConferenceAbstractClaim::OPEN]];
        foreach ($rows as [$first, $last, $ref, $status]) {
            $member = User::where('first_name', $first)->where('last_name', $last)->first();
            $abstract = ConferenceAbstract::where('ref', $ref)->first();
            if ($member === null || $abstract === null || ! is_array($abstract->authors) || $abstract->authors === []) {
                continue;
            }
            if (ConferenceAbstractClaim::where('user_id', $member->id)->where('conference_abstract_id', $abstract->id)->exists()) {
                continue;
            }
            $confirmed = $status === ConferenceAbstractClaim::CONFIRMED;
            (new ConferenceAbstractClaim)->forceFill([
                'conference_abstract_id' => $abstract->id,
                'user_id' => $member->id,
                'author_position' => 0,
                'author_name' => (string) $abstract->authors[0],
                'note' => $confirmed ? null : 'An invented note: I presented this talk with my team.',
                'status' => $status,
                'confirmed_position' => $confirmed ? 0 : null,
                'decided_at' => $confirmed ? now() : null,
            ])->save();
        }
    }

    private function seed(string $slug, string $prefix, int $count, bool $withBook): void
    {
        $conference = Conference::where('slug', $slug)->first();
        if ($conference === null) {
            return;
        }

        $dois = Publication::published()->whereNotNull('doi')->orderBy('id')->get(['title', 'year', 'doi'])->all();
        $subjects = $withBook ? 0 : 22;

        for ($i = 0; $i < $count; $i++) {
            $ref = sprintf('%s-%02d', $prefix, $i + 1);
            if (ConferenceAbstract::where('conference_id', $conference->id)->where('ref', $ref)->exists()) {
                continue;
            }

            // The two withheld talks of ERNC26, at fixed places in the book.
            $withheld = $withBook ? [3 => 0, 10 => 1][$i] ?? null : null;
            $title = $withheld !== null ? WithheldTalks::TITLES[$withheld] : $this->titleFor($subjects++);
            $offset = $withBook ? 0 : 30;
            $authors = $this->authors($i + $offset);

            $abstract = new ConferenceAbstract([
                'ref' => $ref,
                'position' => $i + 1,
                'title' => $title,
                'byline' => $this->byline($authors, self::INSTITUTIONS[($i * 5 + $offset) % count(self::INSTITUTIONS)]),
                'authors' => $authors,
                'sections' => $this->sections($i + $offset, $withBook && $i === 5, $withBook && $i === 9),
                'keywords' => $this->keywords($i + $offset),
                'references' => $this->references($i + $offset, $dois),
                'format' => $this->format($i, $withBook),
                'book_page' => $withBook ? 7 + $i * 2 : null,
            ]);
            $abstract->forceFill(['status' => $this->status($i, $withBook)]);
            $abstract->conference()->associate($conference);
            $abstract->save();
        }
    }

    private function titleFor(int $n): string
    {
        $form = self::TITLE_FORMS[$n % count(self::TITLE_FORMS)];
        $subject = self::SUBJECTS[$n % count(self::SUBJECTS)];

        return ucfirst(sprintf($form, $subject));
    }

    /** @return list<string> One to four invented names, never the same twice in one abstract. */
    private function authors(int $n): array
    {
        $names = [];
        foreach (range(0, $n % 4) as $k) {
            $names[] = self::FIRST[($n * 3 + $k * 7) % count(self::FIRST)].' '.self::LAST[($n * 5 + $k * 11) % count(self::LAST)];
        }

        return array_values(array_unique($names));
    }

    /** @param  list<string>  $authors */
    private function byline(array $authors, string $institution): string
    {
        $last = array_pop($authors);
        $names = $authors === [] ? $last : implode(', ', $authors).' and '.$last;

        return $names.', '.$institution;
    }

    /** @return list<array{heading: string, text: string}> */
    private function sections(int $n, bool $twoParagraphs, bool $firstWithoutHeading): array
    {
        $sections = [];
        if ($firstWithoutHeading) {
            $sections[] = ['heading' => '', 'text' => 'A short opening note, printed before the first heading.'];
        }
        foreach (self::SENTENCES as $heading => $sentences) {
            $text = $sentences[$n % 3];
            if (($n + strlen($heading)) % 2 === 0) {
                $text .= ' '.$sentences[($n + 1) % 3];
            }
            if ($twoParagraphs && $heading === 'Methods') {
                $text = $sentences[0]."\n\n".$sentences[1];
            }
            $sections[] = ['heading' => $heading, 'text' => $text];
        }

        return $sections;
    }

    /** @return list<string> Two to four from the fixed list. */
    private function keywords(int $n): array
    {
        $out = [];
        foreach (range(0, 1 + $n % 3) as $k) {
            $out[] = self::KEYWORDS[($n * 5 + $k * 3) % count(self::KEYWORDS)];
        }

        return array_values(array_unique($out));
    }

    /**
     * Two invented lines, and in every third abstract one line from a seeded publication (title, year and DOI only).
     *
     * @param  list<Publication>  $dois
     * @return list<string>
     */
    private function references(int $n, array $dois): array
    {
        $lines = [];
        foreach ([0, 1] as $k) {
            $lines[] = sprintf(
                '%s, %s. (%d). %s. %s, %d(%d).',
                self::LAST[($n * 2 + $k * 9 + 3) % count(self::LAST)],
                chr(65 + ($n + $k * 4) % 26),
                2012 + ($n + $k * 3) % 14,
                self::REFERENCE_TITLES[($n + $k * 2) % count(self::REFERENCE_TITLES)],
                self::JOURNALS[($n + $k) % count(self::JOURNALS)],
                1 + ($n + $k) % 12,
                1 + ($n * 2 + $k) % 4,
            );
        }
        if ($n % 3 === 0 && $dois !== []) {
            $pub = $dois[intdiv($n, 3) % count($dois)];
            $lines[] = $pub->title.' ('.$pub->year.'). https://doi.org/'.$pub->doi;
        }

        return $lines;
    }

    private function format(int $i, bool $withBook): string
    {
        if ($withBook) {
            return match (true) {
                in_array($i, [4, 12, 18], true) => 'online',
                $i === 7 => 'panel',
                default => 'talk',
            };
        }

        return match ($i) {
            5 => 'online',
            9 => 'poster',
            default => 'talk',
        };
    }

    private function status(int $i, bool $withBook): string
    {
        if ($withBook) {
            return match ($i) {
                22 => ConferenceAbstract::DRAFT,
                23 => ConferenceAbstract::HIDDEN,
                default => ConferenceAbstract::PUBLISHED,
            };
        }

        return $i >= 8 ? ConferenceAbstract::DRAFT : ConferenceAbstract::PUBLISHED;
    }
}
