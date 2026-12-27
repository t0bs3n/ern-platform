<?php

namespace Tests\Feature\Teaching;

use App\Enums\Role;
use App\Models\Publication;
use App\Models\TeachingLog;
use App\Models\TeachingUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R3-05: an admin deletes a teaching unit. */
class TeachingUnitDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $team;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->withRoles(Role::Admin)->create();
        $this->team = User::factory()->withRoles(Role::LectureTeam)->create();
    }

    private function fresh(User $user)
    {
        return $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($user);
    }

    public function test_an_admin_deletes_a_unit_with_its_readings_and_files_after_the_password_check(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['transcript' => '0:01 A line of invented words', 'speaker_line' => 'Invented Person, Example University (example)']);
        $other = TeachingUnit::factory()->ready()->create();
        $publication = Publication::factory()->create();
        $unit->publications()->sync([$publication->id => ['position' => 1]]);
        $other->publications()->sync([$publication->id => ['position' => 1]]);
        $folder = 'teaching/units/'.$unit->id;
        Storage::disk('local')->put($folder.'/slides-'.str_repeat('a', 40).'.pdf', 'one');
        Storage::disk('local')->put($folder.'/slides-'.str_repeat('b', 40).'.pdf', 'two');
        $unit->forceFill(['slides_path' => $folder.'/slides-'.str_repeat('a', 40).'.pdf', 'slides_ext' => 'pdf',
            'draft' => ['slides_path' => $folder.'/slides-'.str_repeat('b', 40).'.pdf', 'slides_ext' => 'pdf']])->save();
        Storage::disk('local')->put('teaching/units/'.$other->id.'/slides-'.str_repeat('c', 40).'.pdf', 'other');

        $this->fresh($this->admin)->delete('/admin/teaching/units/'.$unit->id)
            ->assertRedirect('/admin/teaching/library')
            ->assertSessionHas('status', 'The teaching unit is deleted.');

        $this->assertNull(TeachingUnit::find($unit->id));
        $this->assertSame(0, DB::table('teaching_unit_publication')->where('teaching_unit_id', $unit->id)->count());
        $this->assertSame(1, DB::table('teaching_unit_publication')->where('teaching_unit_id', $other->id)->count());
        $this->assertNotNull(Publication::find($publication->id));
        $this->assertSame([], Storage::disk('local')->allFiles($folder));
        Storage::disk('local')->assertMissing($folder);
        Storage::disk('local')->assertExists('teaching/units/'.$other->id.'/slides-'.str_repeat('c', 40).'.pdf');
        $this->assertNotNull(TeachingUnit::find($other->id));
    }

    public function test_the_log_line_holds_the_id_only(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['title' => 'An invented lecture Zebra']);

        $this->fresh($this->admin)->delete('/admin/teaching/units/'.$unit->id);

        $log = TeachingLog::sole();
        $this->assertSame('unit_deleted', $log->action);
        $this->assertSame($unit->id, $log->teaching_unit_id);
        $this->assertSame($this->admin->id, $log->actor_id);
        $this->assertNull($log->detail);
        $this->assertNull($log->lecture_proposal_id);
        $this->assertStringNotContainsString('Zebra', json_encode(DB::table('teaching_log')->get()));
    }

    public function test_the_delete_page_says_what_goes_and_escapes_the_title(): void
    {
        $unit = TeachingUnit::factory()->create(['title' => 'An <b>invented</b> lecture']);

        $this->fresh($this->admin)->get('/admin/teaching/units/'.$unit->id.'/delete')
            ->assertOk()
            ->assertSee('Delete this teaching unit?')
            ->assertSee('Its page, its package and its slides are deleted. Lectures of the series that point to it lose the link. This cannot be undone.')
            ->assertSee('An &lt;b&gt;invented&lt;/b&gt; lecture', false)
            ->assertDontSee('<b>invented</b>', false)
            ->assertSee('Cancel')
            ->assertSee('Delete this teaching unit');
    }

    public function test_the_delete_page_asks_for_the_password_when_the_check_is_older_than_15_minutes(): void
    {
        $unit = TeachingUnit::factory()->ready()->create();
        $old = fn () => $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($this->admin);

        $old()->get('/admin/teaching/units/'.$unit->id.'/delete')->assertRedirect('/members/confirm-password');
        $old()->delete('/admin/teaching/units/'.$unit->id)->assertRedirect('/members/confirm-password');
        $this->actingAs($this->admin)->delete('/admin/teaching/units/'.$unit->id)->assertRedirect('/members/confirm-password');

        $this->assertNotNull(TeachingUnit::find($unit->id));
        $this->assertSame(0, TeachingLog::count());

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->unix()])->actingAs($this->admin)
            ->get('/admin/teaching/units/'.$unit->id.'/delete')->assertOk();
    }

    public function test_the_lecture_team_is_refused_the_delete_page_and_the_deletion_with_403(): void
    {
        $unit = TeachingUnit::factory()->ready()->create();
        Storage::disk('local')->put('teaching/units/'.$unit->id.'/slides-'.str_repeat('a', 40).'.pdf', 'one');

        // The gate comes before the password check: even with a fresh check the lecture team gets 403, and without one too.
        $this->fresh($this->team)->get('/admin/teaching/units/'.$unit->id.'/delete')->assertForbidden();
        $this->fresh($this->team)->delete('/admin/teaching/units/'.$unit->id)->assertForbidden();
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id.'/delete')->assertForbidden();
        $this->actingAs($this->team)->delete('/admin/teaching/units/'.$unit->id)->assertForbidden();

        $this->assertNotNull(TeachingUnit::find($unit->id));
        Storage::disk('local')->assertExists('teaching/units/'.$unit->id.'/slides-'.str_repeat('a', 40).'.pdf');
        $this->assertSame(0, TeachingLog::count());
    }

    public function test_the_editor_shows_the_delete_link_to_admins_only(): void
    {
        $unit = TeachingUnit::factory()->create();

        $this->actingAs($this->admin)->get('/admin/teaching/units/'.$unit->id)->assertSee('Delete this teaching unit')->assertSee('/admin/teaching/units/'.$unit->id.'/delete');
        $this->actingAs($this->team)->get('/admin/teaching/units/'.$unit->id)->assertDontSee('Delete this teaching unit')->assertDontSee('/delete');
    }

    public function test_a_withheld_row_may_be_deleted(): void
    {
        $id = DB::table('teaching_units')->insertGetId([
            'slug' => 'raw-withheld', 'title' => 'Equality Work in Esports', 'speaker_line' => 'X (example)', 'topic' => 'T', 'level' => 'Master',
            'prerequisites' => 'None', 'status' => 'ready', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->fresh($this->admin)->delete('/admin/teaching/units/'.$id)->assertRedirect('/admin/teaching/library');

        $this->assertNull(DB::table('teaching_units')->where('id', $id)->first());
        $this->assertSame('unit_deleted', TeachingLog::sole()->action);
    }

    public function test_an_unknown_unit_answers_404(): void
    {
        $this->fresh($this->admin)->get('/admin/teaching/units/999999/delete')->assertNotFound();
        $this->fresh($this->admin)->delete('/admin/teaching/units/999999')->assertNotFound();
        $this->fresh($this->admin)->get('/admin/teaching/units/abc/delete')->assertNotFound();
    }

    public function test_a_deleted_unit_is_gone_from_the_public_library(): void
    {
        $unit = TeachingUnit::factory()->ready()->create(['title' => 'An invented lecture on Zebras']);
        $this->get('/teaching')->assertSee('An invented lecture on Zebras');

        $this->fresh($this->admin)->delete('/admin/teaching/units/'.$unit->id);

        $this->get('/teaching')->assertDontSee('An invented lecture on Zebras');
    }

    /** R1-92: after a restore the folder can hold later slides. The safety copy still names them, so they stay for the nightly job. */
    public function test_slides_that_the_unit_does_not_name_stay(): void
    {
        $other = TeachingUnit::factory()->ready()->create();
        $others = 'teaching/units/'.$other->id.'/slides-'.str_repeat('c', 40).'.pdf';
        $unit = TeachingUnit::factory()->ready()->create(['slides_path' => $others, 'slides_ext' => 'pdf', 'draft' => null]);
        $later = 'teaching/units/'.$unit->id.'/slides-'.str_repeat('b', 40).'.pdf';
        Storage::disk('local')->put($others, 'other');
        Storage::disk('local')->put($later, 'later slides');

        $this->fresh($this->admin)->delete('/admin/teaching/units/'.$unit->id)->assertRedirect('/admin/teaching/library');

        $this->assertNull(TeachingUnit::find($unit->id));
        Storage::disk('local')->assertExists([$others, $later]);
    }
}
