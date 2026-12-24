<?php

namespace Tests\Feature\Atlas;

use App\Atlas\Countries;
use App\Atlas\Topics;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\User;
use App\Models\WorkTopic;
use Illuminate\Database\ClassMorphViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-03: topics, themes, countries and a method for publications and ERN abstracts. */
class WorkTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{class-string<Publication|ConferenceAbstract>}> */
    public static function works(): array
    {
        return ['publication' => [Publication::class], 'abstract' => [ConferenceAbstract::class]];
    }

    /** @param  class-string<Publication|ConferenceAbstract>  $class */
    #[DataProvider('works')]
    public function test_topics_themes_and_countries_are_saved_replaced_and_read_in_the_order_of_the_list(string $class): void
    {
        $work = $class::factory()->create();
        $work->setTopics(['education', 'mental-health', 'education']);
        $work->setThemes(['dota-2', 'burnout']);
        $work->setCountries(['US', 'DE']);

        $this->assertSame(['mental-health', 'education'], $work->topicKeys());
        $this->assertSame(['burnout', 'dota-2'], $work->themeKeys());
        $this->assertEqualsCanonicalizing(['DE', 'US'], $work->countryCodes());

        $work->setTopics(['education', 'integrity']);
        $work->setThemes([]);
        $this->assertSame(['integrity', 'education'], $work->topicKeys());
        $this->assertSame(['integrity', 'education'], $class::find($work->id)->topicKeys());
        $this->assertSame([], $work->themeKeys());
        $this->assertDatabaseCount('work_topics', 2);
    }

    public function test_too_many_or_unknown_values_are_refused_and_nothing_changes(): void
    {
        $work = Publication::factory()->create();
        $work->setTopics(['education']);
        $work->setThemes(['burnout']);
        $work->setCountries(['DE']);

        foreach ([
            fn () => $work->setTopics(array_slice(Topics::keys(), 0, 4)),
            fn () => $work->setTopics(['integrity', 'nothing']),
            fn () => $work->setTopics(['Mental-Health']),
            fn () => $work->setTopics(['integrity', 5]),
            fn () => $work->setThemes(array_slice(Topics::themeKeys(), 0, 13)),
            fn () => $work->setThemes(['sedentary-behaviour']),
            fn () => $work->setCountries(array_slice(Countries::codes(), 0, 21)),
            fn () => $work->setCountries(['de']),
            fn () => $work->setMethod('Survey'),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail('Attempt '.$i.' was not refused.');
            } catch (InvalidArgumentException) {
                $this->assertSame([['education'], ['burnout'], ['DE'], null], [$work->fresh()->topicKeys(), $work->fresh()->themeKeys(), $work->fresh()->countryCodes(), $work->method]);
            }
        }

        $work->setMethod('survey');
        $work->save();
        $this->assertSame('survey', $work->fresh()->method);
    }

    public function test_an_unsaved_work_is_refused(): void
    {
        $this->expectException(LogicException::class);
        Publication::factory()->make()->setTopics(['education']);
    }

    public function test_deleting_an_abstract_deletes_its_rows_and_not_those_of_a_publication_with_the_same_id(): void
    {
        $abstract = ConferenceAbstract::factory()->create();
        $publication = Publication::factory()->create(['id' => $abstract->id]);
        foreach ([$abstract, $publication] as $work) {
            $work->setTopics(['education']);
            $work->setThemes(['burnout']);
            $work->setCountries(['DE']);
        }

        $abstract->delete();

        foreach (['work_topics', 'work_themes', 'work_countries'] as $table) {
            $this->assertSame(['publication'], DB::table($table)->pluck('work_type')->all(), $table);
        }
        $this->assertSame(['education'], $publication->fresh()->topicKeys());
    }

    public function test_the_stored_type_is_a_word_and_another_model_is_refused(): void
    {
        Publication::factory()->create()->setTopics(['education']);
        ConferenceAbstract::factory()->create()->setTopics(['education']);
        $this->assertEqualsCanonicalizing(['publication', 'abstract'], DB::table('work_topics')->pluck('work_type')->all());

        $this->expectException(ClassMorphViolationException::class);
        User::factory()->create()->morphMany(WorkTopic::class, 'work')->get();
    }

    public function test_reading_many_works_needs_one_query_per_kind(): void
    {
        foreach (Publication::factory()->count(5)->create() as $work) {
            $work->setTopics(['education']);
        }
        DB::enableQueryLog();

        $topics = Publication::query()->with('workTopics')->get()->map->topicKeys()->all();

        $this->assertSame(array_fill(0, 5, ['education']), $topics);
        $this->assertCount(2, DB::getQueryLog());
        $this->assertSame(5, Publication::query()->whereHas('workTopics', fn ($query) => $query->where('topic', 'education'))->count());
    }
}
