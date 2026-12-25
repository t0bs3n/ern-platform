<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-23: who may upload, save and send the speaker's materials. All people are invented. */
class SpeakerMaterialsAccessTest extends TestCase
{
    use MakesMyLectures;
    use MakesSlideFiles;
    use RefreshDatabase;

    private const ENDS = ['slides', 'materials', 'materials/send'];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        $this->tearDownSlideFiles();
        parent::tearDown();
    }

    /** @return array<string, string> */
    private function body(string $end): array
    {
        return $end === 'slides' ? ['slides' => $this->pdfFile()] : ['mat_reading' => 'Invented text.'];
    }

    private function address(int|string $id, string $end): string
    {
        return '/teaching/my-lectures/proposals/'.$id.'/'.$end;
    }

    /** @return array<string, array{list<Role>}> */
    public static function otherRoles(): array
    {
        return [
            'no role at all' => [[]], 'lecture team only' => [[Role::LectureTeam]], 'editor only' => [[Role::Editor]],
            'Database Lead only' => [[Role::DatabaseLead]], 'reviewer only' => [[Role::Reviewer]], 'admin only' => [[Role::Admin]],
            'conference team only' => [[Role::ConferenceTeam]], 'final editor only' => [[Role::FinalEditor]],
        ];
    }

    public function test_wrong_token_gives_404_and_changes_nothing(): void
    {
        [$p] = $this->proposalWithToken(['step' => 3, 'perm_slides_share' => true]);
        $before = $this->snapshotOf($p);
        $wrong = '/teaching/my-lectures/'.str_repeat('a', 48);

        foreach (['slides' => ['slides' => $this->pdfFile()], 'texts' => ['mat_reading' => 'Text.'], 'send' => []] as $do => $body) {
            $this->post($wrong, ['do' => $do] + $body)->assertNotFound()->assertSee('Send me my link again');
        }

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_another_members_proposal_404_and_unchanged(): void
    {
        $mine = LectureProposal::factory()->create(['step' => 3, 'perm_slides_share' => true, 'user_id' => User::factory()->create()->id]);
        $other = User::factory()->withRoles(Role::LectureTeam, Role::Admin)->create();
        $before = $this->snapshotOf($mine);

        foreach (self::ENDS as $end) {
            $this->actingAs($other)->post($this->address($mine->id, $end), $this->body($end))->assertNotFound();
        }

        $this->assertSame($before, $this->snapshotOf($mine));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_a_guest_proposal_with_the_same_address_is_not_theirs(): void
    {
        $member = User::factory()->create();
        $guest = LectureProposal::factory()->create(['step' => 3, 'perm_slides_share' => true, 'email' => $member->email]);
        $before = $this->snapshotOf($guest);

        foreach (self::ENDS as $end) {
            $this->actingAs($member)->post($this->address($guest->id, $end), $this->body($end))->assertNotFound();
        }

        $this->assertSame($before, $this->snapshotOf($guest));
    }

    public function test_unknown_number_gives_404(): void
    {
        $member = User::factory()->create();
        foreach (self::ENDS as $end) {
            $this->actingAs($member)->post($this->address(999999, $end), $this->body($end))->assertNotFound();
        }
    }

    public function test_guest_is_sent_to_sign_in(): void
    {
        $p = LectureProposal::factory()->create(['step' => 3, 'perm_slides_share' => true]);
        $before = $this->snapshotOf($p);

        foreach (self::ENDS as $end) {
            $this->post($this->address($p->id, $end), $this->body($end))->assertRedirect('/members/sign-in');
        }

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /** @param  list<Role>  $roles */
    #[DataProvider('otherRoles')]
    public function test_roles_without_the_member_role_get_403(array $roles): void
    {
        $user = $this->withoutMemberRole(...$roles);
        $p = LectureProposal::factory()->create(['step' => 3, 'perm_slides_share' => true, 'user_id' => $user->id]);
        $before = $this->snapshotOf($p);

        foreach (self::ENDS as $end) {
            $this->actingAs($user)->post($this->address($p->id, $end), $this->body($end))->assertForbidden();
        }

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_routes_have_auth_can_and_where_number(): void
    {
        foreach (['teaching.my-lectures.slides', 'teaching.my-lectures.texts', 'teaching.my-lectures.send'] as $name) {
            $route = app('router')->getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('auth', $route->gatherMiddleware(), $name);
            $this->assertContains('can:use-member-area', $route->gatherMiddleware(), $name);
            $this->assertContains('throttle:my-lectures-member', $route->gatherMiddleware(), $name);
            $this->assertSame('[0-9]{1,18}', $route->wheres['id'] ?? null, $name);
            $this->assertContains('POST', $route->methods(), $name);
            $this->assertNotContains('GET', $route->methods(), $name);
        }
        $this->assertSame('[0-9]{1,18}', app('router')->getRoutes()->getByName('admin.teaching.proposals.slides')->wheres['proposal']);
    }

    public function test_a_letter_in_the_number_does_not_match(): void
    {
        $this->actingAs(User::factory()->create());
        foreach (self::ENDS as $end) {
            $this->post($this->address('1abc', $end))->assertNotFound();
        }
    }

    public function test_get_on_the_post_routes_gives_405(): void
    {
        $member = User::factory()->create();
        $p = LectureProposal::factory()->create(['step' => 3, 'user_id' => $member->id]);

        foreach (self::ENDS as $end) {
            $this->actingAs($member)->get($this->address($p->id, $end))->assertStatus(405);
        }
    }

    public function test_post_without_csrf_token_gives_419_also_for_a_file(): void
    {
        $member = User::factory()->create();
        [$p, $token] = $this->proposalWithToken(['step' => 3, 'perm_slides_share' => true, 'user_id' => $member->id]);
        $before = $this->snapshotOf($p);
        // The test run switches the check off; switch it back on.
        $this->app->instance('env', 'staging');

        foreach (self::ENDS as $end) {
            $this->actingAs($member)->post($this->address($p->id, $end), $this->body($end))->assertStatus(419);
        }
        $this->post('/teaching/my-lectures/'.$token, ['do' => 'slides', 'slides' => $this->pdfFile()])->assertStatus(419);
        $this->post('/teaching/my-lectures/'.$token, ['do' => 'texts', 'mat_reading' => 'Text.'])->assertStatus(419);
        $this->post('/teaching/my-lectures/'.$token, ['do' => 'send'])->assertStatus(419);

        $this->assertSame($before, $this->snapshotOf($p));
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
