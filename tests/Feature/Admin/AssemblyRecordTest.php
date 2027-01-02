<?php

namespace Tests\Feature\Admin;

use App\Admin\LogLines;
use App\Assembly\Attendance;
use App\Assembly\SignedMinutes;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\MemberAdminLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Assembly\MakesAssemblies;
use Tests\TestCase;

/** R8-15: the result sheet, the names for the minutes and the upload of the signed minutes. Invented members only, generated files. */
class AssemblyRecordTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private User $admin;

    /** @var list<string> */
    private array $temp = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
    }

    protected function tearDown(): void
    {
        foreach ($this->temp as $file) {
            @unlink($file);
        }
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function ended(array $attributes = []): Assembly
    {
        return $this->assembly(Assembly::ENDED, '2027-03-12 18:00', 'Europe/Berlin', $attributes + [
            'opened_at' => '2027-03-12 17:05:00', 'ended_at' => '2027-03-12 19:40:00',
        ]);
    }

    private function sheet(Assembly $assembly, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->get('/admin/assembly/'.$assembly->id.'/result-sheet');
    }

    private function row(Assembly $assembly, string $name, ?string $kind = 'ordinary', array $attributes = []): AssemblyAttendance
    {
        $row = (new AssemblyAttendance)->forceFill($attributes + [
            'assembly_id' => $assembly->id, 'user_id' => User::factory()->create()->id, 'name' => $name, 'kind' => $kind,
            'checked_in_at' => '2027-03-12 17:02:00', 'left_at' => null,
        ]);
        $row->save();

        return $row;
    }

    private function confirmedQuestion(Assembly $assembly, string $title = 'Budget (invented)', int $position = 1): AssemblyVote
    {
        return $this->vote($assembly, AssemblyVote::CONFIRMED, [
            'title' => $title, 'position' => $position, 'yes_count' => 7, 'no_count' => 2, 'abstain_count' => 1, 'present_count' => 10, 'ballots_count' => 10, 'passed' => true,
        ]);
    }

    private function pdf(string $name = 'minutes.pdf', ?string $content = null): UploadedFile
    {
        $path = sys_get_temp_dir().'/ern-minutes-'.bin2hex(random_bytes(6)).'.bin';
        file_put_contents($path, $content ?? self::PDF);
        $this->temp[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function upload(Assembly $assembly, UploadedFile $file)
    {
        return $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/minutes', ['minutes' => $file]);
    }

    private function files(): array
    {
        return Storage::disk('local')->allFiles('assemblies');
    }

    public function test_sheet_shows_facts_chair_minute_taker_and_names_present(): void
    {
        $assembly = $this->ended(['chair_name' => 'Chair Example', 'minute_taker_name' => 'Taker Example']);
        $this->row($assembly, 'Zed Example (example)');
        $this->row($assembly, 'Ada Example (example)');

        $html = $this->sheet($assembly)->assertOk()->assertSee('Result sheet')->assertSee('Invented General Assembly')
            ->assertSee('12 March 2027')->assertSee('18:00 (Berlin time)')->assertSee('Invented hall, Example Street 1')
            ->assertSee('Chair of the assembly: Chair Example')->assertSee('Minute taker: Taker Example')
            ->assertSee('Members present: 2 (2 ordinary, 0 extraordinary)')
            ->assertSee('Print it or save it as PDF with your browser\'s print function.', false)
            ->assertSee('Votes were cast online and secretly (statutes § 15 (2)).', false)->getContent();

        // Started 17:05 UTC and ended 19:40 UTC are 18:05 and 20:40 in Berlin.
        $this->assertStringContainsString('18:05', $html);
        $this->assertStringContainsString('20:40', $html);
        $this->assertLessThan(strpos($html, 'Zed Example'), strpos($html, 'Ada Example'));
        $this->sheet($this->ended(['chair_name' => null]))->assertSee('Chair of the assembly: Not entered yet.')->assertSee('Minute taker: Not entered yet.');
    }

    public function test_sheet_counts_present_by_copied_kind_with_kind_not_set_suffix(): void
    {
        $assembly = $this->ended();
        $this->row($assembly, 'A (example)', 'ordinary');
        $this->row($assembly, 'B (example)', 'ordinary');
        $this->row($assembly, 'C (example)', 'extraordinary');
        $this->sheet($assembly)->assertSee('Members present: 3 (2 ordinary, 1 extraordinary)')->assertDontSee('kind not set');
        $this->row($assembly, 'D (example)', null);

        $this->sheet($assembly)->assertSee('Members present: 4 (2 ordinary, 1 extraordinary, 1 kind not set)');
    }

    public function test_sheet_and_attendance_name_who_became_ordinary_by_a_vote_of_this_assembly(): void
    {
        $assembly = $this->ended();
        $row = $this->row($assembly, 'C <b>Example</b>', 'extraordinary');
        $other = $this->row($assembly, 'D (example)', 'extraordinary');
        $vote = $this->vote($assembly, AssemblyVote::CONFIRMED, ['topic' => 'make_ordinary', 'subject_user_id' => $row->user_id, 'passed' => true]);
        $elsewhere = $this->vote($this->ended(), AssemblyVote::CONFIRMED, ['topic' => 'make_ordinary', 'subject_user_id' => $other->user_id, 'passed' => true]);
        $elsewhere->forceFill(['applied_at' => now()])->save();
        $pages = fn () => [$this->sheet($assembly), $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id.'/attendance'), $this->actingAs($this->admin)->get('/members/assemblies/'.$assembly->id)];
        foreach ($pages() as $page) {
            $page->assertOk()->assertDontSee('Became an ordinary member');
        }

        $vote->forceFill(['applied_at' => now()])->save();
        foreach ($pages() as $page) {
            $page->assertOk()->assertSee('Became an ordinary member by a vote of this assembly, and is counted here as extraordinary: C <b>Example</b>.');
        }

        // A member an admin removed is not counted, so there is nothing to explain.
        $row->forceFill(['left_at' => now(), 'removed_by' => $this->admin->id])->save();
        $this->sheet($assembly)->assertDontSee('Became an ordinary member');
    }

    public function test_abstentions_are_explained_only_where_there_are_some(): void
    {
        $assembly = $this->ended();
        $vote = $this->confirmedQuestion($assembly);
        $this->sheet($assembly)->assertSee('Abstentions do not count as votes cast.');
        $vote->forceFill(['abstain_count' => 0])->save();
        $this->sheet($assembly)->assertDontSee('Abstentions do not count as votes cast.');
    }

    public function test_sheet_keeps_name_and_count_after_membership_ended(): void
    {
        $assembly = $this->ended();
        $member = User::factory()->ordinary()->create();
        $row = $this->row($assembly, 'Leaver Example (example)', 'ordinary', ['user_id' => $member->id]);
        $this->row($assembly, 'Stayer Example (example)');

        app(AnonymizeMember::class)($member, now());

        $this->assertNull($row->fresh()->user_id);
        $this->sheet($assembly)->assertSee('Members present: 2 (2 ordinary, 0 extraordinary)')->assertSee('Leaver Example (example)');
    }

    public function test_sheet_shows_left_rows_with_times_and_counts_them(): void
    {
        $assembly = $this->ended();
        $this->row($assembly, 'Early Example (example)', 'ordinary', ['left_at' => '2027-03-12 18:40:00']);
        $this->row($assembly, 'Whole Example (example)');
        $this->row($assembly, 'Added Example (example)', 'ordinary', ['added_by' => $this->admin->id]);

        $html = $this->sheet($assembly)->assertSee('Members present: 3')->getContent();

        $this->assertStringContainsString('18:02 to 19:40', $html);
        $this->assertStringContainsString('18:02 to the end', $html);
        $this->assertStringContainsString('added by an admin', $html);
    }

    public function test_sheet_lists_removed_rows_separately_and_does_not_count_them(): void
    {
        $assembly = $this->ended();
        $this->row($assembly, 'Present Example (example)');
        $this->row($assembly, 'Mistake Example (example)', 'ordinary', ['left_at' => '2027-03-12 17:05:00', 'removed_by' => $this->admin->id]);

        $html = $this->sheet($assembly)->assertSee('Members present: 1 (1 ordinary, 0 extraordinary)')
            ->assertSee('Removed by an admin, not counted:')->assertSee('Mistake Example (example) (18:02 to 18:05)')->getContent();

        [$counted] = explode('Removed by an admin', $html);
        $this->assertStringNotContainsString('Mistake Example', $counted);
    }

    public function test_an_admin_removal_sets_removed_by_a_members_own_leaving_does_not_and_checking_in_again_clears_it(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $one = User::factory()->ordinary()->create();
        $two = User::factory()->ordinary()->create();
        $attendance = app(Attendance::class);
        $attendance->checkIn($assembly, $one, null);
        $attendance->checkIn($assembly, $two, null);

        $attendance->leave($assembly, $one, null);
        $this->assertNull(AssemblyAttendance::where('user_id', $one->id)->value('removed_by'));

        $row = AssemblyAttendance::where('user_id', $two->id)->firstOrFail();
        $attendance->leave($assembly, $row, $this->admin);
        $this->assertSame($this->admin->id, $row->fresh()->removed_by);

        $attendance->checkIn($assembly, $two, $this->admin);
        $this->assertNull($row->fresh()->removed_by);
        $attendance->leave($assembly, $row->fresh(), $this->admin);
        $attendance->checkIn($assembly, $two, null);
        $this->assertNull($row->fresh()->removed_by);
    }

    public function test_member_removed_then_checked_in_again_is_counted(): void
    {
        $assembly = $this->assembly(Assembly::OPEN, attributes: ['opened_at' => now()]);
        $member = User::factory()->ordinary()->create();
        $attendance = app(Attendance::class);
        $attendance->checkIn($assembly, $member, null);
        $attendance->leave($assembly, AssemblyAttendance::firstOrFail(), $this->admin);
        $this->sheet($assembly)->assertSee('Members present: 0');

        $attendance->checkIn($assembly, $member, null);

        $this->sheet($assembly)->assertSee('Members present: 1 (1 ordinary, 0 extraordinary)')->assertDontSee('Removed by an admin');
    }

    public function test_sheet_shows_only_confirmed_votes_with_exact_counts_and_outcome(): void
    {
        $assembly = $this->ended();
        $this->confirmedQuestion($assembly, 'Confirmed one (invented)', 1);
        $this->vote($assembly, AssemblyVote::CANCELED, ['title' => 'Canceled one (invented)', 'position' => 2]);
        $this->vote($assembly, AssemblyVote::DRAFT, ['title' => 'Draft one (invented)', 'position' => 3]);
        $this->vote($assembly, AssemblyVote::CLOSED, ['title' => 'Closed one (invented)', 'position' => 4, 'yes_count' => 1, 'no_count' => 0, 'abstain_count' => 0, 'present_count' => 1, 'ballots_count' => 1, 'passed' => true]);

        $html = $this->sheet($assembly)->assertSee('Confirmed one (invented)')->assertSee('Yes: 7, No: 2, Abstain: 1.', false)->assertSee('Passed.')
            ->assertSee('Ordinary members present and entitled: 10.', false)
            ->assertSee('Recorded who has voted, then deleted it when the result was confirmed.', false)
            ->assertDontSee('Canceled one')->assertDontSee('Draft one')->assertDontSee('Closed one')->assertDontSee('Not confirmed yet.')->getContent();

        $this->assertSame(1, substr_count($html, 'data-result='));
    }

    public function test_sheet_shows_elected_with_acceptance_or_acceptance_not_recorded(): void
    {
        $assembly = $this->ended();
        $vote = $this->vote($assembly, AssemblyVote::CONFIRMED, ['kind' => AssemblyVote::ELECTION, 'places' => 2, 'title' => 'Board (invented)', 'present_count' => 5, 'ballots_count' => 5, 'empty_count' => 0]);
        $yes = $this->candidate($vote, null, 'Accepting Example (example)', 1);
        $no = $this->candidate($vote, null, 'Silent Example (example)', 2);
        $out = $this->candidate($vote, null, 'Beaten Example (example)', 3);
        $yes->forceFill(['votes' => 5, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED, 'accepted_at' => now()])->save();
        $no->forceFill(['votes' => 4, 'rank' => 2, 'outcome' => AssemblyCandidate::ELECTED])->save();
        $out->forceFill(['votes' => 1, 'rank' => 3, 'outcome' => AssemblyCandidate::NOT_ELECTED])->save();

        $this->sheet($assembly)->assertSee('Accepting Example (example): Accepted the election.', false)
            ->assertSee('Silent Example (example): Acceptance not recorded.', false)
            ->assertDontSee('Beaten Example (example): Accept', false);
    }

    public function test_sheet_hybrid_place_line_and_never_the_video_link(): void
    {
        $hybrid = $this->ended(['format' => Assembly::HYBRID, 'video_link' => 'https://video.example.test/secret-room']);
        $this->sheet($hybrid)->assertSee('Invented hall, Example Street 1, and online')->assertDontSee('secret-room');
        $online = $this->ended(['format' => Assembly::ONLINE, 'place' => null, 'video_link' => 'https://video.example.test/secret-room']);
        $this->sheet($online)->assertSee('<dd>Online</dd>', false)->assertDontSee('secret-room');
    }

    public function test_sheet_while_open_says_not_final_and_counts_unconfirmed(): void
    {
        $assembly = $this->assembly(Assembly::OPEN, attributes: ['opened_at' => now()]);
        $this->sheet($assembly)->assertOk()->assertSee('The assembly is in session. This sheet is not final.')->assertDontSee('not confirmed yet');
        $this->vote($assembly, AssemblyVote::CLOSED, ['title' => 'Waiting (invented)', 'yes_count' => 1, 'no_count' => 0, 'abstain_count' => 0, 'present_count' => 1, 'ballots_count' => 1, 'passed' => true]);
        $this->vote($assembly, AssemblyVote::OPEN, ['title' => 'Running (invented)', 'position' => 2]);

        $this->sheet($assembly)->assertSee('2 votes are not confirmed yet and are not on this sheet.')->assertDontSee('Waiting (invented)')->assertDontSee('Running (invented)');
        $ended = $this->ended();
        $this->sheet($ended)->assertDontSee('This sheet is not final.');
    }

    public function test_sheet_refused_for_draft_invited_canceled(): void
    {
        foreach ([Assembly::DRAFT, Assembly::INVITED, Assembly::CANCELED] as $status) {
            $assembly = $this->assembly($status);
            $this->sheet($assembly)->assertRedirect('/admin/assembly/'.$assembly->id)->assertSessionHasErrors(['assembly' => 'The result sheet exists once the assembly has started.']);
        }
    }

    public function test_sheet_escapes_names_wording_chair(): void
    {
        $assembly = $this->ended(['chair_name' => '<b>Chair</b>', 'minute_taker_name' => '<i>Taker</i>']);
        $this->row($assembly, '<script>alert(1)</script> (example)');
        $this->confirmedQuestion($assembly, '<u>Wording</u> (invented)');

        $html = $this->sheet($assembly)->assertOk()->getContent();

        foreach (['<b>Chair</b>', '<i>Taker</i>', '<script>alert(1)', '<u>Wording</u>'] as $raw) {
            $this->assertStringNotContainsString($raw, $html);
        }
        $this->assertStringContainsString('&lt;b&gt;Chair&lt;/b&gt;', $html);
    }

    public function test_sheet_reads_no_voter_or_ballot_table(): void
    {
        $assembly = $this->ended();
        $this->row($assembly, 'Present Example (example)');
        $this->confirmedQuestion($assembly);
        DB::enableQueryLog();

        $this->sheet($assembly)->assertOk();

        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        $this->assertStringNotContainsString('assembly_voters', $sql);
        $this->assertStringNotContainsString('assembly_ballots', $sql);
        $this->assertStringNotContainsString('assembly_vote_exclusions', $sql);
        $this->assertStringContainsString('assembly_attendance', $sql);
    }

    public function test_sheet_prints_no_vote_time_and_no_address(): void
    {
        $assembly = $this->ended();
        $this->vote($assembly, AssemblyVote::CONFIRMED, ['title' => 'Timed (invented)', 'opened_at' => '2027-03-12 17:31:00', 'closed_at' => '2027-03-12 17:44:00', 'confirmed_at' => '2027-03-12 17:50:00', 'yes_count' => 1, 'no_count' => 0, 'abstain_count' => 0, 'present_count' => 1, 'ballots_count' => 1, 'passed' => true]);

        $html = $this->sheet($assembly)->assertSee('Timed (invented)')->getContent();

        foreach (['18:31', '18:44', '18:50'] as $time) {
            $this->assertStringNotContainsString($time, $html);
        }
        $this->assertStringNotContainsString($this->admin->email, $html);
    }

    public function test_print_rule_hides_frame(): void
    {
        $css = (string) file_get_contents(public_path('css/ern.css'));
        $this->assertSame(1, preg_match('/@media print \{(.*?)\n\}/s', $css, $m));
        foreach (['.site-header', '.site-footer', '.x-tabs', '.x-noprint', '.x-skip'] as $selector) {
            $this->assertStringContainsString($selector, $m[1]);
        }
        $html = $this->sheet($this->ended())->getContent();
        $this->assertStringContainsString('<nav class="x-tabs x-many x-noprint"', $html);
        $this->assertMatchesRegularExpression('/<div class="x-row x-between x-noprint">\s*<div>\s*<h1/', $html);
    }

    public function test_admin_saves_chair_and_minute_taker(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $before = MemberAdminLog::count();

        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id.'/record-names', ['chair_name' => '  Chair Example  ', 'minute_taker_name' => 'Taker Example'])
            ->assertRedirect('/admin/assembly/'.$assembly->id)->assertSessionHas('status', 'Names saved.');

        $fresh = $assembly->fresh();
        $this->assertSame('Chair Example', $fresh->chair_name);
        $this->assertSame('Taker Example', $fresh->minute_taker_name);
        $this->assertSame($before, MemberAdminLog::count(), 'typed names are not logged');
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertSee('For the minutes')->assertSee('value="Chair Example"', false);
    }

    public function test_names_validation_one_line_max_150_plain_text(): void
    {
        $assembly = $this->ended(['chair_name' => 'Keep Example']);
        $put = fn (array $data) => $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id.'/record-names', $data);

        $put(['chair_name' => str_repeat('a', 151)])->assertSessionHasErrors('chair_name');
        $put(['minute_taker_name' => "two\nlines"])->assertSessionHasErrors('minute_taker_name');
        $put(['chair_name' => "bad \xB1 bytes"])->assertStatus(400);
        $put(['chair_name' => ['list']])->assertSessionHasErrors('chair_name');
        $put(['chair_name' => str_repeat('a', 150)])->assertSessionHasNoErrors();
        $this->assertSame(150, mb_strlen($assembly->fresh()->chair_name));
    }

    public function test_empty_names_saved_as_null(): void
    {
        $assembly = $this->ended(['chair_name' => 'Old Example', 'minute_taker_name' => 'Old Taker']);

        $this->actingAs($this->admin)->put('/admin/assembly/'.$assembly->id.'/record-names', ['chair_name' => '   ', 'minute_taker_name' => ''])->assertSessionHasNoErrors();

        $this->assertNull($assembly->fresh()->chair_name);
        $this->assertNull($assembly->fresh()->minute_taker_name);
    }

    public function test_names_refused_for_draft_and_canceled(): void
    {
        $draft = $this->assembly(Assembly::DRAFT);
        $canceled = $this->assembly(Assembly::CANCELED);

        $this->actingAs($this->admin)->put('/admin/assembly/'.$draft->id.'/record-names', ['chair_name' => 'X Example'])
            ->assertSessionHasErrors(['assembly' => 'The names can be saved once the invitation has gone out.']);
        $this->actingAs($this->admin)->put('/admin/assembly/'.$canceled->id.'/record-names', ['chair_name' => 'X Example'])
            ->assertSessionHasErrors(['assembly' => 'This assembly was canceled. It can no longer be changed.']);
        $this->assertNull($draft->fresh()->chair_name);
        $this->assertNull($canceled->fresh()->chair_name);
    }

    public function test_pdf_uploads_to_random_private_path_and_logs_ids_only(): void
    {
        $assembly = $this->ended();

        $this->upload($assembly, $this->pdf('Signed Minutes Secret Name.pdf'))->assertRedirect('/admin/assembly/'.$assembly->id.'#minutes')
            ->assertSessionHas('status', 'Signed minutes uploaded.');

        $fresh = $assembly->fresh();
        $this->assertMatchesRegularExpression('#\Aassemblies/'.$assembly->id.'/minutes-[A-Za-z0-9]{40}\.pdf\z#', $fresh->minutes_path);
        $this->assertNotNull($fresh->minutes_uploaded_at);
        $this->assertSame(self::PDF, Storage::disk('local')->get($fresh->minutes_path));
        $this->assertSame([$fresh->minutes_path], $this->files());
        $log = MemberAdminLog::where('action', MemberAdminLog::MINUTES_UPLOADED)->sole();
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertSame('assembly:'.$assembly->id, $log->detail);
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertSee('Uploaded on')->assertSee('Replace the signed minutes')->assertSee('Download the signed minutes');
    }

    public function test_renamed_image_with_pdf_extension_is_refused(): void
    {
        $assembly = $this->ended();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        $this->upload($assembly, $this->pdf('minutes.pdf', $png))->assertSessionHasErrors(['minutes' => 'Choose a PDF file.']);

        $this->assertNull($assembly->fresh()->minutes_path);
        $this->assertSame([], $this->files());
    }

    public function test_text_file_is_refused(): void
    {
        $assembly = $this->ended();

        $this->upload($assembly, $this->pdf('minutes.pdf', "just some words\n"))->assertSessionHasErrors(['minutes' => 'Choose a PDF file.']);
        $this->upload($assembly, $this->pdf('minutes.txt'))->assertSessionHasErrors(['minutes' => 'Choose a PDF file.']);

        $this->assertNull($assembly->fresh()->minutes_path);
        $this->assertSame([], $this->files());
        $this->assertSame(0, MemberAdminLog::where('action', MemberAdminLog::MINUTES_UPLOADED)->count());
    }

    public function test_file_over_10_mb_is_refused(): void
    {
        $assembly = $this->ended();

        $this->upload($assembly, $this->pdf('minutes.pdf', self::PDF.str_repeat('0', 10 * 1024 * 1024)))->assertSessionHasErrors(['minutes' => 'The file is too large. At most 10 MB.']);

        $this->assertNull($assembly->fresh()->minutes_path);
        $this->assertSame([], $this->files());
    }

    public function test_missing_file_is_refused(): void
    {
        $assembly = $this->ended();

        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/minutes', [])->assertSessionHasErrors(['minutes' => 'Choose a PDF file.']);
        $this->actingAs($this->admin)->post('/admin/assembly/'.$assembly->id.'/minutes', ['minutes' => 'not a file'])->assertSessionHasErrors('minutes');
    }

    public function test_upload_refused_before_end_and_new_file_removed(): void
    {
        foreach ([Assembly::DRAFT, Assembly::INVITED, Assembly::OPEN, Assembly::CANCELED] as $status) {
            $assembly = $this->assembly($status);
            $this->upload($assembly, $this->pdf())->assertSessionHasErrors(['minutes' => 'The signed minutes can be uploaded after the assembly has ended.']);
            $this->assertNull($assembly->fresh()->minutes_path);
        }
        $this->assertSame([], $this->files());
    }

    public function test_replacing_deletes_old_file_after_commit(): void
    {
        $assembly = $this->ended();
        $this->upload($assembly, $this->pdf())->assertSessionHas('status', 'Signed minutes uploaded.');
        $old = $assembly->fresh()->minutes_path;

        $this->upload($assembly, $this->pdf('other.pdf', self::PDF.'%second'))->assertSessionHas('status', 'Signed minutes replaced.');

        $new = $assembly->fresh()->minutes_path;
        $this->assertNotSame($old, $new);
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($new);
        $this->assertSame([$new], $this->files());
        $this->assertSame(2, MemberAdminLog::where('action', MemberAdminLog::MINUTES_UPLOADED)->count());
    }

    public function test_a_stored_path_that_is_not_this_assemblys_is_never_deleted(): void
    {
        $assembly = $this->ended();
        $other = $this->ended();
        $foreign = 'assemblies/'.$other->id.'/minutes-'.str_repeat('a', 40).'.pdf';
        Storage::disk('local')->put($foreign, self::PDF);
        Storage::disk('local')->put('keep.pdf', self::PDF);
        $assembly->forceFill(['minutes_path' => $foreign])->save();

        $this->upload($assembly, $this->pdf())->assertSessionHasNoErrors();
        $assembly->forceFill(['minutes_path' => '../keep.pdf'])->save();
        $this->upload($assembly, $this->pdf())->assertSessionHasNoErrors();

        Storage::disk('local')->assertExists($foreign);
        Storage::disk('local')->assertExists('keep.pdf');
        $this->assertFalse(SignedMinutes::belongsTo($foreign, $assembly->id));
    }

    public function test_original_file_name_is_not_stored_or_logged(): void
    {
        $assembly = $this->ended();

        $response = $this->upload($assembly, $this->pdf('Original-Secret-Name.pdf'));

        $this->assertStringNotContainsString('Original-Secret-Name', json_encode([Assembly::all()->toArray(), MemberAdminLog::all()->toArray(), $this->files()]));
        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertDontSee('Original-Secret-Name');
        $response->assertSessionMissing('Original-Secret-Name');
    }

    public function test_log_line_text_in_logs_list(): void
    {
        $assembly = $this->ended();
        $this->upload($assembly, $this->pdf());

        $this->assertSame('Uploaded the signed minutes of a General Assembly', LogLines::describe('members', MemberAdminLog::where('action', 'minutes_uploaded')->sole()));
    }

    public function test_a_missing_file_is_said_on_the_assembly_page(): void
    {
        $assembly = $this->ended();
        $assembly->forceFill(['minutes_path' => 'assemblies/'.$assembly->id.'/minutes-'.str_repeat('b', 40).'.pdf', 'minutes_uploaded_at' => now()])->save();

        $this->actingAs($this->admin)->get('/admin/assembly/'.$assembly->id)->assertSee('The file is missing. Upload the signed minutes again.');
    }

    public function test_no_record_address_is_public(): void
    {
        $assembly = $this->ended(['chair_name' => 'Chair Public Check']);
        foreach (['/', '/about', '/news', '/events', '/feed/news.xml', '/feed/database.xml', '/events.ics'] as $address) {
            $response = $this->get($address);
            $response->assertOk();
            $this->assertStringNotContainsString('Chair Public Check', (string) $response->getContent(), $address);
        }
    }

    public function test_sheet_lists_unopposed_elected_with_acceptance_line(): void
    {
        $assembly = $this->assembly(Assembly::ENDED);
        $vote = $this->vote($assembly, AssemblyVote::CONFIRMED, [
            'topic' => 'election', 'places' => 1, 'title' => 'Auditor (example)', 'yes_count' => 3, 'no_count' => 0, 'abstain_count' => 0,
            'present_count' => 3, 'ballots_count' => 3, 'passed' => true,
        ]);
        $this->candidate($vote, null, 'Una Solo (example)')->forceFill(['votes' => 3, 'rank' => 1, 'outcome' => AssemblyCandidate::ELECTED])->save();

        $this->sheet($assembly)->assertOk()
            ->assertSee('Una Solo (example) is elected.', false)->assertSee('Una Solo (example): Acceptance not recorded.', false);
    }
}
