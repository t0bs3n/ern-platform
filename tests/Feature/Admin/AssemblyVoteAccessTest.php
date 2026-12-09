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

    public function test_an_unknown_assembly_answers_404_before_the_gate(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/assembly/999999/votes/new?kind=question')->assertNotFound();
        $this->actingAs(User::factory()->create())->get('/admin/assembly/'.$this->assembly->id.'/votes/999999')->assertNotFound();
    }
}
