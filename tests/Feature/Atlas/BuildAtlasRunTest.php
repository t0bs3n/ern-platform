<?php

namespace Tests\Feature\Atlas;

use App\Atlas\AtlasBuilder;
use App\Atlas\AtlasFiles;
use App\Atlas\BuildCheck;
use App\Atlas\BuildStatus;
use App\Atlas\Objection;
use App\Backup\UnfinishedRestore;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\SystemValue;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-15: how a run ends, also when something goes wrong. */
class BuildAtlasRunTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 04:30:00');
    }

    protected function tearDown(): void
    {
        app()->maintenanceMode()->deactivate();
        parent::tearDown();
    }

    private function value(string $key): ?string
    {
        return SystemValue::query()->find($key)?->value;
    }

    private function breakTheRun(string $message = 'Alex Example'): void
    {
        DB::listen(function ($query) use ($message): void {
            if (str_contains($query->sql, 'work_topics')) {
                throw new RuntimeException($message);
            }
        });
    }

    public function test_a_failed_run_keeps_the_old_files_and_says_no_name(): void
    {
        $person = $this->person('Alex Example');
        $build = $this->built();
        $log = Log::spy();
        $this->breakTheRun('Alex Example');
        [$code, $output] = $this->buildInTheDay();

        $this->assertSame(1, $code);
        $this->assertSame("The files of the atlas could not be made: other. The last ones stay, if there are any.\n", $output);
        $log->shouldHaveReceived('error')->once()->with('The files of the atlas could not be made: other (RuntimeException).');
        $this->assertSame($build, BuildStatus::current());
        $this->assertSame([$build], AtlasFiles::folders());
        $this->assertSame('other', $this->value(BuildStatus::LAST_ERROR));
        $this->assertNotNull(BuildStatus::failingSince());

        // After an objection there are none, also when the next run fails.
        Objection::store($person);
        $this->assertSame(1, $this->build(quick: true)[0]);
        $this->assertNull(BuildStatus::current());
        $this->assertSame([], AtlasFiles::folders());
    }

    public function test_the_time_of_the_first_failure_stays_until_a_run_works(): void
    {
        $this->app->bind(AtlasBuilder::class, fn () => new AtlasBuilder(seconds: 0));
        $this->publication();
        $this->assertSame(1, $this->build()[0]);
        $this->assertSame('time', $this->value(BuildStatus::LAST_ERROR));
        $this->travel(1)->hours();
        $this->build();
        $this->assertSame('2026-12-24 04:30', BuildStatus::failingSince()->format('Y-m-d H:i'));
        $this->assertSame([], AtlasFiles::folders());

        $this->app->offsetUnset(AtlasBuilder::class);
        $this->built();
        $this->assertNull(BuildStatus::failingSince());
        $this->assertNull($this->value(BuildStatus::LAST_ERROR));
    }

    public function test_a_failed_quick_run_waits_fifteen_minutes(): void
    {
        $this->app->bind(AtlasBuilder::class, fn () => new AtlasBuilder(seconds: 0));
        $this->publication();
        $this->assertSame(1, $this->build(quick: true)[0]);
        $this->travel(1)->minutes();
        $this->assertSame([0, ''], $this->build(quick: true));
        $this->travel(14)->minutes();
        $this->assertSame(1, $this->build(quick: true)[0]);
    }

    public function test_a_folder_that_cannot_be_written_is_a_full_disk(): void
    {
        $this->publication();
        $this->expectExceptionMessage('disk');
        AtlasFiles::write('1-'.str_repeat('a', 24), 'meta.json', '{}');
    }

    public function test_a_second_run_stands_aside(): void
    {
        $this->publication();
        $result = AtlasFiles::locked(fn () => $this->build(quick: true));
        $this->assertSame([0, ''], $result);
        $this->assertNull(BuildStatus::current());
        $this->built();
    }

    public function test_no_run_while_the_site_is_closed(): void
    {
        $this->publication();
        app(UnfinishedRestore::class)->begin('db-2026-12-24-030000.sql.gz');
        $this->assertStringContainsString('The site is closed.', $this->build()[1]);
        app(UnfinishedRestore::class)->finish();

        app()->maintenanceMode()->activate([]);
        $this->assertStringContainsString('The site is closed.', $this->build()[1]);
        $this->assertNull(BuildStatus::current());
    }

    public function test_the_site_closes_during_a_run(): void
    {
        $this->publication();
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'work_topics')) {
                app()->maintenanceMode()->activate([]);
            }
        });
        $this->build();
        $this->assertNull(BuildStatus::current());
        $this->assertSame([], AtlasFiles::folders());
    }

    public function test_the_build_before_stays_for_fifteen_minutes(): void
    {
        $first = $this->built();
        $this->travel(1)->hours();
        $second = $this->built();
        $this->assertTrue(BuildStatus::isOpen($first) && BuildStatus::isOpen($second));
        $this->travel(14)->minutes();
        $this->build(quick: true);
        $this->assertTrue(AtlasFiles::exists($first));

        $this->travel(1)->minutes();
        $this->assertFalse(BuildStatus::isOpen($first));
        $this->build(quick: true);
        $this->assertSame([$second], AtlasFiles::folders());
    }

    public function test_leftover_folders_go_and_other_things_stay(): void
    {
        $left = AtlasFiles::newName();
        Storage::disk('local')->put('atlas/'.$left.'/works.json', '[');
        Storage::disk('local')->put('atlas/note.txt', 'by hand');
        $build = $this->built();
        $this->assertSame([$build], AtlasFiles::folders());
        Storage::disk('local')->assertExists('atlas/note.txt');
    }

    public function test_rows_without_a_work_go_and_the_ninety_days_of_a_person_begin(): void
    {
        $person = $this->person('Alex Example', 1);
        $work = $person->publications()->first();
        $work->setTopics(['toxicity']);
        $work->forceFill(['literature_id' => 'w1'])->save();
        $this->publication([], ['literature_id' => 'w2']);
        Researcher::query()->whereKey($person->id)->update(['updated_at' => '2026-01-01']);
        DB::table('work_links')->insert([['from_id' => 'w1', 'to_id' => 'w2', 'kind' => 'cites'], ['from_id' => 'w2', 'to_id' => 'gone', 'kind' => 'cites'], ['from_id' => 'gone', 'to_id' => 'w1', 'kind' => 'cites']]);
        foreach (['publication', 'abstract'] as $type) {
            DB::table('work_topics')->insert(['work_type' => $type, 'work_id' => 999999, 'topic' => 'toxicity']);
            DB::table('work_themes')->insert(['work_type' => $type, 'work_id' => 999999, 'theme' => 'toxic-behavior']);
            DB::table('work_countries')->insert(['work_type' => $type, 'work_id' => 999999, 'country' => 'DE']);
            DB::table('work_researchers')->insert(['work_type' => $type, 'work_id' => 999999, 'researcher_id' => $person->id, 'position' => 1]);
        }

        $this->build(quick: true);
        $this->assertSame(2, DB::table('work_themes')->count(), 'Only at night.');
        [, $output] = $this->build();
        $this->assertStringContainsString('Rows without a work deleted: 10.', $output);
        $this->assertSame([1, 0, 0, 1], array_map(fn (string $table) => DB::table($table)->count(), ['work_topics', 'work_themes', 'work_countries', 'work_researchers']));
        $this->assertSame(['w1'], DB::table('work_links')->pluck('from_id')->all());
        $this->assertSame('2026-12-24', $person->fresh()->updated_at->toDateString());
    }

    public function test_the_scheduler_has_both_entries_and_the_night_run_meets_a_half_hour(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($event) => str_contains((string) $event->command, 'ern:build-atlas'))
            ->mapWithKeys(fn ($event) => [trim((string) strstr((string) $event->command, 'ern:')) => $event->expression])->all();
        $this->assertSame(['ern:build-atlas' => '30 4 * * *', 'ern:build-atlas --if-stale' => '* * * * *'], $events);
    }

    public function test_a_wrong_number_in_a_file_is_noticed(): void
    {
        $this->publication()->setTopics(['toxicity']);
        // Somebody writes between two reads, as if there were no snapshot.
        $done = false;
        DB::listen(function ($query) use (&$done): void {
            if (! $done && str_contains($query->sql, 'group by') && str_contains($query->sql, 'work_countries')) {
                $done = true;
                Publication::query()->firstOrFail()->setCountries(['DE']);
            }
        });
        // The count of the countries came first, so the new one has no place and is left out: still a valid file.
        $this->built();
        $this->assertSame([], $this->file('works')[0][13]);

        $build = BuildStatus::current();
        $path = AtlasFiles::path($build, 'works.json');
        $meta = $this->file('meta');
        $meta['earlier'] = (object) $meta['earlier'];
        file_put_contents($path, str_replace(',-1,', ',7,', (string) file_get_contents($path)));
        $this->expectExceptionMessage('check');
        BuildCheck::run($build, $meta, []);
    }

    /** The works of one person under the name of another: both have at least four. */
    public function test_two_people_who_were_mixed_up_are_noticed(): void
    {
        $this->person('Alex Example', 6);
        $this->person('Sam Sample', 4);
        $build = $this->built();
        $meta = $this->file('meta');
        $meta['earlier'] = (object) $meta['earlier'];
        BuildCheck::run($build, $meta, [6, 4]);
        $this->expectExceptionMessage('check');
        BuildCheck::run($build, $meta, [4, 6]);
    }

    /** The folder of a build cannot be made: a file stands where it should be. */
    public function test_a_full_web_space_is_a_failure_and_never_taken_for_a_closed_build(): void
    {
        $this->publication();
        $build = $this->built();
        $this->app->bind(AtlasBuilder::class, fn () => new class extends AtlasBuilder
        {
            public function make(): array
            {
                Str::createRandomStringsUsing(function (int $length): string {
                    $name = str_repeat('x', $length);
                    if ($length === 24 && ! file_exists(AtlasFiles::path('1-'.$name))) {
                        touch(AtlasFiles::path('1-'.$name));
                    }

                    return $name;
                });
                try {
                    return parent::make();
                } finally {
                    Str::createRandomStringsNormally();
                }
            }
        });

        $this->travel(1)->days();
        $since = now()->toDateString();
        foreach ([1, 2] as $night) {
            [$code, $output] = $this->build();
            $this->assertSame([1, "The files of the atlas could not be made: disk. The last ones stay, if there are any.\n"], [$code, $output]);
            $this->assertSame('disk', $this->value(BuildStatus::LAST_ERROR));
            $this->assertSame($since, BuildStatus::failingSince()->toDateString());
            $this->travel(1)->days();
        }
        $this->assertNotNull(BuildStatus::warningSince());
        $this->assertSame($build, BuildStatus::current());
    }

    public function test_no_place_for_the_lock_is_a_failure_that_waits_and_warns(): void
    {
        Storage::disk('local')->put('atlas', 'a file where the folder should be');
        $this->assertSame(1, $this->build(quick: true)[0]);
        $this->assertSame('disk', $this->value(BuildStatus::LAST_ERROR));
        $this->travel(1)->minutes();
        $this->assertSame([0, ''], $this->build(quick: true));
        $this->travel(2)->hours();
        $this->assertSame(1, $this->build(quick: true)[0]);
        $this->assertNotNull(BuildStatus::warningSince());
    }

    /** An import of people that still runs holds the mark of the files. */
    public function test_a_lock_that_took_too_long_is_no_failure(): void
    {
        $this->publication();
        foreach ([1205, 1213] as $number) {
            $e = new QueryException('mysql', 'select 1', [], new \PDOException('locked'));
            $e->errorInfo = ['HY000', $number, 'locked'];
            $this->app->bind(AtlasBuilder::class, fn () => new class($e) extends AtlasBuilder
            {
                public function __construct(private readonly QueryException $e)
                {
                    parent::__construct();
                }

                public function make(): array
                {
                    throw $this->e;
                }
            });
            $this->assertSame(0, $this->build()[0]);
            $this->assertNull(BuildStatus::failingSince());
        }
    }
}
