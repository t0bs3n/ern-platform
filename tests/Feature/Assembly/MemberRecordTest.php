<?php

namespace Tests\Feature\Assembly;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R8-15: the record of an ended assembly on the member's page, and the download of the signed minutes. Invented members only. */
class MemberRecordTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private Assembly $assembly;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->assembly = $this->assembly(Assembly::ENDED, '2027-03-12 18:00', 'Europe/Berlin', [
            'opened_at' => '2027-03-12 17:05:00', 'ended_at' => '2027-03-12 19:40:00', 'chair_name' => 'Chair Example', 'minute_taker_name' => 'Taker Example',
        ]);
        $this->member = User::factory()->ordinary()->create();
    }

    private function page(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->member)->get('/members/assemblies/'.$this->assembly->id);
    }

    private function row(string $name, string $kind = 'ordinary', array $attributes = []): void
    {
        (new AssemblyAttendance)->forceFill($attributes + [
            'assembly_id' => $this->assembly->id, 'user_id' => User::factory()->create()->id, 'name' => $name, 'kind' => $kind, 'checked_in_at' => '2027-03-12 17:02:00',
        ])->save();
    }

    private function confirmed(string $title = 'Budget (invented)', int $position = 1): AssemblyVote
    {
        return $this->vote($this->assembly, AssemblyVote::CONFIRMED, [
            'title' => $title, 'position' => $position, 'yes_count' => 3, 'no_count' => 1, 'abstain_count' => 0, 'present_count' => 4, 'ballots_count' => 4, 'passed' => true,
        ]);
    }

    private function withMinutes(): string
    {
        $path = 'assemblies/'.$this->assembly->id.'/minutes-'.str_repeat('Ab1', 13).'x.pdf';
        Storage::disk('local')->put($path, self::PDF);
        $this->assembly->forceFill(['minutes_path' => $path, 'minutes_uploaded_at' => now()])->save();

        return $path;
    }

    public function test_record_shows_names_counts_and_confirmed_results_only(): void
    {
        $this->row('Zora Example (example)');
        $this->row('Ada Example (example)', 'extraordinary');
        $this->row('Unset Example (example)', 'ordinary', ['kind' => null]);
        $this->confirmed('Confirmed one (invented)');
        $this->vote($this->assembly, AssemblyVote::CANCELED, ['title' => 'Canceled one (invented)', 'position' => 2]);
        $election = $this->vote($this->assembly, AssemblyVote::CONFIRMED, ['kind' => AssemblyVote::ELECTION, 'places' => 1, 'position' => 3, 'title' => 'Chair (invented)', 'present_count' => 3, 'ballots_count' => 3, 'empty_count' => 0]);
        $this->candidate($election, null, 'Elected Example (example)')->forceFill(['votes' => 3, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED, 'accepted_at' => now()])->save();

        $html = $this->page()->assertOk()->assertSee('Record of the assembly')->assertSee('Chair of the assembly: Chair Example')->assertSee('Minute taker: Taker Example')
            ->assertSee('Members present: 3 (1 ordinary, 1 extraordinary, 1 kind not set)')->assertSee('Confirmed one (invented)')->assertSee('Yes: 3, No: 1, Abstain: 0.', false)
            ->assertSee('Elected Example (example): Accepted the election.', false)->assertSee('Votes were cast online and secretly (statutes § 15 (2)).', false)
            ->assertDontSee('Canceled one')->assertDontSee('Made by the platform')->getContent();

        $this->assertLessThan(strpos($html, 'Zora Example'), strpos($html, 'Ada Example'));
        $this->assertStringNotContainsString('id="results"', $html);
    }

    public function test_record_hides_times_and_removed_rows(): void
    {
        $this->row('Present Example (example)', 'ordinary', ['left_at' => '2027-03-12 18:40:00']);
        $this->row('Mistake Example (example)', 'ordinary', ['removed_by' => User::factory()->create()->id, 'left_at' => '2027-03-12 17:05:00']);

        $html = $this->page()->assertSee('Members present: 1 (1 ordinary, 0 extraordinary)')->assertSee('Present Example (example)')->getContent();

        $this->assertStringNotContainsString('Mistake Example', $html);
        $this->assertStringNotContainsString('Removed by an admin', $html);
        $this->assertStringNotContainsString('18:02', $html);
        $this->assertStringNotContainsString('19:40', $html);
        $this->assertStringNotContainsString('added by an admin', $html);
    }

    public function test_record_not_shown_while_invited_or_open(): void
    {
        foreach ([Assembly::INVITED, Assembly::OPEN] as $status) {
            $this->assembly->forceFill(['status' => $status])->save();
            $this->page()->assertOk()->assertDontSee('Record of the assembly')->assertDontSee('The signed minutes follow.');
        }
    }

    public function test_minutes_follow_line_before_upload(): void
    {
        $this->page()->assertSee('The signed minutes follow.')->assertDontSee('Download the signed minutes');
        // A path in the row without a file (a restored backup does not hold the files): the same line.
        $this->assembly->forceFill(['minutes_path' => 'assemblies/'.$this->assembly->id.'/minutes-'.str_repeat('c', 40).'.pdf'])->save();
        $this->page()->assertSee('The signed minutes follow.')->assertDontSee('Download the signed minutes');
    }

    public function test_member_downloads_minutes_as_attachment_no_store_nosniff_sandbox(): void
    {
        $this->withMinutes();

        $this->page()->assertSee('Download the signed minutes')->assertDontSee('The signed minutes follow.');
        $response = $this->actingAs($this->member)->get('/members/assemblies/'.$this->assembly->id.'/minutes.pdf')->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString("sandbox; default-src 'none'", (string) $response->headers->get('Content-Security-Policy'));
        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment', $disposition);
        $this->assertStringContainsString('general-assembly-2027-03-12-minutes.pdf', $disposition);
        $this->assertStringNotContainsString('Invented General Assembly', $disposition);
        $this->assertSame(self::PDF, $response->streamedContent());
    }

    public function test_download_404_before_upload_for_open_assembly_for_missing_file_and_for_forged_path(): void
    {
        $address = '/members/assemblies/'.$this->assembly->id.'/minutes.pdf';
        $this->actingAs($this->member)->get($address)->assertNotFound();

        $path = $this->withMinutes();
        $this->assembly->forceFill(['status' => Assembly::OPEN])->save();
        $this->actingAs($this->member)->get($address)->assertNotFound();

        $this->assembly->forceFill(['status' => Assembly::ENDED])->save();
        Storage::disk('local')->delete($path);
        $this->actingAs($this->member)->get($address)->assertNotFound();

        $other = $this->assembly(Assembly::ENDED);
        $foreign = 'assemblies/'.$other->id.'/minutes-'.str_repeat('d', 40).'.pdf';
        Storage::disk('local')->put($foreign, self::PDF);
        Storage::disk('local')->put('secret.pdf', 'secret');
        foreach ([$foreign, 'secret.pdf', '../secret.pdf', 'assemblies/'.$this->assembly->id.'/../'.$other->id.'/minutes-'.str_repeat('d', 40).'.pdf'] as $forged) {
            $this->assembly->forceFill(['minutes_path' => $forged])->save();
            $this->actingAs($this->member)->get($address)->assertNotFound();
        }
        $this->actingAs($this->member)->get('/members/assemblies/999999/minutes.pdf')->assertNotFound();
    }

    public function test_extraordinary_and_leaving_member_can_download(): void
    {
        $this->withMinutes();
        $address = '/members/assemblies/'.$this->assembly->id.'/minutes.pdf';
        $leaving = User::factory()->ordinary()->create(['membership_end_requested_at' => now()]);

        foreach ([User::factory()->extraordinary()->create(), $leaving, User::factory()->create(), User::factory()->withRoles(Role::Admin)->create(), User::factory()->withRoles(Role::Editor)->create()] as $who) {
            $this->actingAs($who)->get($address)->assertOk();
        }
    }

    public function test_draft_and_canceled_assembly_minutes_download_404_after_gate(): void
    {
        $path = $this->withMinutes();
        foreach ([Assembly::DRAFT, Assembly::CANCELED] as $status) {
            $this->assembly->forceFill(['status' => $status, 'minutes_path' => $path])->save();
            $this->actingAs($this->member)->get('/members/assemblies/'.$this->assembly->id.'/minutes.pdf')->assertNotFound();
            $this->actingAs($this->member)->get('/members/assemblies/'.$this->assembly->id)->assertNotFound();
        }
    }

    public function test_no_assembly_record_on_public_pages_or_feeds(): void
    {
        $this->row('Public Check Example (example)');
        $this->withMinutes();

        foreach (['/', '/about', '/news', '/events', '/database', '/feed/news.xml', '/feed/database.xml', '/events.ics'] as $address) {
            $response = $this->get($address);
            $response->assertOk();
            $content = (string) $response->getContent();
            $this->assertStringNotContainsString('Public Check Example', $content, $address);
            $this->assertStringNotContainsString('minutes.pdf', $content, $address);
        }
        $this->assertStringNotContainsString('Public Check Example', (string) $this->get('/members')->getContent());
        $this->get('/members/assemblies/'.$this->assembly->id)->assertRedirect('/members/sign-in');
    }

    public function test_the_member_page_of_a_record_keeps_working_without_votes_and_attendance(): void
    {
        $this->page()->assertOk()->assertSee('Members present: 0 (0 ordinary, 0 extraordinary)')->assertSee('No vote was confirmed.');
    }

    public function test_record_lists_unopposed_elected_with_acceptance_line(): void
    {
        $elected = $this->vote($this->assembly, AssemblyVote::CONFIRMED, [
            'topic' => 'election', 'places' => 1, 'title' => 'Auditor (example)', 'yes_count' => 3, 'no_count' => 1, 'abstain_count' => 0,
            'present_count' => 4, 'ballots_count' => 4, 'passed' => true,
        ]);
        $this->candidate($elected, null, 'Una Solo (example)')->forceFill(['votes' => 3, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED, 'accepted_at' => now()])->save();
        $failed = $this->vote($this->assembly, AssemblyVote::CONFIRMED, [
            'topic' => 'election', 'places' => 1, 'title' => 'Treasurer (example)', 'position' => 2, 'yes_count' => 1, 'no_count' => 1, 'abstain_count' => 0,
            'present_count' => 2, 'ballots_count' => 2, 'passed' => false,
        ]);
        $this->candidate($failed, null, 'Vera Solo (example)')->forceFill(['votes' => 1, 'rank' => null, 'outcome' => AssemblyCandidate::NOT_ELECTED])->save();

        $this->page()->assertOk()->assertSee('Una Solo (example) is elected.', false)->assertSee('Una Solo (example): Accepted the election.', false)
            ->assertSee('Vera Solo (example) is not elected.', false)->assertDontSee('Vera Solo (example): ');
    }
}
