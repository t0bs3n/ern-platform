<?php

namespace Tests\Feature;

use App\Models\Assembly;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R8-06: a restore stops every e-mail to all members that was going out (decided by Tobi on 9 December 2026). */
class RestoreMailingsTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
    }

    private function mailing(string $status, int $sent = 0): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'Subject', 'body' => 'Text'])->forceFill([
            'kind' => 'general', 'status' => $status, 'sent_count' => $sent, 'recipients_count' => 50, 'cursor_user_id' => $sent,
            'started_at' => now(), 'pause_reason' => $status === MemberMailing::PAUSED ? 'mail-server' : null, 'paused_at' => $status === MemberMailing::PAUSED ? now() : null,
        ]);
        $mailing->save();

        return $mailing;
    }

    public function test_a_restore_marks_every_waiting_sending_or_paused_mailing_as_canceled(): void
    {
        // A restore deletes what is past its retention time, so the clock stands near the fixed day.
        $this->travelTo(now()->setDateTime(2026, 12, 20, 12, 0));
        $waiting = $this->mailing(MemberMailing::WAITING);
        $sending = $this->mailing(MemberMailing::SENDING, 20);
        $paused = $this->mailing(MemberMailing::PAUSED, 10);
        $sent = $this->mailing(MemberMailing::SENT, 50);
        $draft = $this->mailing(MemberMailing::DRAFT);
        $sent->forceFill(['finished_at' => '2026-12-01 10:00:00'])->save();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('E-mails to all members that were going out and are stopped now: 3.')
            ->assertSuccessful();

        foreach ([$waiting, $sending, $paused] as $mailing) {
            $fresh = $mailing->fresh();
            $this->assertSame(MemberMailing::CANCELED, $fresh->status);
            $this->assertNotNull($fresh->finished_at);
            $this->assertNull($fresh->pause_reason);
            $this->assertNull($fresh->paused_at);
        }
        $this->assertSame(20, $sending->fresh()->sent_count);
        $this->assertSame(MemberMailing::SENT, $sent->fresh()->status);
        $this->assertSame('2026-12-01 10:00:00', $sent->fresh()->finished_at->format('Y-m-d H:i:s'));
        $this->assertSame(MemberMailing::DRAFT, $draft->fresh()->status);
    }

    public function test_a_restore_stops_an_invitation_that_was_going_out_and_the_assembly_page_says_so(): void
    {
        $assembly = (new Assembly)->forceFill(['title' => 'Invented assembly', 'format' => 'online', 'timezone' => 'Europe/Berlin', 'starts_at' => now()->addDays(30),
            'video_link' => 'https://video.example.test/room', 'agenda' => 'One', 'status' => Assembly::INVITED]);
        $assembly->save();
        $invitation = $this->mailing(MemberMailing::SENDING, 20);
        $invitation->forceFill(['kind' => 'invitation', 'assembly_id' => $assembly->id])->save();
        $assembly->forceFill(['invitation_mailing_id' => $invitation->id])->save();
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();

        $this->travel(1)->minutes();
        $this->artisan('ern:restore-backup', ['file' => $file])
            ->expectsOutputToContain('E-mails to all members that were going out and are stopped now: 1.')
            ->assertSuccessful();

        $this->assertSame(MemberMailing::CANCELED, $invitation->fresh()->status);
        $this->assertSame(Assembly::INVITED, $assembly->fresh()->status);
        $this->assertTrue($assembly->fresh()->invitationStopped());
    }

    public function test_a_restore_deletes_old_e_mails_and_lists_of_members_who_could_not_be_reached(): void
    {
        $this->travelTo('2027-05-01 10:00:00');
        $old = $this->mailing(MemberMailing::SENT, 50);
        $old->forceFill(['finished_at' => now()->subDays(89)])->save();
        $open = $this->mailing(MemberMailing::SENDING, 20);
        $member = User::factory()->create();
        foreach ([$old, $open] as $mailing) {
            MemberMailingFailure::query()->insert(['mailing_id' => $mailing->id, 'user_id' => $member->id]);
        }
        $this->artisan('ern:backup-database')->assertSuccessful();
        $file = collect(Storage::disk('backups')->files())->sort()->last();

        $this->travel(5)->days();
        $this->artisan('ern:restore-backup', ['file' => $file])->assertSuccessful();

        // The list of the e-mail that was stopped just now stays, as after any stop.
        $this->assertSame([$open->id], MemberMailingFailure::query()->pluck('mailing_id')->all());
        $this->assertNotNull($old->fresh());
    }
}
