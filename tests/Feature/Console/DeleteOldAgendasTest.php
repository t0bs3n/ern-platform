<?php

namespace Tests\Feature\Console;

use App\Models\Conference;
use App\Models\ConferenceSlot;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesAgenda;
use Tests\TestCase;

/** R4-14: ern:delete-old-agendas deletes agenda rows 90 days after the conference's last day. Invented data only. */
class DeleteOldAgendasTest extends TestCase
{
    use MakesAgenda;
    use RefreshDatabase;

    /** @return array{0: ConferenceSlot, 1: ConferenceSlot} the slot of the conference that ended on 10 January 2027 and one of a later one */
    private function rows(User $member): array
    {
        $old = $this->makeAgendaConference('exconfold', Conference::PAST, '2027-01-08', '2027-01-10');
        $oldSession = $this->makeSession($old, 'Old session (example)', '2027-01-08 15:00:00', '2027-01-08 16:00:00');
        $oldSlot = $this->talk('Invented old talk', '2027-01-08 15:00:00', '2027-01-08 15:20:00', $this->makeRoom($old), $oldSession, 'published', $old);
        $later = $this->makeAgendaConference('exconflater', Conference::PAST, '2027-03-08', '2027-03-10');
        $laterSession = $this->makeSession($later, 'Later session (example)', '2027-03-08 15:00:00', '2027-03-08 16:00:00');
        $laterSlot = $this->talk('Invented later talk', '2027-03-08 15:00:00', '2027-03-08 15:20:00', $this->makeRoom($later), $laterSession, 'published', $later);
        $this->inAgenda($member, $oldSlot, $laterSlot);

        return [$oldSlot, $laterSlot];
    }

    public function test_rows_are_kept_on_the_90th_day(): void
    {
        $member = User::factory()->create();
        $this->rows($member);

        $this->travelTo('2027-04-10 12:00:00');
        $this->artisan('ern:delete-old-agendas')->expectsOutput('Deleted 0 old agenda row(s).')->assertSuccessful();

        $this->assertSame(2, $this->agendaCount());
    }

    public function test_rows_are_deleted_on_the_91st_day(): void
    {
        $member = User::factory()->create();
        [, $laterSlot] = $this->rows($member);

        $this->travelTo('2027-04-11 12:00:00');
        $this->artisan('ern:delete-old-agendas')->expectsOutput('Deleted 1 old agenda row(s).')->assertSuccessful();

        $this->assertSame(1, $this->agendaCount());
        $this->assertSame($laterSlot->id, (int) DB::table('conference_agenda_items')->value('conference_slot_id'));
    }

    public function test_the_output_holds_a_number_only(): void
    {
        $member = User::factory()->create(['first_name' => 'Quentin', 'last_name' => 'Invented']);
        $this->rows($member);

        $this->travelTo('2027-12-01 12:00:00');
        $this->artisan('ern:delete-old-agendas')
            ->doesntExpectOutputToContain('Quentin')->doesntExpectOutputToContain('Invented old talk')
            ->expectsOutput('Deleted 2 old agenda row(s).')->assertSuccessful();
    }

    public function test_the_job_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:delete-old-agendas'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
