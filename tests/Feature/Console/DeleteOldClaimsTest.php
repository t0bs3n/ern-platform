<?php

namespace Tests\Feature\Console;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R4-35: ern:delete-old-claims deletes refused author claims 90 days after the decision. Invented data only. */
class DeleteOldClaimsTest extends TestCase
{
    use RefreshDatabase;

    private function claim(string $status, ?string $decidedAt, int $position = 0): ConferenceAbstractClaim
    {
        $abstract = ConferenceAbstract::query()->first();
        if ($abstract === null) {
            $abstract = ConferenceAbstract::factory()->make(['authors' => ['A One', 'B Two', 'C Three']]);
            $abstract->conference_id = Conference::factory()->create(['status' => 'past'])->id;
            $abstract->status = 'published';
            $abstract->save();
        }
        $claim = new ConferenceAbstractClaim;
        $claim->forceFill([
            'conference_abstract_id' => $abstract->id, 'user_id' => User::factory()->create()->id, 'author_position' => $position,
            'author_name' => $abstract->authors[$position], 'status' => $status,
            'confirmed_position' => $status === 'confirmed' ? $position : null, 'decided_at' => $decidedAt,
        ])->save();

        return $claim;
    }

    public function test_refused_claims_older_than_90_days_are_deleted_and_others_kept(): void
    {
        $this->travelTo('2026-12-12 12:00:00');
        $old = $this->claim('refused', now()->subDays(91)->toDateTimeString());
        $recent = $this->claim('refused', now()->subDays(89)->toDateTimeString());
        $oldConfirmed = $this->claim('confirmed', now()->subDays(400)->toDateTimeString(), 1);
        $oldOpen = $this->claim('open', null, 2);

        $this->artisan('ern:delete-old-claims')->expectsOutput('Deleted 1 old author claim(s).')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertModelExists($oldConfirmed);
        $this->assertModelExists($oldOpen);
    }

    public function test_the_job_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:delete-old-claims'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
