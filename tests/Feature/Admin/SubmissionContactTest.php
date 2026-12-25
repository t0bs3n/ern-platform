<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Conference\SubmissionContact;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/** R5-13: "Change name or e-mail address". Time is pinned (1 December 2028). Invented people only. */
class SubmissionContactTest extends TestCase
{
    use ChangesSubmissionContact;
    use RefreshDatabase;

    private const OLD = 'gwendolyn.secret@example.org';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContact();
        Event::listen(MessageLogged::class, function (MessageLogged $e) {
            $this->logged[] = [$e->level, $e->message, $e->context];
        });
    }

    private function untouched(): void
    {
        $fresh = $this->submission->fresh();
        $this->assertSame(self::OLD, $fresh->email);
        $this->assertSame('Gwendolyn Marsh-Quill', $fresh->author_name);
        $this->assertSame(hash('sha256', self::OLD_TOKEN), $fresh->token_hash);
        $this->assertSame(0, ContentLog::count());
    }

    public function test_a_new_name_alone_is_saved_with_no_e_mail_and_one_log_line(): void
    {
        $this->change(['name' => 'Gwendolyn Newname'])->assertRedirect($this->base().'#contact')->assertSessionHas('status', 'The name is saved.');

        $fresh = $this->submission->fresh();
        $this->assertSame('Gwendolyn Newname', $fresh->author_name);
        $this->assertSame(self::OLD, $fresh->email);
        $this->assertSame(hash('sha256', self::OLD_TOKEN), $fresh->token_hash);
        $this->assertSame([], $this->transport->messages);
        $this->assertSame([['submission', 'contact_changed', $this->team->id, $this->submission->id]], ContentLog::orderBy('id')->get()->map(fn ($l) => [$l->kind, $l->action, $l->actor_id, $l->item_id])->all());
    }

    public function test_a_new_address_gets_a_new_link_and_the_old_link_says_it_does_not_work_anymore(): void
    {
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();

        $this->change(['email' => 'Moved.Author@Example.org'])->assertSessionHas('status', 'Saved. The new address got a new private link, and the old address got a notice.');

        $this->assertSame('moved.author@example.org', $this->submission->fresh()->email);
        $token = $this->tokenOf();
        $this->assertNotNull($token);
        $this->assertSame(hash('sha256', $token), $this->submission->fresh()->token_hash);
        $this->get('/submissions/'.$token)->assertOk();
        $this->get('/submissions/'.self::OLD_TOKEN)->assertNotFound()->assertSee('This link does not work anymore.');
        $this->assertSame(['contact_changed', 'link_renewed'], ContentLog::orderBy('id')->pluck('action')->all());
    }

    public function test_the_link_e_mail_goes_to_the_bare_new_address_at_once_and_not_through_the_queue(): void
    {
        $this->change(['email' => ' New.Author@example.org '])->assertSessionHasNoErrors();

        $this->assertCount(2, $this->transport->messages);
        $mail = $this->transport->messages[0];
        $this->assertSame(['new.author@example.org'], $mail['recipients']);
        $this->assertSame(['new.author@example.org'], $mail['to']);
        $this->assertSame([''], $mail['to_names']);
        $this->assertSame([], $mail['cc']);
        $this->assertSame([], $mail['bcc']);
        $this->assertSame('ERNC28: a new link to your submission '.$this->submission->reference, $mail['subject']);
        $team = (string) config('ern.conference_email');
        foreach ([$mail['text'], $mail['html']] as $body) {
            $this->assertStringContainsString('The conference team changed the e-mail address of your submission '.$this->submission->reference.' for ERNC28 to this address, on request.', $body);
            $this->assertStringContainsString('Anyone with this link can see your submission and, for a draft or a revision, change it. Do not forward it.', $body);
            $this->assertStringContainsString('If you did not expect this e-mail, write to '.$team.'.', $body);
            $this->assertStringNotContainsString('Links you received earlier no longer work.', $body);
        }
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_the_notice_to_the_old_address_has_no_link_and_no_new_address(): void
    {
        $this->change(['email' => 'new.author@example.org'])->assertSessionHasNoErrors();

        $notice = $this->transport->messages[1];
        $this->assertSame([self::OLD], $notice['recipients']);
        $this->assertSame([''], $notice['to_names']);
        $this->assertSame('ERNC28: the e-mail address of your submission '.$this->submission->reference.' was changed', $notice['subject']);
        $team = (string) config('ern.conference_email');
        $expected = 'The e-mail address of your submission '.$this->submission->reference.' was changed by the conference team. If you did not ask for this, write to '.$team.'.';
        $this->assertStringContainsString($expected, $notice['text']);
        $this->assertStringContainsString($expected, $notice['html']);
        foreach ([$notice['text'], $notice['html']] as $body) {
            $this->assertStringNotContainsString('new.author', $body);
            $this->assertStringNotContainsString('http', str_replace('esportsresearch.net', '', $body));
            $this->assertStringNotContainsString('/submissions/', $body);
        }
    }

    public function test_the_e_mails_hold_no_title_name_institution_feedback_or_typed_text(): void
    {
        $this->saved('revise', null, ['feedback' => 'Secret feedback with Quokka words.']);
        $this->change(['name' => 'Brand Newname Quokkarius', 'email' => 'new.author@example.org'])->assertSessionHasNoErrors();

        $this->assertCount(2, $this->transport->messages);
        foreach ($this->transport->messages as $mail) {
            foreach ([$mail['text'], $mail['html'], $mail['subject']] as $body) {
                foreach (['Zebrafish', 'Gwendolyn', 'Marsh', 'Newname', 'Quokka', 'Example University', 'script', 'invented'] as $word) {
                    $this->assertStringNotContainsString($word, $body);
                }
            }
        }
    }

    public function test_user_id_status_reference_and_dates_never_change(): void
    {
        $member = User::factory()->create();
        $row = Submission::factory()->forUser($member)->create(['conference_id' => $this->conference->id, 'submitted_at' => '2028-11-20 10:00:00', 'revised_at' => '2028-11-25 10:00:00', 'status' => Submission::REVISED]);
        $before = $row->fresh()->only(['user_id', 'status', 'reference', 'submitted_at', 'revised_at', 'draft_saved_at', 'conference_id', 'title', 'affiliation', 'conference_abstract_id']);

        $this->actingAs($this->team)->put($this->contactUrl($row), $this->contactBody(['name' => 'Other Name', 'email' => 'moved@example.org'], $row))->assertSessionHasNoErrors();

        $fresh = $row->fresh();
        $this->assertSame('Other Name', $fresh->author_name);
        $this->assertSame('moved@example.org', $fresh->email);
        $this->assertEquals($before, $fresh->only(array_keys($before)));
        $this->assertSame($member->id, $fresh->user_id);
    }

    public function test_the_address_is_stored_in_lower_case_and_the_same_address_in_another_case_is_nothing_changed(): void
    {
        $this->change(['email' => strtoupper(self::OLD)])->assertSessionHas('status', 'Nothing was changed.');

        $this->untouched();
        $this->assertSame([], $this->transport->messages);
    }

    public function test_an_unchanged_form_is_nothing_changed(): void
    {
        $this->change()->assertSessionHas('status', 'Nothing was changed.');

        $this->untouched();
        $this->assertSame([], $this->transport->messages);
    }

    public function test_a_stale_form_is_refused_when_someone_else_changed_the_submission(): void
    {
        $stale = $this->contactBody();
        $this->change(['name' => 'Changed By Someone'])->assertSessionHas('status', 'The name is saved.');

        $this->actingAs($this->team)->put($this->contactUrl(), $stale)->assertRedirect($this->base().'#contact')
            ->assertSessionHasErrors(['contact' => SubmissionContact::STALE]);

        $this->assertSame('Changed By Someone', $this->submission->fresh()->author_name);
        $this->assertSame(1, ContentLog::count());
    }

    public function test_the_hash_is_not_a_plain_hash_of_the_name_and_address(): void
    {
        $hash = SubmissionContact::contactHash('Gwendolyn Marsh-Quill', self::OLD);

        $this->assertSame(64, strlen($hash));
        foreach ([hash('sha256', "Gwendolyn Marsh-Quill\n".self::OLD), hash('sha256', self::OLD), hash('sha256', 'Gwendolyn Marsh-Quill'."\n".strtolower(self::OLD))] as $plain) {
            $this->assertNotSame($plain, $hash);
        }
        $this->assertStringContainsString('value="'.$hash.'"', $this->actingAs($this->team)->get($this->base())->getContent());
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function invalid(): array
    {
        return [
            'empty name' => [['name' => ''], 'name', 'Enter the corresponding author’s name, at most 120 characters.'],
            'name of 121 characters' => [['name' => 'x'], 'name', 'Enter the corresponding author’s name, at most 120 characters.'],
            'empty address' => [['email' => ''], 'email', 'Enter a valid e-mail address.'],
            'bad address' => [['email' => 'not-an-address'], 'email', 'Enter a valid e-mail address.'],
            'address of 256 characters' => [['email' => 'x'], 'email', 'At most 255 characters.'],
            'no hash' => [['contact_hash' => ''], 'contact', SubmissionContact::STALE],
        ];
    }

    /** @param  array<string, mixed>  $values */
    #[DataProvider('invalid')]
    public function test_a_bad_input_gives_the_sentence_keeps_what_was_typed_and_changes_nothing(array $values, string $field, string $message): void
    {
        if (($values['name'] ?? null) === 'x') {
            $values['name'] = str_repeat('n', 121);
        }
        if (($values['email'] ?? null) === 'x') {
            $values['email'] = str_repeat('a', 244).'@example.org';
        }

        $response = $this->change($values + ['name' => 'Typed Name', 'email' => 'typed@example.org'])->assertRedirect($this->base().'#contact')->assertSessionHasErrors([$field => $message]);

        if ($field === 'contact') {
            $page = $this->followingRedirects()->actingAs($this->team)->put($this->contactUrl(), $this->contactBody($values + ['name' => 'Typed Name', 'email' => 'typed@example.org']))->getContent();
            $this->assertStringContainsString(SubmissionContact::STALE, $page);
        } else {
            $response->assertSessionHasInput('name', $values['name'] ?? 'Typed Name');
        }
        $this->untouched();
        $this->assertSame([], $this->transport->messages);
    }

    public function test_the_old_input_is_shown_again_and_only_name_and_address_are_kept(): void
    {
        $this->change(['email' => 'not-an-address', 'extra' => 'kept?', 'name' => 'Typed Name'])->assertSessionHasErrors('email');

        $this->assertSame(['name' => 'Typed Name', 'email' => 'not-an-address'], session()->getOldInput());
        $page = $this->followingRedirects()->actingAs($this->team)->put($this->contactUrl(), $this->contactBody(['email' => 'not-an-address', 'name' => 'Typed Name']))->getContent();
        $this->assertStringContainsString('value="Typed Name"', $page);
        $this->assertStringContainsString('value="not-an-address"', $page);
        $this->assertStringContainsString('Enter a valid e-mail address.', $page);
    }

    public function test_a_failed_link_e_mail_changes_nothing_and_the_old_link_keeps_working(): void
    {
        $this->transport->failure = fn (string $to) => $to === 'new.author@example.org' ? new TransportException('Refused for new.author@example.org') : null;

        $this->change(['name' => 'Other Name', 'email' => 'new.author@example.org'])->assertRedirect($this->base().'#contact')
            ->assertSessionHasErrors(['contact' => 'The e-mail could not be sent. Nothing was changed. Please try again later.']);

        $this->untouched();
        $this->assertSame([], $this->transport->messages);
        $this->get('/submissions/'.self::OLD_TOKEN)->assertOk();
        $warnings = array_filter($this->logged, fn (array $l) => $l[1] === 'An e-mail about a submission link could not be sent.');
        $this->assertCount(1, $warnings);
        $this->assertSame(['submission' => $this->submission->id, 'error' => TransportException::class], array_values($warnings)[0][2]);
    }

    public function test_a_failed_notice_keeps_the_change_and_says_so(): void
    {
        $this->transport->failure = fn (string $to) => $to === self::OLD ? new TransportException('Refused for '.self::OLD) : null;

        $this->change(['email' => 'new.author@example.org'])->assertSessionHas('status', 'The address is saved and the new link was sent, but the notice to the old address could not be sent.');

        $this->assertSame('new.author@example.org', $this->submission->fresh()->email);
        $this->assertCount(1, $this->transport->messages);
        $this->get('/submissions/'.$this->tokenOf())->assertOk();
    }

    public function test_the_log_lines_hold_ids_only_and_no_address_name_or_token_is_in_the_logs_or_the_session(): void
    {
        $this->transport->failure = fn (string $to) => $to === self::OLD ? new TransportException('Refused for '.self::OLD) : null;

        $this->change(['name' => 'Brand Newname', 'email' => 'new.author@example.org'])->assertSessionHasNoErrors();
        $token = $this->tokenOf();

        foreach (ContentLog::all() as $line) {
            $this->assertSame('submission', $line->kind);
            $this->assertEqualsCanonicalizing(['id', 'kind', 'action', 'actor_id', 'item_id', 'created_at'], array_keys($line->getAttributes()));
        }
        $everything = json_encode([$this->logged, session()->all(), DB::table('content_log')->get()]);
        foreach ([self::OLD, 'new.author@example.org', 'Newname', 'Marsh-Quill', $token, self::OLD_TOKEN, $this->submission->reference] as $secret) {
            $this->assertStringNotContainsString($secret, (string) $everything);
        }
        $this->assertEquals(['submission' => $this->submission->id, 'error' => TransportException::class], collect($this->logged)->first(fn (array $l) => $l[1] === 'A notice about a submission address could not be sent.')[2]);
    }

    public function test_the_three_log_words_fit_the_column_and_have_a_text(): void
    {
        foreach ([ContentLog::CONTACT_CHANGED, ContentLog::LINK_RENEWED, ContentLog::DELETED] as $word) {
            $this->assertLessThanOrEqual(20, strlen($word));
            ContentLog::write(ContentLog::KIND_SUBMISSION, $word, $this->team->id, $this->submission->id);
        }

        $texts = ContentLog::orderBy('id')->get()->map(fn ($row) => LogLines::describe('content', $row))->all();

        $this->assertSame([
            'Changed the name or e-mail address of the corresponding author of submission '.$this->submission->id,
            'Made a new private link for submission '.$this->submission->id,
            'Deleted submission '.$this->submission->id,
        ], $texts);
    }

    public function test_the_first_query_of_the_transaction_takes_the_lock_on_the_submission_row(): void
    {
        $first = null;
        $waiting = false;
        Event::listen(TransactionBeginning::class, function () use (&$waiting, &$first) {
            $waiting = true;
            $first = null;
        });
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$waiting, &$first) {
            if ($waiting) {
                $first = $query->sql;
                $waiting = false;
            }
        });

        $this->renew()->assertSessionHasNoErrors();

        $this->assertNotNull($first);
        $this->assertStringContainsString('from `submissions`', str_replace('"', '`', $first));
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertStringContainsString('for update', $first);
        }
    }

    public function test_an_address_of_a_member_of_the_review_team_is_refused_by_address_and_by_account(): void
    {
        $reviewer = User::factory()->withRoles(Role::Reviewer)->create(['email' => 'rita.reviewer@example.org']);
        $byAddress = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'Rita.Reviewer@example.org']);
        $byAccount = Submission::factory()->create(['conference_id' => $this->conference->id, 'user_id' => User::factory()->withRoles(Role::ConferenceTeam)->create()->id, 'email' => 'private.mail@example.org']);

        foreach ([$byAddress, $byAccount] as $row) {
            $this->actingAs($this->admin)->put($this->contactUrl($row), $this->contactBody(['email' => 'moved@example.org'], $row))
                ->assertSessionHasErrors(['contact' => 'This submission belongs to a member of the review team. Ask an admin of the board.']);
            $this->assertNotSame('moved@example.org', $row->fresh()->email);
        }
        $this->assertSame([], $this->transport->messages);
        $this->assertSame(0, ContentLog::count());
        $this->assertNotNull($reviewer);
    }

    public function test_a_name_alone_is_allowed_for_a_member_of_the_review_team_and_an_ordinary_member_is_not_refused(): void
    {
        User::factory()->withRoles(Role::Reviewer)->create(['email' => 'rita.reviewer@example.org']);
        $team = Submission::factory()->create(['conference_id' => $this->conference->id, 'email' => 'rita.reviewer@example.org']);
        $member = User::factory()->create(['email' => 'mina.member@example.org']);
        $plain = Submission::factory()->create(['conference_id' => $this->conference->id, 'user_id' => $member->id, 'email' => 'mina.member@example.org']);

        $this->actingAs($this->team)->put($this->contactUrl($team), $this->contactBody(['name' => 'Rita Renamed'], $team))->assertSessionHas('status', 'The name is saved.');
        $this->actingAs($this->team)->put($this->contactUrl($plain), $this->contactBody(['email' => 'moved@example.org'], $plain))->assertSessionHasNoErrors();

        $this->assertSame('moved@example.org', $plain->fresh()->email);
        $this->assertSame('rita.reviewer@example.org', $team->fresh()->email);
    }

    public function test_a_waiting_decision_goes_to_the_new_address(): void
    {
        $this->finished();
        $this->saved('accept');
        $this->change(['email' => 'new.author@example.org'])->assertSessionHasNoErrors();
        $this->transport->messages = [];

        $this->actingAs($this->editor)->post($this->sendUrl(), $this->seen())->assertSessionHasNoErrors();

        $this->assertSame(['new.author@example.org'], $this->transport->messages[0]['recipients']);
        $this->assertNotNull(Conference::first());
    }

    public function test_an_address_the_mail_server_cannot_use_is_refused(): void
    {
        $this->change(['email' => 'test@localhost'])->assertSessionHasErrors(['email' => 'Enter a valid e-mail address.']);
        $this->untouched();
    }
}
