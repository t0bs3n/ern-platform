<?php

namespace Database\Seeders;

use App\Models\LectureSeries;
use App\Models\SeriesLecture;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * The example autumn series 2027 for local copies and tests (R3-11): six lectures at 16:00 Oslo time
 * with topics, descriptions and questions from the mockup's `COMING` and `ACROSS` (js/27-talk.js), in
 * US spelling, and the call dates of the mockup's call box. No speakers and no linked units. It is
 * published, so the public pages of R3-12 have something to show. `takes_proposals` stays off: the
 * 2027 call runs outside the platform (backlog question 5). Called from DatabaseSeeder only, never
 * from ContentSeeder.
 */
class LectureSeriesSeeder extends Seeder
{
    use LocalOnly;

    private const COMING = [
        ['2027-09-08', 'Research methods for esports: what counts as good evidence', 'How studies of esports gather evidence, and how to judge what a finding can carry.', [
            'What can game data show about players, and what can it not show?',
            'When is a small study of one team worth more than a large survey?',
            'How do we study a game that changes with every patch?',
        ]],
        ['2027-09-22', 'Player health and performance: the state of the research', 'What research knows about the health and the performance of players, and where it is thin.', [
            'Which health claims about esports rest on good evidence, and which are borrowed from sport?',
            'Who is responsible for the health of a player: the player, the team or the publisher?',
            'What would a healthy training week look like, and who could enforce it?',
        ]],
        ['2027-10-06', 'Governance and integrity in esports', 'Who makes the rules in esports, and how integrity is protected.', [
            'Who should set the rules when the publisher owns the game?',
            'Is doping in esports a different problem from doping in sport?',
            'What can a federation do that a tournament organizer cannot?',
        ]],
        ['2027-10-20', 'Collegiate esports: programs and structures', 'How universities build esports programs, and what they are for.', [
            'Is a university team a sports team, a student club or a teaching tool?',
            'What do students learn in a program that they would not learn by playing?',
            'Which model travels between countries, and which depends on its own system?',
        ]],
        ['2027-11-03', 'The business of esports: what holds up', 'Which business models in esports have held, and why.', [
            'Which revenue sources have lasted, and which were a product of cheap money?',
            'What does a sponsor buy in esports that it cannot buy elsewhere?',
            'Can a team be sustainable without owning anything in the game it plays?',
        ]],
        ['2027-11-17', 'Esports and education: learning through competition', 'What competitive play can teach, and what a school should ask first.', [
            'Which skills does competitive play train, and how would we know?',
            'Where does competition help learning, and where does it get in the way?',
            'What should a school ask before it starts an esports offer?',
        ]],
    ];

    private const ACROSS = [
        'Where do two speakers of the semester agree, and where do they contradict each other?',
        'Which claim of the semester has the weakest evidence, and what study would test it?',
        'Which topic of the semester will look different in five years, and why?',
    ];

    public function run(): void
    {
        $this->ensureLocal();

        if (LectureSeries::where('year', 2027)->exists()) {
            return;
        }

        $series = (new LectureSeries)->forceFill([
            'year' => 2027,
            'schedule_note' => LectureSeries::DEFAULT_NOTE,
            'timezone' => LectureSeries::DEFAULT_TIMEZONE,
            'status' => LectureSeries::PUBLISHED,
            'takes_proposals' => false,
            'call_closes_on' => '2027-02-28',
            'selection_period' => 'March 2027, all proposals together',
            'answer_by' => '2027-04-15',
            'dates_agreed_by' => 'the end of April 2027',
            'across_questions' => implode("\n", self::ACROSS),
            'published_at' => '2026-12-08 10:00:00',
        ]);
        $series->save();

        foreach (self::COMING as $i => [$date, $topic, $description, $questions]) {
            (new SeriesLecture)->forceFill([
                'lecture_series_id' => $series->id,
                'number' => $i + 1,
                'starts_at' => SeriesLecture::utcFrom($date, '16:00', LectureSeries::DEFAULT_TIMEZONE),
                'minutes' => 45,
                'topic' => $topic,
                'topic_description' => $description,
                'questions' => implode("\n", $questions),
            ])->save();
        }
    }
}
