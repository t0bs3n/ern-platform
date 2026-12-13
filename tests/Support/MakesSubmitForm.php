<?php

namespace Tests\Support;

use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for the tests of the Submit tab (R5-03). Everything is invented: people, texts and the conference. The clock
 * stands at 1 March 2027, 12:00 UTC; the deadline is 9 March 2027, 23:59 in New York (10 March, 04:59 UTC).
 */
trait MakesSubmitForm
{
    protected Conference $conference;

    private int $made = 0;

    protected function makeConference(array $override = []): Conference
    {
        $this->travelTo('2027-03-01 12:00:00');

        return $this->conference = Conference::factory()->upcoming()->create($override + [
            'slug' => 'exnext', 'name' => 'EXNEXT', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'start_date' => '2027-11-09', 'end_date' => '2027-11-11',
            'submissions_on_platform' => true, 'submission_deadline_at' => '2027-03-10 04:59:00',
            'submission_strands' => ['Players and teams', 'Business and markets', 'Technology'], 'submission_word_limit' => 500,
            'decisions_on' => '2027-03-15', 'revisions_due_on' => '2027-03-31', 'register_by_on' => '2027-09-01',
        ]);
    }

    /** A complete, valid form. Each call gets its own title and address, so that no limit and no duplicate check fires. */
    protected function valid(array $override = []): array
    {
        $n = ++$this->made;

        return $override + [
            'sub_title' => 'An invented title number '.$n,
            'sub_format' => 'talk',
            'sub_strand' => 'Players and teams',
            'sub_name' => 'Ada Beispiel',
            'sub_email' => 'ada'.$n.'@example.test',
            'sub_affiliation' => 'Example University (example)',
            'sub_coauthors' => "Bo Beispiel, Other University (example)\nCy Beispiel, Third University (example)",
            'sub_s0' => 'An invented introduction.',
            'sub_s1' => 'An invented purpose.',
            'sub_s2' => 'An invented method.',
            'sub_s3' => 'An invented result.',
            'sub_s4' => 'An invented practical implication.',
            'sub_s5' => 'An invented conclusion.',
            'sub_references' => "Author, A. (2020). An invented article. Journal of Invented Studies (example), 1(1), 1-10.\nWriter, B. (2021). Another invented article. Journal of Invented Studies (example), 2(1), 1-10.",
            'sub_keywords' => 'games, teams, invented',
            'sub_days' => ['2027-11-10'],
            'sub_registration' => '1',
            'sub_agreed' => '1',
        ];
    }

    /** A post to the Submit tab. Each call comes from its own network unless one is given. */
    protected function send(array $data, string $do = 'submit', ?User $as = null, ?string $ip = null): TestResponse
    {
        $ip ??= '203.0.113.'.(++$this->made % 250 + 1);
        $caller = $as !== null ? $this->actingAs($as) : $this;

        return $caller->withServerVariables(['REMOTE_ADDR' => $ip])->post('/conferences/exnext/submit', ['do' => $do] + $data);
    }

    /**
     * A stored draft of the conference and its token (R5-04). The token is made here, so a test can open the link; only its hash is stored.
     *
     * @return array{0: Submission, 1: string}
     */
    protected function makeDraft(array $override = [], ?User $user = null): array
    {
        $token = Str::random(48);
        $factory = Submission::factory()->draft();
        if ($user !== null) {
            $factory = $factory->forUser($user);
        }
        $defaults = ['conference_id' => $this->conference->id, 'token_hash' => hash('sha256', $token)];
        if ($user === null) {
            $defaults += ['author_name' => 'Wren Draftwriter', 'email' => 'wren@example.test'];
        }
        $row = $factory->create($override + $defaults);

        return [$row, $token];
    }

    /** A post to the page of a link. Each call comes from its own network unless one is given. */
    protected function act(string $token, array $data, string $do = 'submit', ?User $as = null, ?string $ip = null): TestResponse
    {
        $ip ??= '198.51.100.'.(++$this->made % 250 + 1);
        $caller = $as !== null ? $this->actingAs($as) : $this;

        return $caller->withServerVariables(['REMOTE_ADDR' => $ip])->post('/submissions/'.$token, ['do' => $do] + $data);
    }
}
