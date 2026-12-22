<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\MakesAcceptedSubmissions;
use Tests\TestCase;

/** R5-15: who may download the accepted abstracts, and what a person's own submission does to the file. Invented people only. */
class SubmissionExportAccessTest extends TestCase
{
    use MakesAcceptedSubmissions;
    use RefreshDatabase;

    private const URL = '/admin/conference/ernc28/submissions/export.csv';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAccepted();
    }

    public function test_a_guest_goes_to_sign_in(): void
    {
        $this->accepted();
        $this->get(self::URL)->assertRedirect('/members/sign-in');
        $this->assertSame(0, ContentLog::count());
    }

    /** @return array<string, array{?Role, bool}> */
    public static function wrongRoles(): array
    {
        return [
            'member' => [null, true], 'editor' => [Role::Editor, true], 'lecture team' => [Role::LectureTeam, true], 'database lead' => [Role::DatabaseLead, true],
            'reviewer' => [Role::Reviewer, true], 'final editor' => [Role::FinalEditor, true], 'unapproved team member' => [Role::ConferenceTeam, false],
        ];
    }

    #[DataProvider('wrongRoles')]
    public function test_a_wrong_role_gets_403_every_time(?Role $role, bool $approved): void
    {
        $this->accepted();
        $factory = $approved ? User::factory() : User::factory()->unapproved();
        $user = ($role === null ? $factory : $factory->withRoles($role))->create();

        // Also after the limit of ten: the limit never answers in place of the refusal.
        for ($i = 0; $i < 11; $i++) {
            $this->actingAs($user)->get(self::URL)->assertForbidden();
        }
        $this->assertSame(0, ContentLog::count());
    }

    public function test_the_team_and_an_admin_download_and_the_final_editor_sees_no_button(): void
    {
        $this->accepted();
        foreach ([$this->team, $this->admin] as $user) {
            $this->actingAs($user)->get(self::URL)->assertOk();
        }
        $this->actingAs($this->editor)->get('/admin/conference/ernc28/submissions')->assertOk()->assertDontSee('export.csv');
    }

    public function test_an_unknown_conference_and_a_post_are_refused(): void
    {
        $this->actingAs($this->team)->get('/admin/conference/ernc00/submissions/export.csv')->assertNotFound();
        $this->actingAs($this->team)->post(self::URL)->assertStatus(405);
    }

    public function test_the_own_submission_is_left_out_and_said_on_the_card_and_in_the_file_name(): void
    {
        $this->accepted(['title' => 'Somebody elses work']);
        foreach ([$this->team, $this->admin] as $user) {
            $own = $this->accepted(['title' => 'My own work by account', 'user_id' => $user->id]);
            $byAddress = $this->accepted(['title' => 'My own work by address']);
            $byAddress->newQuery()->whereKey($byAddress->id)->update(['email' => strtoupper($user->email)]);

            $response = $this->actingAs($user)->get(self::URL)->assertOk();
            $this->assertStringContainsString('Somebody elses work', $response->getContent());
            $this->assertStringNotContainsString('My own work', $response->getContent());
            $this->assertStringNotContainsString((string) $own->reference, $response->getContent());
            $this->assertStringContainsString('-not-complete.csv"', $response->headers->get('Content-Disposition'));
            $this->actingAs($user)->get('/admin/conference/ernc28/submissions')->assertOk()
                ->assertSee('Your own accepted submissions are not in your file. Ask another member of the conference team to download it.');

            // Another member of the team gets the complete file.
            $other = User::factory()->withRoles(Role::ConferenceTeam)->create();
            $response = $this->actingAs($other)->get(self::URL)->assertOk();
            $this->assertStringContainsString('My own work by account', $response->getContent());
            $this->assertStringContainsString('My own work by address', $response->getContent());
            $this->assertStringNotContainsString('not-complete', $response->headers->get('Content-Disposition'));
            $own->delete();
            $byAddress->delete();
        }
    }
}
