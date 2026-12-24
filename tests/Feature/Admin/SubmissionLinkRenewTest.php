<?php

namespace Tests\Feature\Admin;

use App\Models\ContentLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/** R5-13: "Make a new private link". Time is pinned (1 December 2028). Invented people only. */
class SubmissionLinkRenewTest extends TestCase
{
    use ChangesSubmissionContact;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContact();
    }

    public function test_a_new_link_goes_to_the_stored_address_and_the_old_link_stops(): void
    {
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();

        $this->renew()->assertRedirect($this->base().'#contact')
            ->assertSessionHas('status', 'A new private link was sent to the corresponding author. The old link no longer works.');

        $this->assertCount(1, $this->transport->messages);
        $this->assertSame(['gwendolyn.secret@example.org'], $this->transport->messages[0]['recipients']);
        $this->assertSame([''], $this->transport->messages[0]['to_names']);
        $this->assertSame('gwendolyn.secret@example.org', $this->submission->fresh()->email);
        $token = $this->tokenOf();
        $this->get('/submissions/'.$token)->assertOk();
        $this->get('/submissions/'.self::OLD_TOKEN)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_one_link_renewed_line_with_ids_only(): void
    {
        $this->renew()->assertSessionHasNoErrors();

        $lines = ContentLog::all();
        $this->assertCount(1, $lines);
        $this->assertSame(['submission', 'link_renewed', $this->team->id, $this->submission->id], [$lines[0]->kind, $lines[0]->action, $lines[0]->actor_id, $lines[0]->item_id]);
    }

    public function test_the_e_mail_text(): void
    {
        $this->renew()->assertSessionHasNoErrors();

        $mail = $this->transport->messages[0];
        $this->assertSame('ERNC28: a new link to your submission '.$this->submission->reference, $mail['subject']);
        $team = (string) config('ern.conference_email');
        foreach ([$mail['text'], $mail['html']] as $body) {
            $this->assertStringContainsString('The conference team made a new link to the page of your submission '.$this->submission->reference.' for ERNC28.', $body);
            $this->assertStringContainsString('Links you received earlier no longer work.', $body);
            $this->assertStringContainsString('Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.', $body);
            $this->assertStringContainsString('Questions? Write to '.$team.'.', $body);
            $this->assertStringNotContainsString('If you did not expect', $body);
            foreach (['Zebrafish', 'Gwendolyn', 'Marsh', 'Example University', 'script'] as $word) {
                $this->assertStringNotContainsString($word, $body);
            }
        }
    }

    public function test_a_failed_e_mail_keeps_the_old_link_and_writes_nothing(): void
    {
        $this->transport->failure = fn () => new TransportException('Refused');

        $this->renew()->assertRedirect($this->base().'#contact')
            ->assertSessionHasErrors(['link' => 'The e-mail could not be sent. Nothing was changed. Please try again later.']);

        $this->assertSame(hash('sha256', self::OLD_TOKEN), $this->submission->fresh()->token_hash);
        $this->assertSame(0, ContentLog::count());
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();
        $this->transport->failure = fn () => new TransportException('Refused');
        $this->assertStringContainsString('Nothing was changed.', $this->followingRedirects()->actingAs($this->team)->post($this->linkUrl())->getContent());
    }

    public function test_the_token_is_not_in_the_session_the_answer_or_the_log(): void
    {
        $response = $this->renew();
        $token = $this->tokenOf();

        $this->assertStringNotContainsString($token, (string) json_encode(session()->all()));
        $this->assertStringNotContainsString($token, (string) $response->getContent());
        $this->assertStringNotContainsString($token, (string) json_encode(DB::table('content_log')->get()));
    }
}
