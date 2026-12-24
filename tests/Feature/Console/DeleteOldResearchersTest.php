<?php

namespace Tests\Feature\Console;

use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** R9-08: ern:delete-old-researchers. */
class DeleteOldResearchersTest extends TestCase
{
    use RefreshDatabase;

    private function runJob(): string
    {
        $this->assertSame(0, Artisan::call('ern:delete-old-researchers'));

        return Artisan::output();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00:00');
    }

    public function test_day_89_stays_and_day_90_goes_and_the_output_has_no_name(): void
    {
        Researcher::factory()->create(['name' => 'Alex Example']);
        Researcher::factory()->held()->create();

        $this->travelTo('2027-05-29 10:00:00');
        $this->assertStringContainsString('Deleted 0 researcher(s) without works.', $this->runJob());
        $this->travelTo('2027-05-30 10:00:00');
        $output = $this->runJob();
        $this->assertStringContainsString('Deleted 2 researcher(s) without works.', $output);
        $this->assertStringNotContainsString('Example', $output);
        $this->assertSame(0, Researcher::count());
    }

    public function test_an_objection_is_never_deleted(): void
    {
        $objected = Researcher::factory()->objected()->create();
        // Even when only one of the two marks is left.
        $marked = Researcher::factory()->create();
        Researcher::query()->whereKey($marked->id)->update(['objected_at' => now()]);

        $this->travelTo('2047-03-01 10:00:00');
        $this->runJob();
        $this->assertEqualsCanonicalizing([$objected->id, $marked->id], Researcher::pluck('id')->all());
    }

    public function test_a_person_with_only_hidden_works_stays(): void
    {
        $person = Researcher::factory()->create();
        Publication::factory()->out()->create()->setPeople([$person->id]);

        $this->travelTo('2028-03-01 10:00:00');
        $this->runJob();
        $this->assertSame(1, Researcher::count());
    }

    public function test_losing_the_last_work_starts_the_90_days(): void
    {
        $person = Researcher::factory()->create();
        $work = Publication::factory()->create();
        $work->setPeople([$person->id]);

        $this->travelTo('2028-03-01 10:00:00');
        $work->setPeople([]);
        $this->runJob();
        $this->assertSame(1, Researcher::count());

        $this->travelTo('2028-05-30 10:00:00');
        $this->runJob();
        $this->assertSame(0, Researcher::count());
    }

    public function test_it_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command ?? '', 'ern:delete-old-researchers'));
        $this->assertSame('0 0 * * *', $event?->expression);
    }
}
