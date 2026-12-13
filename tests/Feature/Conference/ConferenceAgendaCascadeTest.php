<?php

namespace Tests\Feature\Conference;

use App\Enums\Role;
use App\Models\ConferenceAbstract;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-14: agenda rows go with their slot, session or abstract (foreign key cascade, R4-12). Invented data only. */
class ConferenceAgendaCascadeTest extends TestCase
{
    use MakesAgenda;
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpAgenda();
        $this->member = User::factory()->create();
    }

    public function test_rows_go_when_the_slot_is_removed(): void
    {
        $slot = $this->talk('Invented talk');
        $keep = $this->talk('Invented other talk', '2027-11-09 15:00:00', '2027-11-09 15:20:00');
        $this->inAgenda($this->member, $slot, $keep);
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->delete("/admin/conference/exconfag/program/sessions/{$this->session->id}/talks/{$slot->id}")->assertRedirect();

        $this->assertSame(1, $this->agendaCount());
        $this->assertSame($keep->id, (int) DB::table('conference_agenda_items')->value('conference_slot_id'));
    }

    public function test_rows_go_when_the_session_is_deleted(): void
    {
        $this->inAgenda($this->member, $this->talk('Invented talk'), $this->item('Invented keynote (example)'));
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->delete("/admin/conference/exconfag/program/sessions/{$this->session->id}")->assertRedirect();

        $this->assertSame(0, $this->agendaCount());
    }

    public function test_rows_go_when_the_abstract_is_deleted(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);

        ConferenceAbstract::query()->whereKey($slot->conference_abstract_id)->firstOrFail()->delete();

        $this->assertSame(0, DB::table('conference_slots')->count());
        $this->assertSame(0, $this->agendaCount());
    }

    public function test_rows_stay_when_the_program_is_taken_offline_and_show_again_after_publishing(): void
    {
        $slot = $this->talk('Invented talk');
        $this->inAgenda($this->member, $slot);
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $this->actingAs($team)->post('/admin/conference/exconfag/program/offline')->assertRedirect();
        $this->assertSame(1, $this->agendaCount());
        $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertDontSee('Invented talk');
        $this->actingAs($this->member)->get('/members')->assertDontSee('Talks in my agenda');

        $this->actingAs($team)->post('/admin/conference/exconfag/program/publish')->assertRedirect();
        $this->actingAs($this->member)->get($this->programUrl())->assertOk()->assertSee('aria-pressed="true"', false);
    }

    public function test_migration_key_names_are_under_64_characters(): void
    {
        $names = [];
        foreach (Schema::getIndexes('conference_agenda_items') as $index) {
            $names[] = $index['name'];
        }
        foreach (Schema::getForeignKeys('conference_agenda_items') as $key) {
            if (isset($key['name'])) {
                $names[] = $key['name'];
            }
        }
        $this->assertNotEmpty($names);
        foreach ($names as $name) {
            $this->assertLessThanOrEqual(64, strlen($name), $name);
        }
        $this->assertLessThanOrEqual(64, strlen('conference_agenda_items_user_id_conference_slot_id_primary'));
        $this->assertLessThanOrEqual(64, strlen('conference_agenda_items_conference_slot_id_foreign'));
        $this->assertTrue(Schema::hasColumns('conference_agenda_items', ['user_id', 'conference_slot_id', 'created_at']));
    }
}
