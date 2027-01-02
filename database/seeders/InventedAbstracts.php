<?php

namespace Database\Seeders;

use App\Models\Publication;

/**
 * The fixed lists and rules that make invented abstracts: for local copies and tests (ConferenceSeeder) and for the example
 * data on staging (App\ExampleData\ExampleData, R1-96). The same number always gives the same text. It writes nothing and needs nothing that is not on the server.
 */
final class InventedAbstracts
{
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

    public static function institution(int $n): string
    {
        return self::INSTITUTIONS[$n % count(self::INSTITUTIONS)];
    }

    public static function title(int $n): string
    {
        $form = self::TITLE_FORMS[$n % count(self::TITLE_FORMS)];
        $subject = self::SUBJECTS[$n % count(self::SUBJECTS)];

        return ucfirst(sprintf($form, $subject));
    }

    /** @return list<string> One to four invented names, never the same twice in one abstract. */
    public static function authors(int $n): array
    {
        $names = [];
        foreach (range(0, $n % 4) as $k) {
            $names[] = self::FIRST[($n * 3 + $k * 7) % count(self::FIRST)].' '.self::LAST[($n * 5 + $k * 11) % count(self::LAST)];
        }

        return array_values(array_unique($names));
    }

    /** @param  list<string>  $authors */
    public static function byline(array $authors, string $institution): string
    {
        $last = array_pop($authors);
        $names = $authors === [] ? $last : implode(', ', $authors).' and '.$last;

        return $names.', '.$institution;
    }

    /** @return list<array{heading: string, text: string}> */
    public static function sections(int $n, bool $twoParagraphs, bool $firstWithoutHeading): array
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
    public static function keywords(int $n): array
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
    public static function references(int $n, array $dois): array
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
}
