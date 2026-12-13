<?php

namespace Tests\Unit\Conference;

use App\Conference\SubmissionWindow;
use App\Models\Conference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R5-01: when a conference takes submissions on this site, and the deadline text in its own zone. */
class SubmissionWindowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2028-12-01 12:00:00');
    }

    private function conference(array $override = []): Conference
    {
        // 8 January 2029, 23:59 in Raleigh (UTC-5 in winter) is 9 January 2029, 04:59 UTC.
        return Conference::factory()->upcoming()->create($override + [
            'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'submissions_on_platform' => true, 'submission_deadline_at' => '2029-01-09 04:59:00',
        ]);
    }

    public function test_it_takes_submissions_only_when_upcoming_on_and_with_a_deadline(): void
    {
        $this->assertTrue($this->conference()->submissionWindow()->takesSubmissions());
        $this->assertFalse($this->conference(['submissions_on_platform' => false])->submissionWindow()->takesSubmissions());
        $this->assertFalse($this->conference(['submission_deadline_at' => null])->submissionWindow()->takesSubmissions());
        $this->assertFalse($this->conference(['status' => Conference::PAST])->submissionWindow()->takesSubmissions());
        $this->assertFalse($this->conference(['status' => Conference::DRAFT])->submissionWindow()->takesSubmissions());
    }

    public function test_it_is_open_until_the_deadline_and_not_after(): void
    {
        $conference = $this->conference();
        $this->assertTrue($conference->submissionWindow()->isOpen());
        $this->travelTo('2029-01-09 04:58:59');
        $this->assertTrue($conference->submissionWindow()->isOpen());
        $this->travelTo('2029-01-09 04:59:00');
        $this->assertFalse($conference->submissionWindow()->isOpen());
        $this->assertTrue($conference->submissionWindow()->takesSubmissions());
        $this->assertFalse($this->conference(['submissions_on_platform' => false])->submissionWindow()->isOpen());
    }

    public function test_the_deadline_text_is_in_the_conference_zone_with_its_name(): void
    {
        $this->assertSame('Monday 8 January 2029, 23:59 (Raleigh time)', $this->conference()->submissionWindow()->deadlineText());
        $this->assertNull($this->conference(['submission_deadline_at' => null])->submissionWindow()->deadlineText());
    }

    public function test_the_formats_and_headings_stay_in_code(): void
    {
        $this->assertSame(['talk' => 'Presentation, in person', 'online' => 'Presentation, online', 'poster' => 'Poster'], SubmissionWindow::FORMATS);
        $this->assertSame(['Introduction', 'Purpose', 'Methods', 'Results', 'Practical Implications', 'Conclusion'], SubmissionWindow::HEADINGS);
    }
}
