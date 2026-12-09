<?php

namespace Tests\Feature\Console;

use App\Models\Assembly;
use App\Models\MemberMailing;
use App\Models\MemberMailingFailure;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R8-06: ern:delete-old-mailings. Invented members only. */
class DeleteOldMailingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-10 12:00:00');
    }

    /** @param  array<string, mixed>  $attributes */
    private function mailing(string $status, array $attributes = [], string $kind = MemberMailing::KIND_GENERAL): MemberMailing
    {
        $mailing = (new MemberMailing)->fill(['subject' => 'Subject', 'body' => 'Text'])->forceFill($attributes + ['kind' => $kind, 'status' => $status]);
        $mailing->save();

        return $mailing;
    }

    private function runJob(): void
    {
        $this->artisan('ern:delete-old-mailings')->assertSuccessful();
    }

    public function test_general_mailings_go_two_years_after_finished_at_or_created_at(): void
    {
        $oldSent = $this->mailing('sent', ['finished_at' => now()->subYears(2)->subDay(), 'created_at' => now()->subYears(3)]);
        $newSent = $this->mailing('sent', ['finished_at' => now()->subYears(2)->addDay(), 'created_at' => now()->subYears(3)]);
        $oldDraft = $this->mailing('draft', ['created_at' => now()->subYears(2)->subDay()]);
        $newDraft = $this->mailing('draft', ['created_at' => now()->subYears(2)->addDay()]);
        $oldCanceled = $this->mailing('canceled', ['finished_at' => now()->subYears(2)->subDay()]);
        $invitation = $this->mailing('sent', ['finished_at' => now()->subYears(5), 'created_at' => now()->subYears(5)], MemberMailing::KIND_INVITATION);

        $this->runJob();

        $this->assertNull($oldSent->fresh());
        $this->assertNotNull($newSent->fresh());
        $this->assertNull($oldDraft->fresh());
        $this->assertNotNull($newDraft->fresh());
        $this->assertNull($oldCanceled->fresh());
        $this->assertNotNull($invitation->fresh(), 'invitations are left to R8-08');
    }

    public function test_active_mailings_are_never_deleted(): void
    {
        $ids = [];
        foreach ([MemberMailing::WAITING, MemberMailing::SENDING, MemberMailing::PAUSED] as $status) {
            $ids[] = $this->mailing($status, ['created_at' => now()->subYears(4), 'finished_at' => now()->subYears(4), 'started_at' => now()->subYears(4)])->id;
            $failed = User::factory()->create();
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => end($ids), 'user_id' => $failed->id]);
        }

        $this->runJob();

        $this->assertSame(3, MemberMailing::whereIn('id', $ids)->count());
        $this->assertSame(3, MemberMailingFailure::count());
    }

    public function test_failure_rows_go_90_days_after_finished_at(): void
    {
        $old = $this->mailing('sent', ['finished_at' => now()->subDays(91)]);
        $recent = $this->mailing('canceled', ['finished_at' => now()->subDays(89)]);
        $invitation = $this->mailing('sent', ['finished_at' => now()->subDays(200)], MemberMailing::KIND_INVITATION);
        $member = User::factory()->create();
        foreach ([$old, $recent, $invitation] as $mailing) {
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id]);
        }

        $this->runJob();

        $this->assertSame([$recent->id, $invitation->id], MemberMailingFailure::orderBy('mailing_id')->pluck('mailing_id')->all());
        $this->assertNotNull($old->fresh(), 'the mailing itself stays two years');
    }

    public function test_deleting_a_mailing_removes_its_failure_rows(): void
    {
        $old = $this->mailing('sent', ['finished_at' => now()->subYears(3)]);
        MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $old->id, 'user_id' => User::factory()->create()->id]);

        $this->runJob();

        $this->assertSame(0, MemberMailing::count());
        $this->assertSame(0, MemberMailingFailure::count());
    }

    public function test_the_job_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn (Event $e) => str_contains((string) $e->command, 'ern:delete-old-mailings'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }

    /** @return array{Assembly, MemberMailing} An invitation of an assembly that starts at the given time. */
    private function invitation(string $startsAt, string $status = 'sent', ?string $finishedAt = null): array
    {
        $assembly = (new Assembly)->forceFill(['title' => 'Invented assembly', 'format' => 'online', 'timezone' => 'Europe/Berlin', 'starts_at' => $startsAt,
            'video_link' => 'https://video.example.test/room', 'agenda' => 'One', 'status' => Assembly::INVITED]);
        $assembly->save();
        $mailing = $this->mailing($status, ['assembly_id' => $assembly->id, 'finished_at' => $finishedAt], MemberMailing::KIND_INVITATION);
        $assembly->forceFill(['invitation_mailing_id' => $mailing->id])->save();

        return [$assembly, $mailing];
    }

    public function test_invitation_failure_rows_go_90_days_after_the_assembly_date_not_after_sending(): void
    {
        // Sent long ago, but the assembly is still ahead or only 89 days past: the list "Invite in writing" needs the rows.
        [, $ahead] = $this->invitation(now()->addDays(20)->toDateTimeString(), 'sent', now()->subDays(200)->toDateTimeString());
        [, $recent] = $this->invitation(now()->subDays(89)->toDateTimeString(), 'sent', now()->subDays(300)->toDateTimeString());
        [, $old] = $this->invitation(now()->subDays(91)->toDateTimeString(), 'sent', now()->subDays(95)->toDateTimeString());
        $member = User::factory()->create();
        foreach ([$ahead, $recent, $old] as $mailing) {
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => $member->id, 'reason' => 'by_post']);
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => User::factory()->create()->id, 'reason' => 'unusable']);
        }

        $this->runJob();

        $this->assertSame([$ahead->id, $ahead->id, $recent->id, $recent->id], MemberMailingFailure::orderBy('mailing_id')->pluck('mailing_id')->all());
    }

    public function test_an_invitation_that_is_going_out_keeps_its_rows_and_invitation_mailings_are_never_deleted(): void
    {
        [, $active] = $this->invitation(now()->subDays(200)->toDateTimeString(), MemberMailing::SENDING);
        [, $sent] = $this->invitation(now()->subYears(6)->toDateTimeString(), 'sent', now()->subYears(6)->toDateTimeString());
        $sent->forceFill(['created_at' => now()->subYears(6)])->save();
        foreach ([$active, $sent] as $mailing) {
            MemberMailingFailure::query()->insertOrIgnore(['mailing_id' => $mailing->id, 'user_id' => User::factory()->create()->id, 'reason' => 'by_post']);
        }

        $this->runJob();

        $this->assertSame(2, MemberMailing::where('kind', 'invitation')->count());
        $this->assertSame([$active->id], MemberMailingFailure::pluck('mailing_id')->all());
    }
}
