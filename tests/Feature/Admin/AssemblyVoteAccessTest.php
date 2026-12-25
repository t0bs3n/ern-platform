<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoteExclusion;
use App\Models\AssemblyVoter;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-12: access to every address of the votes. Only admins pass; a wrong role changes nothing. */
class AssemblyVoteAccessTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    private Assembly $assembly;

    private AssemblyVote $question;

    private AssemblyVote $election;

    private AssemblyCandidate $candidate;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->question = $this->vote($this->assembly, AssemblyVote::DRAFT);
        $this->election = $this->vote($this->assembly, AssemblyVote::DRAFT, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'position' => 2]);
        $this->member = $this->voter($this->assembly);
        $this->candidate = $this->candidate($this->election, $this->member, $this->member->full_name);
    }

    /** @return array<string, array{string, string, int}> method, address ({a} assembly, {v} question, {e} election, {c} candidate, {m} member), status of an admin */
    public static function addresses(): array
    {
        return [
            'new question' => ['get', '/admin/assembly/{a}/votes/new?kind=question', 200],
            'new election' => ['get', '/admin/assembly/{a}/votes/new?kind=election', 200],
            'store' => ['post', '/admin/assembly/{a}/votes/new', 302],
            'show' => ['get', '/admin/assembly/{a}/votes/{v}', 200],
            'show election' => ['get', '/admin/assembly/{a}/votes/{e}', 200],
            'update' => ['put', '/admin/assembly/{a}/votes/{v}', 302],
            'subject' => ['put', '/admin/assembly/{a}/votes/{v}/subject', 302],
            'add candidate' => ['post', '/admin/assembly/{a}/votes/{e}/candidates', 302],
            'remove candidate' => ['post', '/admin/assembly/{a}/votes/{e}/candidates/{c}/remove', 302],
            'leave out' => ['post', '/admin/assembly/{a}/votes/{v}/left-out', 302],
            'take back' => ['post', '/admin/assembly/{a}/votes/{v}/left-out/{m}/remove', 302],
            'open' => ['post', '/admin/assembly/{a}/votes/{v}/open', 302],
            'close' => ['post', '/admin/assembly/{a}/votes/{v}/close', 302],
            'cancel page' => ['get', '/admin/assembly/{a}/votes/{v}/cancel', 200],
            'cancel' => ['post', '/admin/assembly/{a}/votes/{v}/cancel', 302],
        ];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace(
            ['{a}', '{v}', '{e}', '{c}', '{m}'],
            [(string) $this->assembly->id, (string) $this->question->id, (string) $this->election->id, (string) $this->candidate->id, (string) $this->member->id],
            $address,
        );
        $body = in_array($method, ['post', 'put'], true)
            ? ['kind' => 'question', 'title' => 'Invented wording', 'topic' => 'general', 'member' => $this->member->id]
            : [];
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $body);
    }

    private function snapshot(): string
    {
        return json_encode([
            AssemblyVote::orderBy('id')->get()->toArray(), AssemblyCandidate::orderBy('id')->get()->toArray(), AssemblyVoteExclusion::count(),
            AssemblyVoter::count(), AssemblyBallot::count(), MemberAdminLog::count(),
        ]);
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $address, int $status): void
    {
        $this->asUser(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status);
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_member_editor_lecture_team_and_database_lead_get_403(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_admin_is_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->asUser(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, $address)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_unknown_assembly_is_refused_like_a_known_one(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/assembly/999999/votes/new?kind=question')->assertForbidden();
        $this->actingAs(User::factory()->create())->get('/admin/assembly/'.$this->assembly->id.'/votes/999999')->assertForbidden();
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/assembly/'.$this->assembly->id.'/votes/999999')->assertNotFound();
    }

    /** A closed question and a closed election with one elected candidate: the targets of the addresses of R8-14. @return array{AssemblyVote, AssemblyVote, AssemblyCandidate} */
    private function results(): array
    {
        $counts = ['present_count' => 0, 'ballots_count' => 0, 'yes_count' => 0, 'no_count' => 0, 'abstain_count' => 0, 'passed' => false];
        $closed = $this->vote($this->assembly, AssemblyVote::CLOSED, ['position' => 5] + $counts);
        $election = $this->vote($this->assembly, AssemblyVote::CLOSED, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'position' => 6, 'ballots_count' => 0, 'empty_count' => 0, 'present_count' => 0]);
        $person = $this->candidate($election, null, 'Elected Person (example)');
        $person->forceFill(['votes' => 1, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED])->save();

        return [$closed, $election, $person];
    }

    private function fresh(?User $user): self
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user ?? User::factory()->withRoles(Role::Admin)->create());
    }

    /** @return list<list<Role>> */
    private static function wrongRoles(): array
    {
        return [[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]];
    }

    public function test_the_confirm_page_and_the_confirm_action_pass_for_an_admin_with_a_fresh_password(): void
    {
        [$closed, $election, $person] = $this->results();
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->fresh($admin)->get('/admin/assembly/'.$this->assembly->id.'/votes/'.$closed->id.'/confirm')->assertOk();
        $this->fresh($admin)->post('/admin/assembly/'.$this->assembly->id.'/votes/'.$closed->id.'/confirm')->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $closed->fresh()->status);
        $this->actingAs($admin)->post('/admin/assembly/'.$this->assembly->id.'/votes/'.$election->id.'/candidates/'.$person->id.'/accepted', ['accepted' => '1'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($person->fresh()->accepted_at);
    }

    public function test_the_three_addresses_refuse_every_wrong_role_with_403_and_change_nothing(): void
    {
        [$closed, $election, $person] = $this->results();
        $base = '/admin/assembly/'.$this->assembly->id.'/votes/';
        $before = $this->snapshot();

        foreach (self::wrongRoles() as $roles) {
            $user = User::factory()->withRoles(...$roles)->create();
            $this->fresh($user)->get($base.$closed->id.'/confirm')->assertForbidden();
            $this->fresh($user)->post($base.$closed->id.'/confirm')->assertForbidden();
            $this->fresh($user)->post($base.$election->id.'/candidates/'.$person->id.'/accepted', ['accepted' => '1'])->assertForbidden();
        }
        $unapproved = User::factory()->unapproved()->withRoles(Role::Admin)->create();
        $this->fresh($unapproved)->get($base.$closed->id.'/confirm')->assertForbidden();
        $this->fresh($unapproved)->post($base.$closed->id.'/confirm')->assertForbidden();
        $this->fresh($unapproved)->post($base.$election->id.'/candidates/'.$person->id.'/accepted', ['accepted' => '1'])->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    public function test_a_guest_is_sent_to_sign_in_on_the_three_addresses(): void
    {
        [$closed, $election, $person] = $this->results();
        $base = '/admin/assembly/'.$this->assembly->id.'/votes/';
        $before = $this->snapshot();

        $this->get($base.$closed->id.'/confirm')->assertRedirect('/members/sign-in');
        $this->post($base.$closed->id.'/confirm')->assertRedirect('/members/sign-in');
        $this->post($base.$election->id.'/candidates/'.$person->id.'/accepted', ['accepted' => '1'])->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_confirm_without_fresh_password_redirects_to_password_check(): void
    {
        [$closed] = $this->results();
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $address = '/admin/assembly/'.$this->assembly->id.'/votes/'.$closed->id.'/confirm';
        $before = $this->snapshot();

        $old = now()->subMinutes(16)->unix();
        $this->withSession(['auth.password_confirmed_at' => $old])->actingAs($admin)->get($address)->assertRedirect('/members/confirm-password');
        $this->withSession(['auth.password_confirmed_at' => $old])->actingAs($admin)->post($address)->assertRedirect('/members/confirm-password');
        $this->actingAs($admin)->post($address)->assertRedirect('/members/confirm-password');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('closed', $closed->fresh()->status);
    }

    public function test_wrong_role_gets_403_not_the_password_page(): void
    {
        [$closed] = $this->results();
        $address = '/admin/assembly/'.$this->assembly->id.'/votes/'.$closed->id.'/confirm';
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->get($address)->assertForbidden();
        $this->actingAs($editor)->post($address)->assertForbidden();
    }

    public function test_the_acceptance_needs_no_password_check_and_a_candidate_of_another_vote_is_404(): void
    {
        [$closed, $election, $person] = $this->results();
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $base = '/admin/assembly/'.$this->assembly->id.'/votes/';

        $this->actingAs($admin)->post($base.$closed->id.'/candidates/'.$person->id.'/accepted', ['accepted' => '1'])->assertNotFound();
        $this->actingAs($admin)->post($base.$election->id.'/candidates/'.$person->id.'/accepted', ['accepted' => '1'])->assertRedirect($base.$election->id);
        $this->actingAs($admin)->post('/admin/assembly/999999/votes/'.$election->id.'/candidates/'.$person->id.'/accepted')->assertNotFound();
        $this->actingAs($admin)->get($base.'abc/confirm')->assertNotFound();
    }

    /** An extraordinary member and a passed, confirmed vote about them: the target of the address of R8-16. @return array{AssemblyVote, User} */
    private function applicable(): array
    {
        $subject = User::factory()->extraordinary()->create(['first_name' => 'Mira', 'last_name' => 'Falkenhain']);
        $vote = $this->vote($this->assembly, AssemblyVote::CONFIRMED, [
            'topic' => 'make_ordinary', 'subject_user_id' => $subject->id, 'position' => 7, 'passed' => true,
            'present_count' => 0, 'ballots_count' => 0, 'yes_count' => 0, 'no_count' => 0, 'abstain_count' => 0,
        ]);

        return [$vote, $subject];
    }

    private function applyAddress(AssemblyVote $vote): string
    {
        return '/admin/assembly/'.$this->assembly->id.'/votes/'.$vote->id.'/apply';
    }

    public function test_admin_with_fresh_password_can_apply(): void
    {
        [$vote, $subject] = $this->applicable();

        $this->fresh(null)->post($this->applyAddress($vote))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('ordinary', $subject->fresh()->membership_kind->value);
        $this->assertNotNull($vote->fresh()->applied_at);
    }

    public function test_member_editor_lecture_team_database_lead_get_403_and_nothing_changes_on_apply(): void
    {
        [$vote, $subject] = $this->applicable();
        $before = $this->snapshot();

        foreach (self::wrongRoles() as $roles) {
            $this->fresh(User::factory()->withRoles(...$roles)->create())->post($this->applyAddress($vote))->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('extraordinary', $subject->fresh()->membership_kind->value);
    }

    public function test_wrong_role_never_sees_password_page_on_apply(): void
    {
        [$vote] = $this->applicable();
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->post($this->applyAddress($vote))->assertForbidden();
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($editor)->post($this->applyAddress($vote))->assertForbidden();
    }

    public function test_guest_sent_to_sign_in_on_apply(): void
    {
        [$vote] = $this->applicable();
        $before = $this->snapshot();

        $this->post($this->applyAddress($vote))->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_unapproved_admin_gets_403_on_apply(): void
    {
        [$vote] = $this->applicable();
        $before = $this->snapshot();

        $this->fresh(User::factory()->unapproved()->withRoles(Role::Admin)->create())->post($this->applyAddress($vote))->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_stale_password_redirects_to_password_check_and_nothing_changes_on_apply(): void
    {
        [$vote, $subject] = $this->applicable();
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $before = $this->snapshot();

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($admin)->post($this->applyAddress($vote))->assertRedirect('/members/confirm-password');
        $this->actingAs($admin)->post($this->applyAddress($vote))->assertRedirect('/members/confirm-password');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('extraordinary', $subject->fresh()->membership_kind->value);
    }

    public function test_vote_of_another_assembly_and_unknown_assembly_404_on_apply(): void
    {
        [$vote] = $this->applicable();
        $other = $this->assembly(Assembly::OPEN, '2027-04-12 18:00');
        $before = $this->snapshot();

        $this->fresh(null)->post('/admin/assembly/'.$other->id.'/votes/'.$vote->id.'/apply')->assertNotFound();
        $this->fresh(null)->post('/admin/assembly/999999/votes/'.$vote->id.'/apply')->assertNotFound();
        $this->fresh(null)->post($this->applyAddress($vote).'x')->assertNotFound();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_get_on_apply_address_is_405(): void
    {
        [$vote] = $this->applicable();

        $this->fresh(null)->get($this->applyAddress($vote))->assertStatus(405);
    }

    /** A draft election with one candidate for one place, in the same open assembly. */
    private function singleCandidate(): AssemblyVote
    {
        $vote = $this->vote($this->assembly, AssemblyVote::DRAFT, ['kind' => AssemblyVote::ELECTION, 'topic' => 'election', 'places' => 1, 'position' => 7, 'title' => 'Auditor (example)']);
        $this->candidate($vote, $this->named('Una', 'Solo'), 'Una Solo', 1);

        return $vote;
    }

    public function test_wrong_roles_cannot_open_single_candidate_election(): void
    {
        $vote = $this->singleCandidate();
        $before = $this->snapshot();

        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->actingAs(User::factory()->withRoles(...$roles)->create())->post($this->path($this->assembly, $vote, '/open'))->assertForbidden();
        }

        $this->assertSame($before, $this->snapshot());
        $this->assertSame(['election', 'draft'], [$vote->fresh()->kind, $vote->fresh()->status]);
    }

    public function test_guest_open_single_candidate_goes_to_sign_in(): void
    {
        $vote = $this->singleCandidate();

        $this->post($this->path($this->assembly, $vote, '/open'))->assertRedirect('/members/sign-in');

        $this->assertSame(['election', 'draft'], [$vote->fresh()->kind, $vote->fresh()->status]);
    }

    public function test_wrong_roles_cannot_accept_on_unopposed(): void
    {
        $vote = $this->vote($this->assembly, AssemblyVote::CLOSED, ['topic' => 'election', 'places' => 1, 'position' => 8, 'title' => 'Auditor (example)', 'present_count' => 1, 'ballots_count' => 1, 'yes_count' => 1, 'no_count' => 0, 'abstain_count' => 0, 'passed' => true]);
        $person = $this->candidate($vote, null, 'Una Solo (example)');
        $person->forceFill(['votes' => 1, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED])->save();
        $address = $this->path($this->assembly, $vote, '/candidates/'.$person->id.'/accepted');

        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->actingAs(User::factory()->withRoles(...$roles)->create())->post($address, ['accepted' => '1'])->assertForbidden();
        }

        auth()->logout();
        $this->flushSession();
        $this->post($address, ['accepted' => '1'])->assertRedirect('/members/sign-in');

        $this->assertNull($person->fresh()->accepted_at);
    }
}
