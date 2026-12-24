<?php

namespace Tests\Feature\Atlas;

use App\Atlas\AtlasBuilder;
use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use App\Atlas\Objection;
use App\Database\PublicationMerger;
use App\Database\ReviewList;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesAtlas;
use Tests\Support\MakesLiteratureFiles;
use Tests\TestCase;

/** R9-15: which files are valid, and what closes them or makes them old. */
class BuildStatusTest extends TestCase
{
    use MakesAtlas, MakesLiteratureFiles {
        MakesLiteratureFiles::person as private row;
        MakesAtlas::person insteadof MakesLiteratureFiles;
    }
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 12:00:00');
    }

    private function isStale(): bool
    {
        return SystemValue::query()->whereKey(BuildStatus::STALE_AT)->exists();
    }

    /** R9-36: a name that was corrected or removed in a work or an abstract leaves the files with the next build. */
    public function test_a_corrected_author_makes_the_files_new(): void
    {
        $work = Publication::factory()->create();
        $abstract = ConferenceAbstract::factory()->create();
        foreach ([[$work, 'Example, A.'], [$abstract, ['Alex Example']]] as [$row, $authors]) {
            SystemValue::query()->whereKey(BuildStatus::STALE_AT)->delete();
            $row->forceFill(['title' => 'Another title'])->save();
            $this->assertFalse($this->isStale());

            $row->forceFill(['authors' => $authors])->save();
            $this->assertTrue($this->isStale());
        }
    }

    public function test_a_person_who_is_no_longer_an_author_loses_the_abstract(): void
    {
        $people = array_map(fn (string $name) => $this->person($name), ['Alex Example', 'Bo Sample', 'Chris Pattern']);
        $abstract = ConferenceAbstract::factory()->create(['authors' => ['Alex Example', 'Bo Sample']]);
        $abstract->setPeople(array_map(fn ($person) => $person->id, $people));

        // A name in full is still the same person. Whoever was never in the list of authors is left alone.
        $abstract->forceFill(['authors' => ['Alexandra Q. Example']])->save();

        $this->assertSame([$people[0]->id, $people[2]->id], $abstract->fresh()->researchers->modelKeys());
        $this->assertTrue($abstract->fresh()->people_by_hand);

        // The same family name and first letter, but another first name: somebody else.
        $abstract->forceFill(['authors' => ['Anna Example']])->save();
        $this->assertSame([$people[2]->id], $abstract->fresh()->researchers->modelKeys());
    }

    public function test_an_objection_closes_the_files_at_once_and_the_next_minute_makes_new_ones(): void
    {
        $person = $this->person('Alex Example');
        $build = $this->built();
        $this->assertStringContainsString('Alex Example', $this->everyByte());

        Objection::store($person);

        $this->assertNull(BuildStatus::current());
        $this->assertFalse(BuildStatus::isOpen($build));
        $this->assertSame([], AtlasFiles::folders());

        // No wait of 15 minutes, although a run has just been.
        $this->assertSame(0, $this->build(quick: true)[0]);
        $this->assertNotNull(BuildStatus::current());
        $this->assertSame([], $this->file('meta')['people']);
        $this->assertStringNotContainsString('alex-example', $this->everyByte());
    }

    public function test_an_objection_closes_the_build_before_as_well(): void
    {
        $person = $this->person('Alex Example');
        $before = $this->built();
        $now = $this->built();
        $this->assertTrue(BuildStatus::isOpen($before) && BuildStatus::isOpen($now));

        Objection::store($person);
        $this->assertFalse(BuildStatus::isOpen($before) || BuildStatus::isOpen($now));
        // The build before was closed too: a new one does not open it again.
        $this->built();
        $this->assertFalse(BuildStatus::isOpen($before) || BuildStatus::isOpen($now));
    }

    public function test_files_that_cannot_be_deleted_are_not_open_and_go_with_the_next_run(): void
    {
        $person = $this->person('Alex Example');
        $build = $this->built();
        $copy = Storage::disk('local')->path('copy');
        app('files')->copyDirectory(AtlasFiles::path($build), $copy);
        Objection::store($person);
        // As if deleting had failed.
        app('files')->copyDirectory($copy, AtlasFiles::path($build));

        $this->assertTrue(AtlasFiles::exists($build));
        $this->assertFalse(BuildStatus::isOpen($build));
        $this->build(quick: true);
        $this->assertFalse(AtlasFiles::exists($build));
    }

    /** @return array<string, array{int}> */
    public static function momentsOfARun(): array
    {
        return ['at the first read' => [1], 'in the middle' => [3], 'at the end' => [6]];
    }

    #[DataProvider('momentsOfARun')]
    public function test_an_objection_during_a_build_discards_it(int $moment): void
    {
        $person = $this->person('Alex Example');
        $this->built();
        $reads = 0;
        DB::listen(function ($query) use (&$reads, $moment, $person): void {
            // The question whether there is a drawing comes before the files are read (next test).
            if ($reads >= 0 && str_contains($query->sql, 'work_') && ! str_contains($query->sql, 'map_x') && ++$reads === $moment) {
                $reads = -1;
                Objection::store($person);
            }
        });
        [$code, $output] = $this->buildInTheDay();

        $this->assertSame(-1, $reads);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Something was taken away meanwhile.', $output);
        $this->assertNull(BuildStatus::current());
        $this->assertSame([], AtlasFiles::folders());
        $this->assertNull(BuildStatus::failingSince(), 'That is no failure.');

        $this->build(quick: true);
        $this->assertNotNull(BuildStatus::current());
        $this->assertStringNotContainsString('alex-example', $this->everyByte());
    }

    public function test_an_objection_just_before_the_files_are_read_is_in_them_already(): void
    {
        $person = $this->person('Alex Example');
        $this->built();
        $done = false;
        DB::listen(function ($query) use (&$done, $person): void {
            if (! $done && str_contains($query->sql, 'work_') && str_contains($query->sql, 'map_x')) {
                $done = true;
                Objection::store($person);
            }
        });
        [$code, $output] = $this->buildInTheDay();

        $this->assertTrue($done);
        $this->assertSame(0, $code, $output);
        $this->assertNotNull(BuildStatus::current());
        $this->assertStringNotContainsString('alex-example', $this->everyByte());
    }

    public function test_an_objection_between_the_last_check_and_the_opening_discards_the_build(): void
    {
        $person = $this->person('Alex Example');
        $made = app(AtlasBuilder::class)->make();
        // The folder still stands, as if deleting had failed: the word of the epoch decides.
        SystemValue::put(BuildStatus::EPOCH, 'another word');
        $this->assertFalse(BuildStatus::publish($made['build'], $made['marks'], $made['works'], $made['reviewed']));
        $this->assertNull(BuildStatus::current());
        $this->assertNotNull($person);
    }

    public function test_an_objection_that_is_rolled_back_keeps_the_files(): void
    {
        $person = $this->person('Alex Example');
        $build = $this->built();
        try {
            DB::transaction(function () use ($person): void {
                Objection::store($person);
                $this->assertNull(BuildStatus::current());
                throw new RuntimeException;
            });
        } catch (RuntimeException) {
        }
        $this->assertSame($build, BuildStatus::current());
        $this->assertCount(4, $this->file('works'));
    }

    public function test_an_objection_from_the_people_file_closes_the_files(): void
    {
        $this->imported('people', [$this->row()]);
        $person = Researcher::query()->firstOrFail();
        foreach (range(1, 4) as $n) {
            $this->publication()->setPeople([$person->id]);
        }
        $this->built();
        $this->assertCount(1, $this->file('meta')['people']);

        $this->imported('people', [$this->row(['objected' => 'yes'])]);
        $this->assertNull(BuildStatus::current());
        $this->assertSame([], AtlasFiles::folders());
    }

    public function test_a_mark_set_during_a_build_survives_it(): void
    {
        $this->publication([], ['literature_id' => 'w1']);
        $done = false;
        DB::listen(function ($query) use (&$done): void {
            if (! $done && str_contains($query->sql, 'work_links')) {
                $done = true;
                $this->travel(1)->seconds();
                BuildStatus::stale();
            }
        });
        $this->buildInTheDay();
        $this->assertTrue($done);
        $this->assertNotNull(BuildStatus::current());
        $this->assertTrue($this->isStale());

        $this->built();
        $this->assertFalse($this->isStale());
    }

    /** @return array<string, array{\Closure}> */
    public static function changes(): array
    {
        $lead = fn () => User::factory()->withRoles(Role::DatabaseLead)->create();

        return [
            'hide' => [fn (self $test, Publication $work) => $test->actingAs($lead())->post('/admin/database/entries/'.$work->id.'/hide')->assertRedirect()],
            'review: does not belong' => [function (self $test, Publication $work) use ($lead): void {
                $work->forceFill(['review' => Publication::OPEN])->save();
                BuildStatus::stale();
                $test->build();
                DB::transaction(fn () => app(ReviewList::class)->decideLocked($work, 'out', $lead(), []));
            }],
            'merge' => [fn (self $test, Publication $work) => app(PublicationMerger::class)->merge($work->id, Publication::factory()->create()->id, $lead())],
            'show again' => [function (self $test, Publication $work): void {
                $work->forceFill(['status' => Publication::HIDDEN])->save();
                $test->build();
                $work->forceFill(['status' => Publication::PUBLISHED])->save();
            }],
            'a conference opens' => [function (): void {
                Conference::factory()->create(['status' => Conference::DRAFT])->forceFill(['status' => Conference::UPCOMING])->save();
            }],
            'a conference gets another name' => [fn () => Conference::factory()->create()->forceFill(['name' => 'ERNC98'])->save()],
            'an abstract is published' => [fn () => ConferenceAbstract::factory()->create()->forceFill(['status' => ConferenceAbstract::PUBLISHED])->save()],
        ];
    }

    #[DataProvider('changes')]
    public function test_a_change_makes_the_files_old_and_keeps_them(\Closure $change): void
    {
        $work = $this->publication();
        $this->built();
        $this->assertFalse($this->isStale());
        $change($this, $work);
        $this->assertTrue($this->isStale());
        $this->assertNotNull(BuildStatus::current());
    }

    public function test_a_corrected_title_waits_for_the_night(): void
    {
        $work = $this->publication();
        $this->built();
        $work->forceFill(['title' => 'Another invented title', 'checked_at' => now()])->save();
        $this->assertFalse($this->isStale());
    }

    /** @return array<string, array{\Closure}> */
    public static function takeDowns(): array
    {
        return [
            'hidden' => [fn (ConferenceAbstract $abstract) => $abstract->forceFill(['status' => ConferenceAbstract::HIDDEN])->save()],
            'deleted' => [fn (ConferenceAbstract $abstract) => $abstract->delete()],
            'the conference is a draft again' => [fn (ConferenceAbstract $abstract) => $abstract->conference->forceFill(['status' => Conference::DRAFT])->save()],
        ];
    }

    #[DataProvider('takeDowns')]
    public function test_taking_down_a_public_abstract_closes_the_files(\Closure $takeDown): void
    {
        $abstract = ConferenceAbstract::factory()->published()->create(['title' => 'An invented talk']);
        $this->built();
        $takeDown($abstract);
        $this->assertNull(BuildStatus::current());
        $this->assertStringNotContainsString('An invented talk', $this->everyByte());
    }

    public function test_deleting_a_draft_keeps_the_files(): void
    {
        $abstract = ConferenceAbstract::factory()->create();
        $build = $this->built();
        $abstract->delete();
        $this->assertSame($build, BuildStatus::current());
    }

    public function test_every_part_of_the_import_makes_the_files_old_and_a_trial_run_does_not(): void
    {
        $abstract = ConferenceAbstract::factory()->published()->create();
        $rows = [
            'people' => [$this->row()],
            'works' => [$this->work(['people' => ''])],
            'abstracts' => [$this->abstractRow(['conference' => $abstract->conference->slug, 'title' => $abstract->title])],
        ];
        foreach ($rows as $part => $table) {
            $this->built();
            $this->import($part, $table, dry: true);
            $this->assertFalse($this->isStale(), $part);
            $this->imported($part, $table);
            $this->assertTrue($this->isStale(), $part);
        }
        $this->publication([], ['literature_id' => 'x1']);
        $this->publication([], ['literature_id' => 'x2']);
        $this->built();
        $this->imported('links', [['from' => 'x1', 'to' => 'x2', 'kind' => 'cites']]);
        $this->assertTrue($this->isStale());
    }

    public function test_quick_runs_do_nothing_without_a_reason_and_wait_fifteen_minutes(): void
    {
        $build = $this->built();
        $this->travel(1)->minutes();
        $this->build(quick: true);
        $this->assertSame($build, BuildStatus::current(), 'Nothing changed.');

        BuildStatus::stale();
        $this->build(quick: true);
        $this->assertSame($build, BuildStatus::current(), 'Too early.');

        $this->travel(14)->minutes();
        $this->build(quick: true);
        $this->assertNotSame($build, BuildStatus::current());
        $this->assertFalse($this->isStale());
    }

    public function test_the_first_files_are_made_by_the_minute_run(): void
    {
        $this->build(quick: true);
        $this->assertNotNull(BuildStatus::current());
    }

    public function test_a_missing_folder_and_an_older_form_count_as_no_files(): void
    {
        $build = $this->built();
        app('files')->deleteDirectory(AtlasFiles::path($build));
        $this->assertNull(BuildStatus::current());

        $build = $this->built();
        $older = '0'.substr($build, 1);
        rename(AtlasFiles::path($build), AtlasFiles::path($older));
        SystemValue::put(BuildStatus::BUILD, str_replace($build, $older, (string) SystemValue::query()->find(BuildStatus::BUILD)->value));
        $this->assertNull(BuildStatus::current());
        $this->assertFalse(BuildStatus::isOpen($older));
    }

    public function test_only_a_name_that_was_made_here_is_ever_open(): void
    {
        $this->built();
        foreach (['', '.', '..', '../atlas', '1-', '1-'.str_repeat('a', 24), '1-'.str_repeat('a', 24)."\n"] as $name) {
            $this->assertFalse(BuildStatus::isOpen($name));
        }
    }

    public function test_only_build_status_names_the_atlas_values(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getFilename() !== 'BuildStatus.php') {
                $this->assertDoesNotMatchRegularExpression('/[\'"]atlas\.(?:build|previous|epoch|built_at|works|reviewed|stale_at|tried_at|failing_since|last_error)\b/', (string) file_get_contents($file->getPathname()), $file->getPathname());
            }
        }
    }
}
