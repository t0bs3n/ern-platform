<?php

namespace Database\Seeders;

use App\Conference\SubmissionWindow;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\SubmissionReview;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Six invented submissions, one in every state, for an invented draft conference ERNC99 (R5-02), so that the later tasks of
 * release 5 can be tried locally and tested. Everything is written by hand, never with Faker: no title, name or text comes from
 * the mockup or from a real submission, every address ends in `@example.org`, and every institution says "(example)". The
 * private links are never printed: only the hash of a random token is stored, so no seeded link exists. Reviews (R5-08) and sent decisions (R5-10) are added in separate steps. Local copies and tests
 * only; called by DatabaseSeeder, never by ContentSeeder, and it refuses on staging and live. ERNC99 starts as a draft, so
 * the Submit tab does not show it; publish it in the Conference tab to try the form. Seeding twice adds nothing.
 */
class SubmissionSeeder extends Seeder
{
    use LocalOnly;

    private const REFERENCES = [
        'Ashdown, P. (2021). Evenings at the practice hall. Journal of Invented Play (example), 4(2), 11-29.',
        'Bellweather, S., & Cray, T. (2019). Who keeps the score. Review of Imagined Games (example), 7(1), 40-58.',
        'Dovecote, R. (2022). Small crowds, long seasons. Annals of Example Media (example), 12(3), 101-120.',
    ];

    public function run(): void
    {
        $this->ensureLocal();

        $conference = $this->conference();
        if (! $conference->submissions()->exists()) {
            $this->submissions($conference);
        }
        $this->reviews($conference);
        $this->decisions($conference);
    }

    private function submissions(Conference $conference): void
    {
        foreach ($this->rows() as $i => $row) {
            $submission = new Submission;
            $submission->forceFill([
                'conference_id' => $conference->id,
                'token_hash' => hash('sha256', Str::random(48)),
                'status' => $row['status'],
                'title' => $row['title'],
                'format' => $row['format'],
                'strand' => $row['strand'],
                'author_name' => $row['name'],
                'email' => $row['email'],
                'affiliation' => $row['affiliation'],
                'coauthors' => $row['coauthors'],
                'sections' => $this->sections($row['texts']),
                'reference_list' => $row['references'],
                'keywords' => $row['keywords'],
                'unavailable_days' => $row['days'] === [] ? null : array_map(fn (int $d) => $conference->start_date->copy()->addDays($d)->toDateString(), $row['days']),
                'registration_promised' => $row['status'] !== Submission::DRAFT,
                'coauthors_agreed' => $row['status'] !== Submission::DRAFT,
                'submitted_at' => $row['status'] === Submission::DRAFT ? null : now()->subDays(20 - $i),
                'draft_saved_at' => $row['status'] === Submission::DRAFT ? now()->subDays(3) : null,
                'revised_at' => $row['status'] === Submission::REVISED ? now()->subDays(2) : null,
                'before_revision' => isset($row['before']) ? $row['before'] + ['unavailable_days' => array_map(fn (int $d) => $conference->start_date->copy()->addDays($d)->toDateString(), $row['before_days'])] : null,
            ]);
            $submission->forceFill(['reference' => $row['number'] === null ? null : 'ERNC99-'.sprintf('%03d', $row['number'])])->save();
        }
        $conference->forceFill(['submissions_next_number' => 6])->save();
    }

    /**
     * R5-08: reviews for the invented submissions, in a separate step so that it also runs on a database seeded before this task.
     * Only when no review of ERNC99 exists yet and the two invented reviewers exist (the members of MemberSeeder); otherwise it
     * skips quietly, so this seeder also runs alone. The comments are written by hand, never from the mockup.
     */
    private function reviews(Conference $conference): void
    {
        if (SubmissionReview::query()->whereIn('submission_id', $conference->submissions()->select('id'))->exists()) {
            return;
        }
        $amara = User::query()->where('email', 'amara.okafor@example.test')->first();
        $aiko = User::query()->where('email', 'aiko.tanabe@example.test')->first();
        if ($amara === null || $aiko === null) {
            return;
        }
        $lukas = User::query()->where('email', 'lukas.brandt@example.test')->first();
        $byReference = $conference->submissions()->get()->keyBy('reference');

        // [reference, reviewer, status, recommendation, comments]
        $rows = [
            ['ERNC99-001', $aiko, SubmissionReview::OPEN, null, null],
            ['ERNC99-001', $amara, SubmissionReview::DONE, 'accept', "The question is clear and the study is small but careful.\n\nThe results could say more about how the volunteers were chosen."],
            ['ERNC99-002', $amara, SubmissionReview::CONFLICT, null, null],
            ['ERNC99-003', $amara, SubmissionReview::DONE, 'accept', 'A short and clear poster idea. The method fits the question.'],
            ['ERNC99-003', $aiko, SubmissionReview::DONE, 'accept', 'Good use of a small setting. I would like to see the questions that members were asked.'],
            ['ERNC99-004', $amara, SubmissionReview::DONE, 'revise', 'The topic is interesting. The methods section needs the number of visits and how long each lasted.'],
            ['ERNC99-004', $aiko, SubmissionReview::DONE, 'revise', 'Please explain how consent was asked from the children.'],
            ['ERNC99-005', $amara, SubmissionReview::DONE, 'revise', 'The first version did not say who the sponsors were. Please add a sentence.'],
            ['ERNC99-005', $aiko, SubmissionReview::DONE, 'accept', 'The revised version answers my questions.'],
        ];
        foreach ($rows as $i => [$reference, $reviewer, $status, $recommendation, $comments]) {
            $submission = $byReference->get($reference);
            if ($submission === null) {
                continue;
            }
            $assigned = now()->subDays(15 - $i);
            (new SubmissionReview)->forceFill([
                'submission_id' => $submission->id, 'reviewer_id' => $reviewer->id, 'assigned_by' => $lukas?->id, 'status' => $status,
                'recommendation' => $recommendation, 'comments' => $comments, 'assigned_at' => $assigned,
                'completed_at' => $status === SubmissionReview::DONE ? $assigned->copy()->addDays(5) : null,
            ])->save();
        }
    }

    /**
     * R5-10: the sent decisions of the three submissions that are past review, so that each state matches its row. ERNC99-005 was
     * asked for revisions in round 1 and has been revised since; it has no round-2 decision yet. The feedback is written by hand,
     * never from the mockup. Only when no decision of ERNC99 exists yet; the member who decided is the invented final editor.
     */
    private function decisions(Conference $conference): void
    {
        if (SubmissionDecision::query()->whereIn('submission_id', $conference->submissions()->select('id'))->exists()) {
            return;
        }
        $lukas = User::query()->where('email', 'lukas.brandt@example.test')->first();
        $byReference = $conference->submissions()->get()->keyBy('reference');

        // [reference, round, result, feedback]
        $rows = [
            ['ERNC99-003', 1, SubmissionDecision::ACCEPT, 'A clear idea for a poster. Please bring a printed example of the club questions.'],
            ['ERNC99-004', 1, SubmissionDecision::REVISE, "Please give the number of visits and how long each lasted.\n\nPlease also say how consent was asked from the children."],
            ['ERNC99-005', 1, SubmissionDecision::REVISE, 'Please name the sponsors in one sentence and say how they were chosen.'],
        ];
        foreach ($rows as $i => [$reference, $round, $result, $feedback]) {
            $submission = $byReference->get($reference);
            if ($submission === null) {
                continue;
            }
            $saved = now()->subDays(10 - $i);
            (new SubmissionDecision)->forceFill([
                'submission_id' => $submission->id, 'round' => $round, 'result' => $result, 'feedback' => $feedback,
                'decided_by' => $lukas?->id, 'saved_at' => $saved, 'sent_at' => $saved->copy()->addDay(),
                // R5-11: the date of "Revised abstracts due on" at sending is stored, for "Acceptance subject to revisions" only.
                'revisions_due_on' => $result === SubmissionDecision::REVISE ? $conference->revisions_due_on?->format('Y-m-d') : null,
            ])->save();
        }
    }

    private function conference(): Conference
    {
        $existing = Conference::where('slug', 'ernc99')->first();
        if ($existing !== null) {
            return $existing;
        }

        $start = CarbonImmutable::today('Europe/Berlin')->addMonths(6);
        $deadline = CarbonImmutable::parse($start->subWeeks(8)->toDateString().' 23:59:00', 'Europe/Berlin')->utc();

        $conference = new Conference([
            'theme' => 'Playing together in an invented town (example)', 'place' => 'Example City',
            'mode' => 'In person', 'start_date' => $start->toDateString(), 'end_date' => $start->addDays(2)->toDateString(),
            'status' => Conference::DRAFT, 'timezone' => 'Europe/Berlin', 'time_label' => 'Berlin time',
            'decisions_on' => $start->subWeeks(4)->toDateString(), 'revisions_due_on' => $start->subWeeks(2)->toDateString(),
            'register_by_on' => $start->subWeeks(1)->toDateString(), 'submission_word_limit' => 500,
        ]);
        $conference->forceFill([
            'slug' => 'ernc99', 'name' => 'ERNC99', 'submissions_on_platform' => true, 'submission_deadline_at' => $deadline,
            'submission_strands' => ['Players and teams', 'Audiences and communities', 'Media and business'],
        ])->save();

        return $conference;
    }

    /**
     * @param  list<string>  $texts  in the order of the six headings; fewer for a draft
     * @return list<array{heading: string, text: string}>
     */
    private function sections(array $texts): array
    {
        $rows = [];
        foreach (SubmissionWindow::HEADINGS as $i => $heading) {
            $rows[] = ['heading' => $heading, 'text' => $texts[$i] ?? ''];
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        $first = [
            'Training in the evening shift: how amateur players fit practice around work',
            'Amateurs in the evening shift practice in clubs of the invented town league. The study asks how they fit play around jobs.',
        ];
        $firstTexts = [$first[1], 'We want to describe the weekly rhythm of players who hold a day job and still practice in a club.'];

        return [
            [
                'status' => Submission::DRAFT, 'number' => null, 'title' => $first[0], 'format' => null, 'strand' => 'Players and teams',
                'name' => 'Teodor Wrenlow', 'email' => 'teodor.wrenlow@example.org', 'affiliation' => 'Greyfriars University of Games (example)',
                'coauthors' => null, 'texts' => $firstTexts, 'references' => null, 'keywords' => 'amateur play, work, practice', 'days' => [],
            ],
            [
                'status' => Submission::SUBMITTED, 'number' => 1, 'title' => 'Who keeps the scoreboard: volunteers in the lantern town league',
                'format' => 'talk', 'strand' => 'Audiences and communities', 'name' => 'Sabine Okonkwo-Hale', 'email' => 'sabine.hale@example.org',
                'affiliation' => 'Tidewater Institute (example)', 'coauthors' => "Marek Linnet, Ashgrove College (example)\nOdile Farrowby, Tidewater Institute (example)",
                'texts' => [
                    'Local leagues depend on volunteers who keep scores, set up rooms and welcome newcomers, yet their work is rarely counted.',
                    'This study describes what the volunteers of one invented town league do in a season and how much time it takes.',
                    'We kept a shared log with twelve volunteers for ten weeks and talked with each of them at the end of the season.',
                    'The volunteers spend about six hours a week on tasks that no one lists. Newcomers are welcomed mostly by two people.',
                    'Leagues can plan for volunteer time, thank it in public and share tasks so that a few people do not carry the season.',
                    'Counting the work of volunteers makes a local league easier to understand and easier to support.',
                ],
                'references' => self::REFERENCES[1]."\n".self::REFERENCES[0], 'keywords' => 'volunteers, local leagues, labor, community', 'days' => [1],
            ],
            [
                'status' => Submission::SUBMITTED, 'number' => 2, 'title' => 'Small crowds and long seasons: spectating in a lower division of the harbor circuit',
                'format' => 'online', 'strand' => 'Audiences and communities', 'name' => 'Marek Linnet', 'email' => 'marek.linnet@example.org',
                'affiliation' => 'Ashgrove College (example)', 'coauthors' => null,
                'texts' => [
                    'Most research looks at large finals. Lower divisions have small crowds and long seasons, and little is known about why people keep watching.',
                    'The purpose is to understand what keeps a small audience coming back over a whole season.',
                    'We watched eight home matches of one invented club and asked forty spectators short questions after each match.',
                    'Spectators come for the people they know. Results matter less than the habit of the weekly match and the talk afterwards.',
                    'Clubs can help a small audience by keeping a steady schedule and a place to talk after the match.',
                    'Long seasons are held together by habit and company, more than by the table.',
                ],
                'references' => self::REFERENCES[2], 'keywords' => 'spectators, lower divisions, habit', 'days' => [],
            ],
            [
                'status' => Submission::ACCEPTED, 'number' => 3, 'title' => 'Rules on paper and rules in the room: how a school club settles disputes',
                'format' => 'poster', 'strand' => 'Players and teams', 'name' => 'Odile Farrowby', 'email' => 'odile.farrowby@example.org',
                'affiliation' => 'Brackenfield University (example)', 'coauthors' => 'Hamish Tolliver, Halcyon School of Media (example)',
                'texts' => [
                    'School clubs write rules, but most disputes are settled in the room by the people who are there.',
                    'We ask how members of one invented school club settle a disagreement about a match.',
                    'We took notes at nineteen club evenings and asked members to tell us about a recent disagreement.',
                    'Members first ask a friend, then an older member, and only last read the written rule. Most disputes end within minutes.',
                    'A short list of questions on the wall could help new members to settle a dispute in the same calm way.',
                    'The written rule is a last step. The room does most of the work.',
                ],
                'references' => self::REFERENCES[0], 'keywords' => 'school clubs, rules, disputes, youth', 'days' => [0, 2],
            ],
            [
                'status' => Submission::REVISING, 'number' => 4, 'title' => 'Commentary at the kitchen table: how families follow a regional final',
                'format' => 'talk', 'strand' => 'Media and business', 'name' => 'Hamish Tolliver', 'email' => 'hamish.tolliver@example.org',
                'affiliation' => 'Halcyon School of Media (example)', 'coauthors' => null,
                'texts' => [
                    'Families follow regional finals together at home, with a stream on one screen and talk around the table.',
                    'This study describes how families share commentary of their own while a stream runs.',
                    'We visited nine households during one final and recorded the talk with the consent of everyone present.',
                    'Children explain, parents ask, and grandparents tell stories of other seasons. The stream is often muted.',
                    'Broadcasters could leave more quiet moments for the talk in the room.',
                    'Watching together is mostly about talking together.',
                ],
                'references' => self::REFERENCES[2]."\n".self::REFERENCES[1], 'keywords' => 'families, streams, commentary', 'days' => [],
            ],
            [
                'status' => Submission::REVISED, 'number' => 5, 'title' => 'Sponsor banners in a village hall: what small sponsors expect',
                'format' => 'talk', 'strand' => 'Media and business', 'name' => 'Yara Quennell', 'email' => 'yara.quennell@example.org',
                'affiliation' => 'Ostrander University (example)', 'coauthors' => 'Teodor Wrenlow, Greyfriars University of Games (example)',
                'texts' => [
                    'Small shops and workshops pay for banners in village halls. They rarely say what they hope to get in return.',
                    'We want to learn what small local sponsors expect from a tournament and whether they get it.',
                    'We talked with fourteen local sponsors of one invented tournament before and after the event and counted the visits to their shops.',
                    'Sponsors hope to be seen as neighbors. Few expect new customers, and most were glad to be thanked by name.',
                    'Organizers can meet these hopes with a thank-you at the event and a short note afterwards.',
                    'Small sponsors buy goodwill. The cost of a banner is small, and the thanks matter.',
                ],
                'references' => self::REFERENCES[2], 'keywords' => 'sponsors, local business, tournaments, goodwill', 'days' => [1, 2],
                // R5-12: the first version keeps every part the author may change (all but the name and address). Days as offsets from the start.
                'before_days' => [1],
                'before' => [
                    'title' => 'Sponsor banners in a village hall',
                    'format' => 'poster',
                    'strand' => 'Media and business',
                    'affiliation' => 'Ostrander University (example)',
                    'coauthors' => null,
                    'sections' => [
                        ['heading' => 'Introduction', 'text' => 'Small shops and workshops pay for banners in village halls.'],
                        ['heading' => 'Purpose', 'text' => 'We want to learn what small local sponsors expect.'],
                        ['heading' => 'Methods', 'text' => 'We talked with local sponsors of one invented tournament.'],
                        ['heading' => 'Results', 'text' => 'Sponsors hope to be seen as neighbors.'],
                        ['heading' => 'Practical Implications', 'text' => 'Organizers can thank sponsors at the event.'],
                        ['heading' => 'Conclusion', 'text' => 'Small sponsors buy goodwill.'],
                    ],
                    'reference_list' => null,
                    'keywords' => 'sponsors, tournaments, goodwill',
                ],
            ],
        ];
    }
}
