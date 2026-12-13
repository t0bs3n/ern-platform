<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-21: who may link an abstract in the unit editor. All data is invented. */
class TeachingAbstractLinkAccessTest extends TestCase
{
    use RefreshDatabase;

    private TeachingUnit $unit;

    private ConferenceAbstract $abstract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unit = TeachingUnit::factory()->create();
        $this->abstract = ConferenceAbstract::factory()->published()->for(Conference::factory()->state(['status' => Conference::PAST]))->create();
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return ['link' => ['post', '/admin/teaching/units/{u}/abstract'], 'unlink' => ['delete', '/admin/teaching/units/{u}/abstract']];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace('{u}', (string) $this->unit->id, $address);
        $body = $method === 'post' ? ['abstract_id' => $this->abstract->id] : [];

        return ($user ? $this->actingAs($user) : $this)->{$method}($address, $body);
    }

    private function assertNothingWritten(): void
    {
        $this->assertNull($this->unit->fresh()->conference_abstract_id);
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address): void
    {
        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertNothingWritten();
    }

    #[DataProvider('addresses')]
    public function test_every_other_role_is_refused(string $method, string $address): void
    {
        foreach ([[], [Role::Editor], [Role::DatabaseLead], [Role::Reviewer], [Role::ConferenceTeam], [Role::FinalEditor]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertNothingWritten();
    }

    public function test_the_lecture_team_and_an_admin_may_link_and_unlink(): void
    {
        foreach ([Role::LectureTeam, Role::Admin] as $role) {
            $user = User::factory()->withRoles($role)->create();
            $this->asUser($user, 'post', '/admin/teaching/units/{u}/abstract')->assertRedirect()->assertSessionHasNoErrors();
            $this->assertSame($this->abstract->id, $this->unit->fresh()->conference_abstract_id);
            $this->asUser($user, 'delete', '/admin/teaching/units/{u}/abstract')->assertRedirect()->assertSessionHasNoErrors();
            $this->assertNull($this->unit->fresh()->conference_abstract_id);
        }
    }

    public function test_the_editor_shows_the_card_to_the_lecture_team_only(): void
    {
        $address = '/admin/teaching/units/'.$this->unit->id;
        $this->actingAs(User::factory()->withRoles(Role::LectureTeam)->create())->get($address)->assertOk()->assertSee('From the abstract');
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->get($address)->assertForbidden();
    }

    public function test_a_non_numeric_or_unknown_unit_answers_404(): void
    {
        $user = User::factory()->withRoles(Role::LectureTeam)->create();
        foreach (['abc', '999999'] as $id) {
            $this->actingAs($user)->post('/admin/teaching/units/'.$id.'/abstract', ['abstract_id' => $this->abstract->id])->assertNotFound();
            $this->actingAs($user)->delete('/admin/teaching/units/'.$id.'/abstract')->assertNotFound();
        }
    }
}
