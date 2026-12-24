<?php

namespace Tests\Feature\Atlas;

use App\Database\Citation;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

/** R9-08: a researcher as a record, and the people of a work. */
class ResearcherTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{int, int}> researcher and position, in the order of the position */
    private function rows(Publication|ConferenceAbstract $work): array
    {
        return DB::table('work_researchers')->where('work_type', $work->getMorphClass())->where('work_id', $work->id)->orderBy('position')
            ->get()->map(fn ($row) => [(int) $row->researcher_id, (int) $row->position])->all();
    }

    private function assertRefused(callable $attempt, string $what): void
    {
        try {
            $attempt();
        } catch (InvalidArgumentException|LogicException) {
            $this->addToAssertionCount(1);

            return;
        }
        $this->fail('Not refused: '.$what);
    }

    public function test_to_array_and_json_never_hold_orcid_key_match_name_or_state(): void
    {
        $person = Researcher::factory()->held()->create(['name' => 'Alex Example', 'family_name' => 'Example']);
        $person->forceFill(['orcid' => '9999-0000-0000-000X', 'literature_key' => 'p77', 'map_x' => 1.5])->save();
        $work = Publication::factory()->create();
        $work->setPeople([$person->id]);

        foreach ([$person->fresh(), $work->researchers()->first()] as $copy) {
            $this->assertEqualsCanonicalizing(['id', 'slug', 'name', 'institution'], array_keys($copy->toArray()));
            foreach (['9999-', 'p77', 'example a', 'held'] as $secret) {
                $this->assertStringNotContainsString($secret, $copy->toJson());
            }
        }
    }

    public function test_a_work_with_loaded_people_does_not_give_them_out(): void
    {
        $person = Researcher::factory()->held()->create();
        foreach ([Publication::factory()->create(), ConferenceAbstract::factory()->create()] as $work) {
            $work->setPeople([$person->id]);
            $work->load('researchers');
            $this->assertCount(1, $work->researchers);
            $this->assertArrayNotHasKey('researchers', $work->toArray());
        }
        $this->assertEqualsCanonicalizing(['id', 'slug', 'name', 'institution'], array_keys($person->fresh()->load('publications', 'abstracts')->toArray()));
    }

    public function test_state_slug_key_and_orcid_cannot_be_mass_assigned(): void
    {
        $person = Researcher::factory()->create(['name' => 'Alex Example', 'family_name' => 'Example']);
        $filled = (new Researcher)->fill(['name' => 'B', 'state' => 'objected', 'slug' => 'x', 'orcid' => 'x', 'literature_key' => 'x', 'match_name' => 'x', 'objected_at' => now()]);

        $this->assertSame(['state' => 'shown', 'name' => 'B'], $filled->getAttributes());
        $this->assertSame(['alex-example', 'example a', 'shown'], [$person->fresh()->slug, $person->fresh()->match_name, $person->fresh()->state]);
    }

    public function test_an_unknown_state_a_wrong_orcid_and_a_new_address_are_refused_and_empty_ids_become_null(): void
    {
        $person = Researcher::factory()->create();
        foreach ([['state' => 'public'], ['orcid' => '9999-0000-0000-00'], ['orcid' => 'https://orcid.org/9999-0000-0000-0001'], ['slug' => 'another'], ['state' => 'objected'], ['objected_at' => now()], ['name' => ' '], ['family_name' => '']] as $wrong) {
            $this->assertRefused(fn () => $person->fresh()->forceFill($wrong)->save(), (string) json_encode($wrong));
        }
        foreach ([1, 2] as $n) {
            $empty = Researcher::factory()->create();
            $empty->forceFill(['orcid' => '', 'literature_key' => ''])->save();
            $this->assertSame([null, null], [$empty->fresh()->orcid, $empty->fresh()->literature_key]);
        }
    }

    public function test_the_address_counts_up_and_never_changes(): void
    {
        $people = array_map(fn () => Researcher::createWithUniqueSlug(['name' => 'Søren Ørbekk', 'family_name' => 'Ørbekk']), range(1, 3));
        $this->assertSame(['soren-orbekk', 'soren-orbekk-2', 'soren-orbekk-3'], array_column($people, 'slug'));

        $people[0]->forceFill(['name' => 'Søren Nyberg-Test', 'family_name' => 'Nyberg-Test'])->save();
        $this->assertSame(['soren-orbekk', 'nyberg test s'], [$people[0]->fresh()->slug, $people[0]->fresh()->match_name]);
    }

    public function test_a_name_in_another_script_or_without_letters_gets_an_address(): void
    {
        foreach (['見本 花子', '123'] as $name) {
            $this->assertMatchesRegularExpression('/\A[a-z0-9-]{1,120}\z/', Researcher::createWithUniqueSlug(['name' => $name, 'family_name' => $name])->slug);
        }
        $this->assertLessThanOrEqual(120, strlen(Researcher::createWithUniqueSlug(['name' => str_repeat('ß', 150), 'family_name' => 'ß'])->slug));
    }

    public function test_set_people_replaces_and_orders_and_changes_nothing_the_second_time(): void
    {
        [$a, $b, $c] = Researcher::factory()->count(3)->create()->pluck('id')->all();
        $work = Publication::factory()->create();

        $work->setPeople([$b, $a, $b]);
        $this->assertSame([[$b, 1], [$a, 2]], $this->rows($work));

        $work->setPeople([$c, $b]);
        $this->assertSame([[$c, 1], [$b, 2]], $this->rows($work));
        $this->assertSame([$c, $b], $work->researchers->pluck('id')->all());

        $writes = 0;
        DB::listen(function ($query) use (&$writes): void {
            $writes += preg_match('/^(insert|update|delete)/i', $query->sql);
        });
        $stamp = $work->fresh()->updated_at;
        $this->travel(1)->hours();
        $work->setPeople([$c, $b]);
        $this->assertSame([[$c, 1], [$b, 2]], $this->rows($work));
        $this->assertEquals($stamp, $work->fresh()->updated_at);
        $this->assertSame(0, $writes);
    }

    public function test_set_people_refuses_unknown_too_many_and_objected_people_and_changes_nothing(): void
    {
        $held = Researcher::factory()->held()->create();
        $objected = Researcher::factory()->objected()->create();
        $work = Publication::factory()->create();
        $work->setPeople([$held->id]);

        $this->assertRefused(fn () => $work->setPeople([$held->id, 999999]), 'unknown');
        $this->assertRefused(fn () => $work->setPeople(range(1, 201)), 'too many');
        $this->assertRefused(fn () => $work->setPeople([(string) $held->id]), 'text');
        $this->assertRefused(fn () => $work->setPeople([$objected->id]), 'objected');
        $this->assertRefused(fn () => Publication::factory()->make()->setPeople([]), 'unsaved');
        $this->assertSame([[$held->id, 1]], $this->rows($work));
    }

    public function test_the_author_line_and_the_citation_stay_when_people_change(): void
    {
        $work = Publication::factory()->create(['authors' => 'Example, A., & Sample, B.']);
        $before = [$work->authors, Citation::apa($work), Citation::bibtex($work)];
        $person = Researcher::factory()->create();

        $work->setPeople([$person->id]);
        $person->forceFill(['name' => 'Another Name', 'family_name' => 'Name'])->save();
        $work->setPeople([]);

        $work = $work->fresh();
        $this->assertSame($before, [$work->authors, Citation::apa($work), Citation::bibtex($work)]);
    }

    public function test_deleting_an_abstract_removes_only_its_own_people_and_notes_the_day(): void
    {
        $this->travelTo('2027-03-01 10:00:00');
        $person = Researcher::factory()->create();
        $abstract = ConferenceAbstract::factory()->create();
        $publication = Publication::factory()->create(['id' => $abstract->id]);
        $abstract->setPeople([$person->id]);
        $publication->setPeople([$person->id]);

        $this->travelTo('2027-04-01 10:00:00');
        $abstract->delete();

        $this->assertSame(['publication'], DB::table('work_researchers')->pluck('work_type')->all());
        $this->assertSame('2027-04-01', $person->fresh()->updated_at->toDateString());
    }

    /** setPeople() is the only writer: everything else would connect somebody who objected without asking. */
    public function test_no_other_code_connects_people_with_works(): void
    {
        $checked = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = (string) file_get_contents($file->getPathname());
            if ($file->getExtension() !== 'php' || ! preg_match('/work_researchers|Researcher\b|researchers\(\)/', $code)) {
                continue;
            }
            $checked++;
            $name = $file->getPathname();
            $this->assertDoesNotMatchRegularExpression('/(researchers\(\)|\$(person|researcher)\w*->(publications|abstracts)\(\))[^;]*->(attach|sync|syncWithoutDetaching|syncWithPivotValues|toggle|save|saveMany|create|createMany|updateExistingPivot)\(/s', $code, $name);
            // Whoever names the table directly must be looked at first: these only read it, except Work.
            if (str_contains($code, 'work_researchers')) {
                $this->assertContains(basename($name), ['Work.php', 'WorkRows.php', 'ImportWorks.php', 'Objection.php', 'People.php', 'Researcher.php', 'DeleteOldResearchers.php',
                    // R9-10: reads which abstracts have people already. It writes through WorkRows.
                    'ImportErnAbstracts.php',
                    // R9-15: the first two only read; the third deletes rows whose work is gone.
                    'PublicWorks.php', 'AtlasBuilder.php', 'OrphanRows.php',
                    // R9-13: only reads and counts. It writes through setPeople() and Objection.
                    'PeopleDesk.php',
                    // R9-14: only counts the works for the log, then calls Objection.
                    'ReapplyObjections.php',
                    // R9-16: only reads who wrote with whom.
                    'PeopleLayout.php',
                    // R9-22: only counts the works of public people for the plain pages.
                    'WorkPart.php'], $name);
            }
        }
        $this->assertGreaterThanOrEqual(5, $checked);
    }

    public function test_the_two_directions_find_each_other(): void
    {
        $person = Researcher::factory()->create();
        $abstract = ConferenceAbstract::factory()->create();
        $publication = Publication::factory()->create();
        $abstract->setPeople([$person->id]);
        $publication->setPeople([$person->id]);

        $this->assertSame([[$publication->id], [$abstract->id]], [$person->publications()->pluck('publications.id')->all(), $person->abstracts()->pluck('conference_abstracts.id')->all()]);
    }
}
