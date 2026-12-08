<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Mail\MyLecturesLink;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use App\Teaching\ProposalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R3-17: the ERN owner (only the lecture team and admins) and the internal notes (never shown to the speaker). */
class ProposalOwnerAndNotesTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    private function url(LectureProposal $proposal, string $action = ''): string
    {
        return '/admin/teaching/proposals/'.$proposal->id.($action === '' ? '' : '/'.$action);
    }

    private function hash(?string $stored): string
    {
        return ProposalWorkflow::notesHash($stored);
    }

    public function test_the_owner_select_offers_only_the_lecture_team_and_admins(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Adina', 'last_name' => 'Invented']);
        $member = User::factory()->create(['first_name' => 'Plain', 'last_name' => 'Member']);
        $editor = User::factory()->withRoles(Role::Editor)->create(['first_name' => 'Edda', 'last_name' => 'Editor']);
        $unapproved = User::factory()->withRoles(Role::LectureTeam)->unapproved()->create(['first_name' => 'Una', 'last_name' => 'Approved']);
        $ended = User::factory()->withRoles(Role::LectureTeam)->create(['first_name' => 'Ended', 'last_name' => 'Member', 'membership_ended_at' => now()]);
        $proposal = LectureProposal::factory()->create();

        $html = $this->actingAs($this->team)->get($this->url($proposal))->assertSee('ERN owner')->assertSee('Nobody yet')->getContent();

        $this->assertStringContainsString('value="'.$this->team->id.'"', $html);
        $this->assertStringContainsString('value="'.$admin->id.'"', $html);
        foreach ([$member, $editor, $unapproved, $ended] as $user) {
            $this->assertStringNotContainsString('<option value="'.$user->id.'"', $html);
        }
    }

    public function test_a_posted_id_of_a_plain_member_is_refused_and_nothing_changes(): void
    {
        $member = User::factory()->withRoles(Role::Editor, Role::Reviewer)->create();
        $unapproved = User::factory()->withRoles(Role::LectureTeam)->unapproved()->create();
        $proposal = LectureProposal::factory()->create(['owner_id' => $this->team->id]);

        foreach ([$member->id, $unapproved->id] as $id) {
            $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => $id])
                ->assertRedirect($this->url($proposal))->assertSessionHasErrors(['owner_id' => 'Choose a person from the lecture team.']);
        }
        $this->assertSame($this->team->id, (int) $proposal->fresh()->owner_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_an_unknown_id_or_a_list_is_refused(): void
    {
        $proposal = LectureProposal::factory()->create();

        foreach ([999999, 'abc', ['1'], 0, -1] as $id) {
            $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => $id])->assertRedirect($this->url($proposal))->assertSessionHasErrors('owner_id');
        }
        $this->assertNull($proposal->fresh()->owner_id);
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_owner_is_set_and_cleared_and_logged_without_an_id(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $proposal = LectureProposal::factory()->create();

        $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => $admin->id])
            ->assertRedirect($this->url($proposal))->assertSessionHas('status', 'The ERN owner is saved.');
        $this->assertSame($admin->id, (int) $proposal->fresh()->owner_id);
        $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($proposal->fresh()->owner_id);
        // The same value again writes no new line.
        $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => ''])->assertSessionHasNoErrors();

        $lines = TeachingLog::where('lecture_proposal_id', $proposal->id)->orderBy('id')->get();
        $this->assertSame([TeachingLog::OWNER, TeachingLog::OWNER], $lines->pluck('action')->all());
        $this->assertSame(['set', 'cleared'], $lines->pluck('detail')->all());
    }

    public function test_saving_the_same_owner_again_writes_no_log_line(): void
    {
        $proposal = LectureProposal::factory()->create();
        $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => (string) $this->team->id])->assertSessionHasNoErrors();
        $lines = TeachingLog::query()->count();

        $this->actingAs($this->team)->put($this->url($proposal, 'owner'), ['owner_id' => (string) $this->team->id])->assertSessionHasNoErrors();

        $this->assertSame($lines, TeachingLog::query()->count());
        $this->assertSame($this->team->id, $proposal->fresh()->owner_id);
    }

    public function test_an_owner_who_lost_the_role_shows_the_line(): void
    {
        $gone = User::factory()->withRoles(Role::LectureTeam)->create(['first_name' => 'Gone', 'last_name' => 'Invented']);
        $proposal = LectureProposal::factory()->create(['owner_id' => $gone->id]);
        $gone->roles()->where('role', Role::LectureTeam->value)->delete();

        $html = $this->actingAs($this->team)->get($this->url($proposal))->assertSee('Gone Invented is no longer on the lecture team. Choose another owner.')->getContent();
        $this->assertStringNotContainsString('<option value="'.$gone->id.'"', $html);
    }

    public function test_the_owner_never_reaches_the_speaker(): void
    {
        $owner = User::factory()->withRoles(Role::LectureTeam)->create(['first_name' => 'Ownerfirst', 'last_name' => 'Ownerlast']);
        [, $token] = $this->proposalWithToken(['owner_id' => $owner->id]);

        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertDontSee('Ownerfirst')->assertDontSee('Ownerlast')->assertDontSee('ERN owner');
    }

    public function test_notes_are_saved_and_logged_without_text(): void
    {
        $proposal = LectureProposal::factory()->create();

        $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => "  Invented-Note-Text\r\nsecond line  ", 'notes_hash' => $this->hash(null)])
            ->assertRedirect($this->url($proposal))->assertSessionHas('status', 'The notes are saved.');

        $this->assertSame("Invented-Note-Text\nsecond line", $proposal->fresh()->internal_notes);
        $line = TeachingLog::where('lecture_proposal_id', $proposal->id)->sole();
        $this->assertSame([TeachingLog::NOTES, null], [$line->action, $line->detail]);
        $this->assertStringNotContainsString('Invented-Note-Text', (string) json_encode(DB::table('teaching_log')->get()));
        $this->actingAs($this->team)->get($this->url($proposal))->assertSee('Invented-Note-Text')->assertSee('Only the lecture team sees this.')->assertSee('Never sent to the speaker.');
    }

    public function test_empty_notes_clear_the_notes(): void
    {
        $proposal = LectureProposal::factory()->create(['internal_notes' => 'Invented note.']);

        $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => '  ', 'notes_hash' => $this->hash('Invented note.')])->assertSessionHasNoErrors();

        $this->assertNull($proposal->fresh()->internal_notes);
    }

    public function test_unchanged_notes_write_no_log_line(): void
    {
        $proposal = LectureProposal::factory()->create(['internal_notes' => 'Invented note.']);

        $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => 'Invented note.', 'notes_hash' => $this->hash('Invented note.')])
            ->assertSessionHas('status', 'The notes are saved.');

        $this->assertSame(0, TeachingLog::count());
    }

    public function test_notes_too_long_are_refused(): void
    {
        $proposal = LectureProposal::factory()->create();

        $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => str_repeat('a', 5001), 'notes_hash' => $this->hash(null)])
            ->assertRedirect($this->url($proposal))->assertSessionHasErrors(['internal_notes' => 'This is too long.']);

        $this->assertNull($proposal->fresh()->internal_notes);
        $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => str_repeat('a', 5000), 'notes_hash' => $this->hash(null)])->assertSessionHasNoErrors();
        $this->assertSame(5000, strlen((string) $proposal->fresh()->internal_notes));
    }

    public function test_stale_notes_are_refused_and_the_typed_text_is_kept(): void
    {
        $proposal = LectureProposal::factory()->create(['internal_notes' => 'First version.']);
        $seen = $this->hash('First version.');
        $proposal->forceFill(['internal_notes' => 'Someone else wrote this.'])->save();

        $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => 'My typed text.', 'notes_hash' => $seen])
            ->assertRedirect($this->url($proposal))->assertSessionHasErrors(['internal_notes' => ProposalWorkflow::STALE])->assertSessionHasInput('internal_notes', 'My typed text.');

        $this->assertSame('Someone else wrote this.', $proposal->fresh()->internal_notes);
        $this->assertSame(0, TeachingLog::count());
        // The page after the refusal holds the typed text and the new hash.
        $this->actingAs($this->team)->get($this->url($proposal))->assertSee('My typed text.')->assertSee('value="'.$this->hash('Someone else wrote this.').'"', false);
    }

    public function test_a_missing_or_forged_notes_hash_is_refused(): void
    {
        $proposal = LectureProposal::factory()->create();

        foreach ([[], ['notes_hash' => 'abc'], ['notes_hash' => ['x']]] as $body) {
            $this->actingAs($this->team)->put($this->url($proposal, 'notes'), ['internal_notes' => 'Text.'] + $body)->assertRedirect($this->url($proposal))->assertSessionHasErrors('notes_hash');
        }
        $this->assertNull($proposal->fresh()->internal_notes);
    }

    public function test_notes_do_not_appear_in_my_lectures_the_link_mail_or_the_data_download(): void
    {
        Mail::fake();
        $member = User::factory()->create(['email' => 'speaker@example.test']);
        [$proposal, $token] = $this->proposalWithToken(['user_id' => $member->id, 'email' => 'speaker@example.test', 'internal_notes' => 'Invented-Secret-Note']);

        $this->get('/teaching/my-lectures/'.$token)->assertOk()->assertDontSee('Invented-Secret-Note')->assertDontSee('Internal notes');
        $this->actingAs($member)->get('/teaching/my-lectures')->assertOk()->assertDontSee('Invented-Secret-Note');
        $this->actingAs($member)->get('/members/profile/data')->assertOk()->assertDontSee('Invented-Secret-Note')->assertDontSee('internal_notes');

        $this->post('/teaching/my-lectures/link', ['email' => 'speaker@example.test']);
        Mail::assertSent(MyLecturesLink::class, function (MyLecturesLink $mail) {
            $team = (string) config('ern.lecture_team_email');

            return ! str_contains($mail->render().view('mail.my-lectures-link-text', ['links' => $mail->links, 'team' => $team])->render(), 'Invented-Secret-Note');
        });
    }
}
