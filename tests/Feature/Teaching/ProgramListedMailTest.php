<?php

namespace Tests\Feature\Teaching;

use App\Mail\ProposalNews;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Teaching\ProposalLink;
use App\Teaching\ProposalNews as News;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-21: the e-mail to newly listed speakers. A fixed text: no private link, no date, no title, no name. All people are invented. */
class ProgramListedMailTest extends TestCase
{
    use MakesMyLectures;
    use MakesProgram;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->makeTeam();
    }

    private function listedTo(string $address): bool
    {
        return Mail::sent(ProposalNews::class, fn (ProposalNews $m) => $m->kind === 'listed' && $m->hasTo($address))->count() === 1;
    }

    public function test_the_new_kind_is_in_the_list_and_has_no_status_line(): void
    {
        $this->assertTrue(News::isKind('listed'));
        $this->assertNull(News::status('listed'));
        $this->assertSame('Your lecture is now listed in the public program of the autumn series, with your name and the title and description of your proposal. You find your date in My lectures.', News::sentence('listed'));
        $this->assertNull(News::forStep(2, 3));
    }

    public function test_newly_listed_speakers_get_one_mail(): void
    {
        $series = $this->seriesWithLectures();
        $this->scheduled($series, 1, ['email' => 'first@example.test']);
        $this->scheduled($series, 2, ['email' => 'second@example.test']);
        $this->scheduled($series, null, ['email' => 'nodate@example.test']);
        LectureProposal::factory()->create(['step' => 1, 'email' => 'early@example.test']);

        $this->publishProgram($series)->assertSessionHas('status')->assertSessionHas('mail_failed', false);

        Mail::assertSent(ProposalNews::class, 2);
        $this->assertTrue($this->listedTo('first@example.test'));
        $this->assertTrue($this->listedTo('second@example.test'));
        $this->assertFalse($this->listedTo('nodate@example.test'));
        $this->assertFalse($this->listedTo('early@example.test'));
    }

    public function test_publishing_again_sends_none(): void
    {
        $series = $this->seriesWithLectures();
        $this->scheduled($series, 1);
        $this->publishProgram($series);
        Mail::assertSent(ProposalNews::class, 1);

        $this->publishProgram($series);

        Mail::assertSent(ProposalNews::class, 1);
    }

    public function test_a_speaker_moved_to_another_date_gets_one_mail(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['email' => 'mover@example.test']);
        $this->publishProgram($series);

        $this->setDate($proposal, $this->lectureOf($series, 3)->id);
        $this->publishProgram($series);

        Mail::assertSent(ProposalNews::class, 2);
        $this->assertSame($proposal->id, (int) $this->lectureOf($series, 3)->public_proposal_id);
        $this->assertNull($this->lectureOf($series, 1)->public_proposal_id);
    }

    public function test_a_changed_title_alone_sends_none(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);
        $this->publishProgram($series);
        LectureProposal::query()->whereKey($proposal->id)->update(['title' => 'A new invented title', 'name' => 'Zora Renamed']);

        $this->publishProgram($series)->assertSessionHas('status', 'Published. The Teaching page and the events calendar show the new program.');

        Mail::assertSent(ProposalNews::class, 1);
        $this->assertSame('A new invented title', $this->lectureOf($series, 1)->public_title);
    }

    public function test_an_unscheduled_speaker_gets_none(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1);
        $other = $this->scheduled($series, 2);
        $this->publishProgram($series);
        $this->setDate($proposal, null);
        $this->move($other, 'back');

        $this->publishProgram($series);

        Mail::assertSent(ProposalNews::class, 2);
    }

    public function test_the_mail_holds_no_token_date_title_name_or_address_of_the_lecture_page(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['name' => 'Zora Hiddenname', 'title' => 'A hidden invented title', 'email' => 'speaker@example.test']);
        $token = ProposalLink::issue($proposal);
        $this->publishProgram($series);

        $sent = Mail::sent(ProposalNews::class)->sole();
        $content = $sent->content();
        $html = $sent->render();
        $text = view($content->text, $content->with)->render();

        foreach ([$html, $text] as $body) {
            $this->assertStringContainsString('Your lecture is now listed in the public program of the autumn series', $body);
            $this->assertStringContainsString('You find your date in My lectures.', $body);
            foreach ([$token, 'Hiddenname', 'Zora', 'hidden invented', 'September', '2031', '16:00', '/teaching/series', 'Invented topic', 'speaker@example.test'] as $needle) {
                $this->assertStringNotContainsString($needle, $body, $needle);
            }
            $this->assertDoesNotMatchRegularExpression('#/teaching/my-lectures/[A-Za-z0-9]#', $body);
            $this->assertStringContainsString(News::pageUrl(), $body);
        }
        $this->assertStringNotContainsString('The status of your proposal', $html);
    }

    public function test_the_mail_is_not_queued_and_goes_to_the_bare_address(): void
    {
        $series = $this->seriesWithLectures();
        $this->scheduled($series, 1, ['email' => 'speaker@example.test']);

        $this->publishProgram($series);

        Mail::assertNotQueued(ProposalNews::class);
        Mail::assertSent(ProposalNews::class, fn (ProposalNews $m) => $m->hasTo('speaker@example.test') && count($m->to) === 1 && $m->to[0]['name'] === null && $m->kind === 'listed');
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertNotInstanceOf(ShouldQueue::class, new ProposalNews('listed'));
    }

    public function test_a_refused_publish_sends_nothing(): void
    {
        $draft = $this->seriesWithLectures(2031, 2, false);
        $this->scheduled($draft, 1);
        $this->publishProgram($draft)->assertSessionHasErrors('series');

        $series = $this->seriesWithLectures(2032, 2);
        $this->scheduled($series, 1);
        $this->publishProgram($series, str_repeat('b', 64))->assertSessionHasErrors('series');

        Mail::assertNothingSent();
    }

    public function test_a_failed_mail_keeps_the_publication_and_logs_only_id_kind_and_error_class(): void
    {
        $series = $this->seriesWithLectures();
        $proposal = $this->scheduled($series, 1, ['email' => 'speaker@example.test']);
        $plan = $this->fingerprint($series);
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP said no to speaker@example.test'));
        $logged = [];
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$logged) {
            $logged[] = [$message, $context];
        });

        $this->publishProgram($series, $plan)->assertSessionHas('mail_failed', true)->assertSessionHas('status', 'Published. The Teaching page and the events calendar show the new program.');

        $this->assertSame($proposal->id, (int) $this->lectureOf($series, 1)->public_proposal_id);
        $this->assertSame([['A "News about your lecture proposal" e-mail could not be sent.', ['proposal' => $proposal->id, 'kind' => 'listed', 'error' => \RuntimeException::class]]], $logged);
        $this->assertStringNotContainsString('speaker@', json_encode($logged));
        $this->assertSame(1, TeachingLog::where('action', 'program_published')->count());
        $this->assertStringContainsString('Some e-mails to speakers could not be sent.', (string) $this->actingAs($this->team)->get('/admin/teaching/program?year=2031')->getContent());
    }
}
