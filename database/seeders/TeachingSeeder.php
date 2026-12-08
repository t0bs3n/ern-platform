<?php

namespace Database\Seeders;

use App\Models\Publication;
use App\Models\TeachingUnit;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Three invented teaching units for local copies and tests (R3-01). Titles, speakers and "In brief"
 * texts are made up: the mockup's units are real ERNC26 talks with real presenters, so nothing of
 * that comes from here. The video ids have 10 characters, which YouTube never uses, so nothing real can play. Only the teaching texts (outcomes, questions, activity, chapters) follow the
 * mockup's `UNIT` and `LQ` (js/27-talk.js), in US spelling. The readings are real public entries of
 * the research database, taken by title as ReadingListSeeder does. On the server the lecture team
 * writes the units (R3-02).
 */
class TeachingSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $pubs = json_decode((string) file_get_contents(base_path('docs/mockup/data.json')), true)['pubs'];
        $titleOf = array_column($pubs, 't', 'id');

        foreach ($this->units() as $data) {
            if (TeachingUnit::where('title', $data['title'])->exists()) {
                continue;
            }
            $readings = $data['readings'];
            $status = $data['status'];
            unset($data['readings'], $data['status']);

            $unit = new TeachingUnit($data);
            // Example data for development. Not a real permission.
            $unit->forceFill([
                'permission_recording' => true,
                'permission_slides_share' => false,
                'permission_slides_adapt' => false,
                'permissions_source' => TeachingUnit::SOURCE_PAPER,
                'permissions_at' => '2026-11-01 10:00:00',
                'permissions_text_version' => null,
                'status' => $status,
                'version_minor' => 0,
                'published_at' => '2026-11-15 10:00:00',
            ]);
            $unit->save();

            foreach (array_values($readings) as $i => $id) {
                $publication = isset($titleOf[$id]) ? Publication::where('title', $titleOf[$id])->first() : null;
                if ($publication !== null) {
                    $unit->publications()->attach($publication->id, ['position' => $i + 1]);
                }
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function units(): array
    {
        $common = [
            'recording_provider' => 'youtube',
            'recorded_on' => '2026-10-20',
            'recorded_where' => 'Example workshop 2026',
        ];

        return [
            $common + [
                'title' => 'Example Lecture A: A Sample Unit on Research Designs',
                'speaker_line' => 'Lena Brandt and Tomas Ruiz, Harbor Institute of Technology (example)',
                'topic' => 'Research methods',
                'level' => 'Master',
                'prerequisites' => 'A first course in research methods',
                'brief_start' => 'This is an invented starting point for the example unit.',
                'brief_purpose' => 'This is an invented purpose for the example unit.',
                'brief_conclusion' => 'This is an invented conclusion for the example unit.',
                'outcomes' => implode("\n", [
                    'Explain what a tournament-experiment is and how it differs from a laboratory study',
                    'Weigh experimental control against the fairness of a competition',
                    'Sketch a study that uses the structure of a tournament',
                ]),
                'questions_before' => implode("\n", [
                    'What can a laboratory study of players show, and what does it leave out?',
                    'Think of a tournament you know. Which data does it already produce?',
                ]),
                'questions_seminar' => implode("\n", [
                    'What does a researcher gain from treating a tournament as a design, and what is at risk for the players?',
                    'Which kinds of fairness matter when conditions differ between matches?',
                    'Which research question of your own would suit a tournament-experiment, and which would not?',
                ]),
                'activity' => 'Design a tournament-experiment. In groups, students choose a research question, decide what to vary between matches and what must stay fair, and present the design in three minutes.',
                'recording_id' => 'exampleA01',
                'recording_minutes' => 45,
                'chapters' => [[0, 'Why tournaments'], [570, 'Laboratory and field'], [1260, 'The tournament-experiment'], [1980, 'Fairness and limits'], [2460, 'What comes next']],
                'transcript' => "0:00 Welcome. This transcript is invented for development.\n0:20 Today we look at matches as research designs.\n9:30 Now to the difference between laboratory and field.",
                'transcript_checked' => true,
                'status' => TeachingUnit::READY,
                'readings' => ['p-seo-2013', 'p-funk-2018', 'p-hallmann-2018'],
            ],
            $common + [
                'title' => 'Example Lecture B: A Sample Unit on Fair Play Rules',
                'speaker_line' => 'Mira Okonkwo, University of Easthaven (example)',
                'topic' => 'Governance and integrity',
                'level' => 'Bachelor and Master',
                'prerequisites' => 'None',
                'brief_start' => 'This is an invented starting point for the second example unit.',
                'brief_purpose' => 'This is an invented purpose for the second example unit.',
                'brief_conclusion' => 'This is an invented conclusion for the second example unit.',
                'outcomes' => implode("\n", [
                    'Sort forms of e-doping by the technical level they attack',
                    'Explain why detection alone does not secure integrity',
                    'Name research gaps on mobile and console platforms',
                ]),
                'questions_before' => implode("\n", [
                    'Is cheating with software the same kind of problem as doping in sport?',
                    'Which forms of cheating in games have you seen or heard of?',
                ]),
                'questions_seminar' => implode("\n", [
                    'This sorting order makes some things visible. What does it hide?',
                    'Detection alone is not enough. What else is needed, and who should provide it?',
                    'Most studies look at PC games. What would you expect to differ on mobile and console?',
                ]),
                'activity' => 'Sort three cases. Groups place three cheating cases into the technical levels and propose one countermeasure for each.',
                'recording_id' => 'exampleB02',
                'recording_minutes' => 30,
                'chapters' => [[0, 'What counts as cheating'], [420, 'Technical levels'], [1260, 'Countermeasures']],
                'transcript' => "0:00 Welcome. This transcript is invented for development.\n0:15 Let us start with what counts as cheating.\n7:00 Next, the technical levels.",
                'transcript_checked' => true,
                'status' => TeachingUnit::READY,
                'readings' => ['p-scholz-2019', 'p-scholz-2020'],
            ],
            $common + [
                'title' => 'Example Lecture C: A Sample Unit on Watching Streams',
                'speaker_line' => 'Jonah Feld, Northvale College (example)',
                'topic' => 'Community and culture',
                'level' => 'Bachelor',
                'prerequisites' => 'None',
                'brief_start' => 'This is an invented starting point for the third example unit.',
                'brief_purpose' => 'This is an invented purpose for the third example unit.',
                'brief_conclusion' => 'This is an invented conclusion for the third example unit.',
                'questions_before' => implode("\n", [
                    'Which creators do young players you know watch, and what do they model besides play?',
                    'What do you understand by healthy behavior in a stream?',
                ]),
                'questions_seminar' => implode("\n", [
                    'Research has described harmful norms in detail. What changes when we look for healthy displays instead?',
                    'How would you recognize care, respect or emotional regulation in a stream? Name signs you could observe.',
                    'Who could use such a framework, and for what?',
                ]),
                'recording_id' => 'exampleC03',
                'recording_minutes' => 25,
                'transcript' => "0:00 Welcome. This transcript is invented for development.\n0:12 Let us look at what care looks like on a stream.",
                'transcript_checked' => false,
                'status' => TeachingUnit::RECORDING,
                'readings' => ['p-banyai-2019', 'p-leis-2020'],
            ],
        ];
    }
}
