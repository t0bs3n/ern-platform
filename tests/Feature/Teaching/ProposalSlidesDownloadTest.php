<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\LectureProposal;
use App\Models\User;
use App\Teaching\SpeakerMaterials;
use App\Teaching\UnitSlides;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-23: the lecture team reads what the speaker stored. All people are invented. */
class ProposalSlidesDownloadTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private LectureProposal $proposal;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->proposal = LectureProposal::factory()->create(['step' => 3, 'perm_slides_share' => true]);
    }

    private function storeFile(LectureProposal $proposal, string $ext = 'pdf', string $content = "%PDF-1.4\ninvented\n"): string
    {
        $path = 'teaching/proposals/'.$proposal->id.'/slides-'.Str::random(40).'.'.$ext;
        Storage::disk('local')->put($path, $content);
        $proposal->forceFill(['slides_path' => $path, 'slides_ext' => $ext, 'slides_uploaded_at' => now()])->save();

        return $path;
    }

    private function address(?LectureProposal $proposal = null): string
    {
        return '/admin/teaching/proposals/'.($proposal ?? $this->proposal)->id.'/slides';
    }

    /** @return array<string, array{Role}> */
    public static function teamRoles(): array
    {
        return ['lecture team' => [Role::LectureTeam], 'admin' => [Role::Admin]];
    }

    /** @return array<string, array{list<Role>}> */
    public static function otherRoles(): array
    {
        return [
            'editor' => [[Role::Editor]], 'reviewer' => [[Role::Reviewer]], 'Database Lead' => [[Role::DatabaseLead]],
            'final editor' => [[Role::FinalEditor]], 'conference team' => [[Role::ConferenceTeam]],
        ];
    }

    #[DataProvider('teamRoles')]
    public function test_team_and_admin_download_with_fixed_headers(Role $role): void
    {
        $this->storeFile($this->proposal, 'pptx', 'PK invented');

        $response = $this->actingAs(User::factory()->withRoles($role)->create())->get($this->address());

        $response->assertOk()->assertDownload('slides-proposal-'.$this->proposal->id.'.pptx');
        $this->assertSame(UnitSlides::contentType('pptx'), $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame(UnitSlides::DOWNLOAD_CSP, $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_404_without_slides_and_for_a_missing_file(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->actingAs($team)->get($this->address())->assertNotFound();

        $path = $this->storeFile($this->proposal);
        Storage::disk('local')->delete($path);
        $this->actingAs($team)->get($this->address())->assertNotFound();
    }

    public function test_404_for_a_path_this_code_did_not_make_and_for_another_proposals_folder(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        Storage::disk('local')->put('secret.pdf', 'x');
        Storage::disk('local')->put('teaching/proposals/'.$this->proposal->id.'/other.pdf', 'x');
        $other = LectureProposal::factory()->create();
        $foreign = $this->storeFile($other);

        foreach (['secret.pdf', '../secret.pdf', 'teaching/proposals/'.$this->proposal->id.'/other.pdf', 'teaching/proposals/'.$this->proposal->id.'/../'.$other->id.'/x.pdf'] as $path) {
            $this->proposal->forceFill(['slides_path' => $path, 'slides_ext' => 'pdf'])->save();
            $this->actingAs($team)->get($this->address())->assertNotFound();
        }
        // A well-formed path that lies in another proposal's folder.
        $this->proposal->forceFill(['slides_path' => $foreign, 'slides_ext' => 'pdf'])->save();
        $this->actingAs($team)->get($this->address())->assertNotFound();
        // A type that does not match the stored name.
        $own = $this->storeFile($this->proposal);
        $this->proposal->forceFill(['slides_ext' => 'odp'])->save();
        $this->actingAs($team)->get($this->address())->assertNotFound();
        $this->assertSame($own, $this->proposal->fresh()->slides_path);
    }

    public function test_guest_is_sent_to_sign_in(): void
    {
        $this->storeFile($this->proposal);
        $this->get($this->address())->assertRedirect('/members/sign-in');
    }

    public function test_plain_member_and_the_speaker_get_403(): void
    {
        $this->storeFile($this->proposal);
        $speaker = User::factory()->create();
        $this->proposal->forceFill(['user_id' => $speaker->id])->save();

        $this->actingAs($speaker)->get($this->address())->assertForbidden();
        $this->actingAs(User::factory()->create())->get($this->address())->assertForbidden();
    }

    /** @param  list<Role>  $roles */
    #[DataProvider('otherRoles')]
    public function test_other_roles_get_403(array $roles): void
    {
        $this->storeFile($this->proposal);

        $this->actingAs(User::factory()->withRoles(...$roles)->create())->get($this->address())->assertForbidden();
    }

    public function test_a_letter_in_the_number_gives_404_and_post_gives_405(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->actingAs($team)->get('/admin/teaching/proposals/1abc/slides')->assertNotFound();
        $this->actingAs($team)->post($this->address())->assertStatus(405);
    }

    public function test_card_shows_texts_states_and_the_virus_line(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 12:00:00', 'UTC'));
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->storeFile($this->proposal);
        $this->proposal->forceFill([
            'mat_reading' => "First book\nSecond book", 'mat_reading_at' => now(), 'mat_activity' => 'Sort cards.', 'mat_activity_at' => now(),
            'materials_changed_at' => now(),
        ])->save();

        $page = $this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id);
        $text = preg_replace('/\s+/', ' ', strip_tags($page->getContent()));
        $page->assertSee('Materials from the speaker')->assertSee('Download to check')->assertSee('Not sent for review yet.')
            ->assertSee('Files are not checked for viruses. Open them only with up-to-date software.')
            ->assertSee(route('admin.teaching.proposals.slides', $this->proposal), false)
            ->assertDontSee('Accept');
        $this->assertStringContainsString('Slides Uploaded 8 December 2026, 13:00 (Oslo time), not yet sent for review', $text);
        $this->assertStringContainsString('First book Second book', $text);
        $this->assertStringContainsString('Sort cards.', $text);
        $this->assertStringContainsString('Two questions to prepare Missing', $text);

        Carbon::setTestNow(Carbon::parse('2026-12-09 09:30:00', 'UTC'));
        $this->proposal->forceFill(['materials_sent_at' => now()])->save();
        $text = preg_replace('/\s+/', ' ', strip_tags($this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id)->getContent()));
        $this->assertStringContainsString('Sent for review 9 December 2026, 10:30 (Oslo time).', $text);
        $this->assertStringContainsString('Reading list Sent for review', $text);
        Carbon::setTestNow();
    }

    public function test_card_is_hidden_before_scheduled_when_nothing_is_stored(): void
    {
        $team = User::factory()->withRoles(Role::LectureTeam)->create();
        $this->proposal->forceFill(['step' => 1])->save();

        $this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id)->assertDontSee('Materials from the speaker');

        $this->proposal->forceFill(['mat_reading' => 'Kept after a step back.'])->save();
        $this->actingAs($team)->get('/admin/teaching/proposals/'.$this->proposal->id)->assertSee('Materials from the speaker')->assertSee('Kept after a step back.');
        $this->assertTrue(SpeakerMaterials::hasAnything($this->proposal->fresh()));
    }
}
