<?php

namespace App\ExampleData;

use App\Models\User;

/**
 * The fixed texts of the example data on staging (R1-96). Everything is invented: no real person, abstract or publication is named,
 * and every title, theme or institution says "(example)". The abstracts come from Database\Seeders\InventedAbstracts.
 */
final class ExampleContent
{
    public const CONFERENCE_SLUG = 'example26';

    public const ABSTRACT_PREFIX = 'EX-';

    public const ABSTRACTS = 20;

    /** @return array<string, mixed> */
    public static function conference(): array
    {
        return [
            'slug' => self::CONFERENCE_SLUG,
            'name' => 'EXAMPLE26',
            'title' => 'Example Conference 2026',
            'theme' => 'Small Leagues, Long Stories (example)',
            'place' => 'Northmere (example)',
            'mode' => 'Hybrid',
            'host' => 'University of Northmere (example)',
            'start_date' => '2026-12-07',
            'end_date' => '2026-12-08',
            'status' => 'past',
            'timezone' => 'Europe/Berlin',
            'time_label' => 'Berlin time',
            'key_dates' => [],
            'summary' => "**This conference is invented.** It stands on the test site only, so that testers see how a past conference looks with its abstracts and its program.\n\nFor two days, invented researchers from invented universities talked about invented leagues. No talk, no person and no result on these pages is real.",
            'program_published_at' => '2026-11-20 09:00:00',
        ];
    }

    /** name, level, link, agreed on. No logos. */
    public const SPONSORS = [
        ['University of Northmere (example)', 'host', 'https://example.org/university', '2026-09-01'],
        ['Lantern Games Studio (example)', 'main', 'https://example.org/studio', '2026-09-15'],
        ['Tin Whistle Arena (example)', 'sponsor', 'https://example.org/arena', '2026-10-02'],
    ];

    public const ROOMS = ['Room Lantern (example)', 'Room Harbor (example)'];

    /**
     * date, start, end, kind, title, then either the room with its talks by number and the minutes of each, or one item (title, who).
     *
     * @var list<array{string, string, string, string, string, ?array{room: ?int, talks?: list<int>, minutes?: int, item?: array{string, ?string}}}>
     */
    public const SESSIONS = [
        ['2026-12-07', '09:00', '09:30', 'plenary', 'Opening', ['room' => 0, 'item' => ['Welcome to Northmere', 'The invented program team']]],
        ['2026-12-07', '09:30', '11:00', 'parallel', 'Fans and communities', ['room' => 0, 'talks' => [1, 2, 3], 'minutes' => 30]],
        ['2026-12-07', '09:30', '11:00', 'parallel', 'Teams and training', ['room' => 1, 'talks' => [4, 5, 6], 'minutes' => 30]],
        ['2026-12-07', '11:00', '11:30', 'break', 'Coffee break', null],
        ['2026-12-07', '11:30', '13:00', 'parallel', 'Places and events', ['room' => 0, 'talks' => [7, 8, 9], 'minutes' => 30]],
        ['2026-12-07', '11:30', '13:00', 'parallel', 'Rules and rankings', ['room' => 1, 'talks' => [10, 11, 12], 'minutes' => 30]],
        ['2026-12-08', '09:30', '11:00', 'parallel', 'Learning and mentoring', ['room' => 0, 'talks' => [13, 14, 15], 'minutes' => 30]],
        ['2026-12-08', '09:30', '11:00', 'parallel', 'Media and memories', ['room' => 1, 'talks' => [16, 17, 18], 'minutes' => 30]],
        ['2026-12-08', '11:00', '11:30', 'break', 'Coffee break', null],
        ['2026-12-08', '11:30', '12:10', 'parallel', 'Online session', ['room' => null, 'talks' => [19, 20], 'minutes' => 20]],
        ['2026-12-08', '12:10', '12:30', 'plenary', 'Closing', ['room' => 0, 'item' => ['Thank you and goodbye', 'The invented program team']]],
    ];

    /** By the number of the talk, everything else is a talk. */
    public const FORMATS = [8 => 'panel', 19 => 'online', 20 => 'online'];

    /** Days from the day of loading. title, kind, in how many days, start, end, place, link */
    public const EVENTS = [
        ['Example evening: questions to an invented researcher (example)', 'Association', 21, '18:00', '19:00', 'Online (example)', null],
        ['Example deadline: proposals for the invented workshop (example)', 'Deadline', 35, null, null, 'For testers only', null],
    ];

    /** The address of an example member. The blanks are on purpose: no mail server ever gets it (App\Rules\SendableAddress). */
    public static function email(int $number): string
    {
        return sprintf('no mail %02d@example.org', $number);
    }

    /** @var list<array{string, string, string, string, string, string, bool, bool}> first, last, institution, country, career stage, interests, ordinary, open to collaboration */
    public const MEMBERS = [
        ['Alva', 'Quillmere', 'University of Northmere (example)', 'Norway', 'Professor', 'Fan communities, events', true, true],
        ['Bram', 'Tarnbrook', 'Harbor Vale University (example)', 'Netherlands', 'Researcher with a PhD', 'Coaching, team communication', true, false],
        ['Daria', 'Osterhazel', 'Lakeside Institute of Play (example)', 'Germany', 'PhD student', 'Women in esports, qualitative methods', true, true],
        ['Emre', 'Fenwillow', 'Westmarch University (example)', 'Turkey', 'PhD student', 'Streaming, language', true, false],
        ['Goran', 'Ilvermoor', 'Riverbend University (example)', 'Croatia', 'Researcher with a PhD', 'Governance, integrity', true, true],
        ['Hedda', 'Sandhollow', 'Eastfield College of Media (example)', 'Sweden', 'Student', 'Broadcasting, commentary', false, false],
        ['Isko', 'Lindenquay', 'Institute for Invented Studies (example)', 'Austria', 'Professor', 'Esports economics, sponsorship', true, false],
        ['Noor', 'Rushforde', 'Coastline University of Applied Sciences (example)', 'Canada', 'Researcher with a PhD', 'Player health, training load', true, true],
        ['Ondine', 'Thornabel', 'Meadowbrook College (example)', 'France', 'PhD student', 'Education, youth clubs', true, false],
        ['Piet', 'Wexlight', 'Summit Ridge Institute (example)', 'South Africa', 'Practitioner in industry', 'Tournament operations', false, true],
        ['Tilda', 'Ashgrove', 'Stillwater University (example)', 'Australia', 'Researcher with a PhD', 'Game studies, design', true, false],
        ['Frida', 'Foxhaven', 'Pinewood School of Communication (example)', 'Brazil', 'Other', 'Esports journalism', true, true],
    ];

    /** @return list<array<string, string>> */
    public static function units(): array
    {
        return [
            [
                'slug' => 'example-unit-how-a-league-tells-its-story',
                'title' => 'How a Small League Tells Its Story (example)',
                'speaker_line' => 'Alva Quillmere, University of Northmere (example)',
                'topic' => 'Community and culture',
                'level' => 'Bachelor and Master',
                'prerequisites' => 'None',
                'brief_start' => 'This unit is invented. It shows testers how a teaching unit looks.',
                'brief_purpose' => 'Students learn to read the stories that an invented league tells about itself.',
                'brief_conclusion' => 'A story about a league is a choice: it shows some people and leaves out others.',
                'outcomes' => "Describe how a league presents itself to newcomers\nCompare two stories about the same event\nName who is missing in a story",
                'questions_before' => "Which league or club do you know well, and what does it say about itself?\nWho usually speaks for a league?",
                'questions_seminar' => "What changes when the fans tell the story instead of the organizers?\nWhich sources would you need to check the story of a league?\nWhat would a fair story look like?",
                'activity' => 'In groups, students write the story of one invented match in five sentences: once for the winners, once for the volunteers.',
            ],
            [
                'slug' => 'example-unit-planning-a-first-study',
                'title' => 'Planning a First Study With Players (example)',
                'speaker_line' => 'Noor Rushforde, Coastline University of Applied Sciences (example)',
                'topic' => 'Research methods',
                'level' => 'Master',
                'prerequisites' => 'A first course in research methods',
                'brief_start' => 'This unit is invented. It shows testers how a teaching unit looks.',
                'brief_purpose' => 'Students plan a small study with players, from the question to the consent form.',
                'brief_conclusion' => 'A small study is worth doing when its question is small, too.',
                'outcomes' => "Turn a broad interest into one question\nChoose between interviews, observation and a survey\nList what players must know before they take part",
                'questions_before' => "What would you like to know about players?\nWhom could you ask, and who would be hard to reach?",
                'questions_seminar' => "How many players are enough for your question?\nWhat could go wrong for the people who take part?\nWhich of your plans would you drop first if time runs short?",
                'activity' => 'Each student writes a plan of one page. A partner marks the sentence that needs the most work.',
            ],
        ];
    }

    /** @return array<string, bool|string> A name, an institution and a country like any other member, and nothing that would let an e-mail out or a person in. */
    public static function memberFields(int $number): array
    {
        [$first, $last, $institution, $country, $stage, $interests, , $open] = self::MEMBERS[$number - 1];

        return [
            'first_name' => $first,
            'last_name' => $last,
            'slug' => User::uniqueSlug($first, $last),
            'email' => self::email($number),
            'institution' => $institution,
            'country' => $country,
            'career_stage' => $stage,
            'interests' => $interests,
            'listed_in_directory' => true,
            'open_to_collaboration' => $open,
            'members_may_write' => false,
        ];
    }
}
