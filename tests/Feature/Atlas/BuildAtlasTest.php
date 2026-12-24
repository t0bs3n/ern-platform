<?php

namespace Tests\Feature\Atlas;

use App\Atlas\AtlasBuilder;
use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use App\Atlas\Topics;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-15: what stands in the files of the atlas. Every work and every person is invented. */
class BuildAtlasTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-24 04:30:00');
        // Small portions, so that every test crosses one.
        $this->app->bind(AtlasBuilder::class, fn () => new AtlasBuilder(portion: 2));
    }

    public function test_the_files_number_by_number(): void
    {
        $first = $this->publication(
            ['title' => 'An invented first work', 'year' => 2020, 'authors' => 'Example, A., & Sample, B.', 'venue' => 'Journal of Invented Studies (example)', 'doi' => '10.1234/first', 'type' => 'article', 'open_access' => true],
            ['citations' => 7, 'method' => 'survey'],
        );
        $first->setTopics(['toxicity', 'mental-health']);
        $first->setThemes(['toxic-behavior']);
        $first->setCountries(['KR', 'DE']);
        $second = $this->publication(['title' => 'An invented second work', 'year' => 2015, 'authors' => 'Example, A.', 'venue' => 'Example Press', 'doi' => null, 'type' => 'book', 'open_access' => false], ['review' => Publication::OPEN]);
        $second->setTopics(['toxicity']);
        $second->setCountries(['DE']);
        $this->publication(['title' => 'Hidden work', 'year' => 1999], ['status' => Publication::HIDDEN])->setTopics(['toxicity']);

        $this->built();
        $toxicity = array_search('toxicity', Topics::keys(), true);
        $mental = array_search('mental-health', Topics::keys(), true);
        $theme = array_search('toxic-behavior', Topics::themeKeys(), true);
        $this->assertSame([
            ['An invented first work', 2020, 'Example and Sample', 'Journal of Invented Studies (example)', '/database/'.$first->slug, '10.1234/first', 7, 0, 1, 1, collect([$toxicity, $mental])->sort()->values()->all(), [$theme], 0, [0, 1], []],
            ['An invented second work', 2015, 'Example', 'Example Press', '/database/'.$second->slug, null, 0, 1, 0, 0, [$toxicity], [], -1, [0], []],
        ], $this->file('works'));

        $meta = $this->file('meta');
        $this->assertSame([1, '2026-12-24', ['works' => 2, 'reviewed' => 1, 'with_topic' => 2, 'with_method' => 1, 'with_country' => 2, 'with_year' => 2], [2015, 2020]], [$meta['format'], $meta['day'], $meta['counts'], $meta['years']]);
        $this->assertCount(20, $meta['topics']);
        $this->assertSame(['toxicity', Topics::label('toxicity'), Topics::short('toxicity'), Topics::about('toxicity'), 2], $meta['topics'][$toxicity]);
        $this->assertSame(['toxic-behavior', 'Toxic behavior', $toxicity], $meta['themes'][$theme]);
        $this->assertContains(-1, array_column($meta['themes'], 2));
        foreach ($meta['earlier'] as $key => $place) {
            $this->assertSame(Topics::themeByEarlierKey($key), $meta['themes'][$place][0]);
        }
        $this->assertCount(8, $meta['earlier']);
        $this->assertSame(['survey', 'Survey and statistics', 'Surveys', 'with surveys'], $meta['methods'][0]);
        $this->assertSame(['article', 'Journal article'], $meta['types'][0]);
        $this->assertSame([['DE', 2], ['KR', 1]], array_map(fn ($country) => [$country[0], $country[4]], $meta['countries']));
        $this->assertSame([[min($toxicity, $mental), max($toxicity, $mental), 0.5]], $meta['relations']);
        $this->assertSame([1000, 470], [$meta['map']['width'], $meta['map']['height']]);
        $this->assertNotEmpty($meta['map']['dots']);
        $this->assertSame([], $meta['people']);
    }

    public function test_people_stand_by_their_number_of_works_with_the_works_they_wrote_together(): void
    {
        $four = $this->person('Zoe Example');
        $five = $this->person('Ada Sample', 5);
        $same = $this->person('Bo Example');
        $few = $this->person('Cy Few', 2);
        $shared = $five->publications()->orderBy('publications.id')->first();
        $shared->setPeople([$few->id, $four->id, $five->id]);

        $this->built();
        $meta = $this->file('meta');
        // Both have five works: the address decides.
        $this->assertSame(['ada-sample', 'zoe-example', 'bo-example'], array_column($meta['people'], 4));
        $this->assertSame(['Zoe Example', 'University of Harbor Lights (example)', $four->fresh()->map_x, $four->fresh()->map_y, $four->slug], $meta['people'][1]);
        $this->assertNotNull($meta['people'][1][2]);
        $this->assertSame([[0, 1, 1]], $meta['coauthors']);
        $work = collect($this->file('works'))->firstWhere(4, '/database/'.$shared->slug);
        $this->assertSame([1, 0], $work[14], 'In the order of the authors, without a person of three works.');
    }

    public function test_works_and_links_have_the_same_order_and_length(): void
    {
        foreach (range(1, 5) as $n) {
            $this->publication(['title' => 'Work '.$n], ['literature_id' => 'w'.$n]);
        }
        $abstract = ConferenceAbstract::factory()->published()->create(['title' => 'Last']);
        $abstract->forceFill(['literature_id' => 'a1'])->save();
        DB::table('work_links')->insert([['from_id' => 'a1', 'to_id' => 'w4', 'kind' => 'cites'], ['from_id' => 'w5', 'to_id' => 'a1', 'kind' => 'similar']]);

        $this->built();
        $this->assertSame(['Work 1', 'Work 2', 'Work 3', 'Work 4', 'Work 5', 'Last'], array_column($this->file('works'), 0));
        $this->assertSame([[[], []], [[], []], [[], []], [[], []], [[], [5]], [[3], []]], $this->file('links'));
    }

    public function test_nothing_forbidden_is_in_any_file(): void
    {
        $shown = $this->person('Alex Shown');
        $shown->forceFill(['orcid' => '0000-0001-2345-6789', 'literature_key' => 'keyshown'])->save();
        $hidden = [
            'Harriet Heldperson' => ['state' => Researcher::HELD, 'institution' => 'Held Institute (example)'],
            'Otto Objectperson' => ['state' => Researcher::OBJECTED, 'objected_at' => now(), 'institution' => 'Object Institute (example)'],
        ];
        foreach ($hidden as $name => $fields) {
            $this->person($name)->forceFill($fields)->save();
        }
        $this->person('Fiona Fewperson', 3)->forceFill(['institution' => 'Few Institute (example)'])->save();
        $shown->publications()->first()->forceFill([
            'abstract' => 'Secret abstract text', 'summary' => 'Secret summary text', 'keywords' => 'secretword', 'literature_id' => 'secretid',
        ])->save();
        $this->publication(['title' => 'Secret hidden title'], ['status' => Publication::HIDDEN]);
        $this->publication(['title' => 'Secret unclear title'], ['status' => Publication::HIDDEN, 'review' => Publication::UNCLEAR]);
        ConferenceAbstract::factory()->create(['title' => 'Secret draft title']);

        $this->built();
        $all = $this->everyByte();
        $this->assertStringContainsString('Alex Shown', $all);
        foreach (['0000-0001-2345-6789', 'keyshown', 'Heldperson', 'heldperson', 'Held Institute', 'Objectperson', 'objectperson', 'Object Institute', 'Fewperson', 'fewperson', 'Few Institute', 'Secret', 'secret'] as $word) {
            $this->assertStringNotContainsString($word, $all);
        }
    }

    public function test_abstracts_have_their_own_address_and_those_of_a_draft_are_left_out(): void
    {
        $conference = Conference::factory()->create(['name' => 'ERNC99', 'slug' => 'ernc99', 'start_date' => '2099-02-03', 'status' => Conference::PAST]);
        $abstract = ConferenceAbstract::factory()->published()->create(['conference_id' => $conference->id, 'title' => 'An invented talk', 'authors' => ['Alex Example', 'Bo van der Sample']]);
        ConferenceAbstract::factory()->hidden()->create(['conference_id' => $conference->id]);
        ConferenceAbstract::factory()->published()->create(['conference_id' => Conference::factory()->create(['status' => Conference::DRAFT])->id]);

        $this->built();
        $this->assertSame([['An invented talk', 2099, 'Example and van der Sample', 'ERNC99', '/conferences/ernc99/abstracts/'.$abstract->id, null, 0, 8, 1, 1, [], [], -1, [], []]], $this->file('works'));
        $this->assertSame('abstract', $this->file('meta')['types'][8][0]);
        $this->get('/conferences/ernc99/abstracts/'.$abstract->id)->assertOk();
    }

    public function test_the_address_of_a_publication_opens(): void
    {
        $this->publication();
        $this->built();
        $this->get($this->file('works')[0][4])->assertOk();
    }

    public function test_no_works_gives_valid_empty_files(): void
    {
        $this->built();
        $this->assertSame([[], []], [$this->file('works'), $this->file('links')]);
        $meta = $this->file('meta');
        $this->assertSame([0, null, [], []], [$meta['counts']['works'], $meta['years'], $meta['countries'], $meta['relations']]);
        $this->assertCount(20, $meta['topics']);
    }

    public function test_topic_circles_keep_their_place_and_never_overlap(): void
    {
        $works = array_combine(Topics::keys(), array_map(fn (int $n) => ($n * 37) % 11 * 50, range(1, 20)));
        $works['integrity'] = 1;
        foreach (Topics::layouts() as $layout) {
            $drawn = AtlasBuilder::circles($layout, $works);
            foreach ($drawn['topics'] as $at => [$x, $y, $radius]) {
                $key = Topics::keys()[$at];
                $this->assertSame([$layout['topics'][$key][0], $layout['topics'][$key][1]], [$x, $y]);
                $this->assertSame($works[$key] > 0, $radius > 0);
                $this->assertTrue($x - $radius >= 0 && $y - $radius >= 0 && $x + $radius <= $layout['width'] && $y + $radius <= $layout['height']);
                foreach (array_slice($drawn['topics'], $at + 1) as [$otherX, $otherY, $other]) {
                    $this->assertTrue($radius == 0 || $other == 0 || hypot($x - $otherX, $y - $otherY) >= $radius + $other + 4 - 0.001);
                }
            }
        }
        $this->assertSame(array_fill(0, 20, 0), array_column(AtlasBuilder::circles(Topics::layouts()[0], [])['topics'], 2));
    }

    public function test_packed_and_plain_content_are_the_same_and_only_the_owner_reads_them(): void
    {
        $this->publication();
        $build = $this->built();
        foreach (AtlasFiles::NAMES as $name) {
            $path = AtlasFiles::path($build, $name);
            $this->assertSame(file_get_contents($path), gzdecode((string) file_get_contents($path.'.gz')));
            $this->assertSame(0, fileperms($path) & 0077);
        }
        $this->assertSame(0, fileperms(AtlasFiles::path($build)) & 0077);
    }

    public function test_markup_line_breaks_and_quotes_in_a_title_do_not_break_the_file(): void
    {
        $title = "<script>alert(1)</script> \"quoted\"\nnext line, ]\n é 電競";
        $this->publication(['title' => $title]);
        $this->built();
        $this->assertSame($title, $this->file('works')[0][0]);
    }

    public function test_the_values_say_what_was_made(): void
    {
        $this->publication();
        $this->publication([], ['review' => Publication::OPEN]);
        $this->assertSame('not made yet', BuildStatus::sentence());
        $build = $this->built();
        $this->assertSame('made on 24 December 2026, 04:30 UTC, 2 works', BuildStatus::sentence());
        $this->assertMatchesRegularExpression('/\A1-[A-Za-z0-9]{24}\z/', $build);
        $this->assertDatabaseHas('system_values', ['key' => 'atlas.reviewed', 'value' => '1']);
        $this->assertDatabaseMissing('system_values', ['key' => 'atlas.last_error']);
        $this->assertDatabaseMissing('system_values', ['key' => 'atlas.failing_since']);
    }
}
