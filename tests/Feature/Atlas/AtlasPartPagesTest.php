<?php

namespace Tests\Feature\Atlas;

use App\Atlas\Countries;
use App\Atlas\GapTable;
use App\Atlas\Methods;
use App\Atlas\People;
use App\Atlas\Topics;
use App\Models\ConferenceAbstract;
use App\Models\Publication;
use App\Models\Researcher;
use App\Models\User;
use Database\Seeders\AtlasWorkSeeder;
use Database\Seeders\ConferenceSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\ResearcherSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-22: the atlas as plain pages for topics, themes, countries and gaps. */
class AtlasPartPagesTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** The number after "<title>" in the lists of a page. @return array<string, int> */
    private function counts(string $html, string $title): array
    {
        if (! preg_match('#<h2 class="x-atlas-h">'.preg_quote($title, '#').'</h2>\s*<ul class="x-atlas-counts">(.*?)</ul>#s', $html, $list)) {
            return [];
        }
        preg_match_all('#<li><(?:a[^>]*|span)>(.*?)(?:<small>.*?</small>)?</(?:a|span)><span class="x-muted">([\d,]+)<#s', $list[1], $rows, PREG_SET_ORDER);
        $found = [];
        foreach ($rows as $row) {
            $found[html_entity_decode($row[1], ENT_QUOTES)] = (int) str_replace(',', '', $row[2]);
        }

        return $found;
    }

    public function test_the_pages_say_the_same_numbers_as_the_files_of_the_drawing(): void
    {
        $this->seed([ContentSeeder::class, ConferenceSeeder::class, AtlasWorkSeeder::class, ResearcherSeeder::class]);
        $this->built();
        [$meta, $works] = [$this->file('meta'), $this->file('works')];
        $this->assertNotSame([], $meta['people']);
        $most = function (array $list, array $names, int $limit = 20): array {
            $found = [];
            foreach ($list as $place) {
                $found[$names[$place]] = ($found[$names[$place]] ?? 0) + 1;
            }
            ksort($found);
            arsort($found);

            return array_slice($found, 0, $limit, true);
        };
        $people = array_map(fn (array $one) => $one[0], $meta['people']);
        $names = ['themes' => array_map(fn (array $one) => $one[1], $meta['themes']), 'countries' => array_map(fn (array $one) => $one[1], $meta['countries'])];
        $seen = 0;

        foreach (['topics' => 10, 'themes' => 11, 'countries' => 13] as $kind => $field) {
            foreach ($meta[$kind] as $place => $one) {
                $here = array_values(array_filter($works, fn (array $work) => in_array($place, $work[$field], true)));
                $address = '/atlas/'.$kind.'/'.strtolower($one[0]);
                if ($here === [] && $kind !== 'topics') {
                    $this->get($address)->assertNotFound();

                    continue;
                }
                $html = $this->get($address)->assertOk()->getContent();
                $this->assertStringContainsString('<strong>'.count($here).' '.(count($here) === 1 ? 'work' : 'works').'</strong>', $html, $address);
                if ($here === []) {
                    continue;
                }
                $seen++;
                $reviewed = array_sum(array_column($here, 8));
                $this->assertStringContainsString($reviewed.' '.($reviewed === 1 ? 'is' : 'are').' reviewed.', $html, $address);
                $wanted = $most(array_merge(...array_column($here, 14)), $people, 1000);
                $named = $this->counts($html, 'Most works by');
                $this->assertSame($named, array_intersect_key(array_replace($named, $wanted), $named), $address);
                $this->assertSame(array_slice(array_values($wanted), 0, 10), array_values($named), $address);
                $this->assertEquals($most(array_filter(array_column($here, 12), fn ($method) => $method !== -1), array_column(array_map(fn ($key) => [Methods::label($key)], Methods::keys()), 0)), $this->counts($html, 'Methods'), $address);
                if ($kind !== 'topics') {
                    $this->assertEquals($most(array_merge(...array_column($here, 10)), array_map(Topics::short(...), Topics::keys())), $this->counts($html, 'Topics'), $address);
                }
                $own = $kind === 'topics' ? null : $names[$kind][$place];
                foreach (['themes' => [11, $kind === 'themes' ? 'Themes it is met with' : 'Themes'], 'countries' => [13, $kind === 'countries' ? 'Publishes with' : 'Countries']] as $other => [$column, $title]) {
                    $all = $most(array_merge(...array_column($here, $column)), $names[$other], 1000);
                    if ($other === $kind) {
                        unset($all[$own]);
                    }
                    $shown = $this->counts($html, $title);
                    $this->assertSame(array_slice(array_values($all), 0, 20), array_values($shown), $address.' '.$title);
                    $this->assertSame([], array_diff_assoc($shown, $all), $address.' '.$title);
                }
                $new = count(array_filter($here, fn (array $work) => $work[1] >= now()->utc()->year - 3));
                $this->assertStringContainsString('</strong>, '.(int) round($new / count($here) * 100).'% since '.(now()->utc()->year - 3).'.', $html, $address);
                // The most cited work stands first.
                $best = max(array_column($here, 6));
                preg_match('#<a class="x-item-title" href="[^"]*">(.*?)</a>#', $html, $first);
                $this->assertContains(html_entity_decode($first[1], ENT_QUOTES), array_column(array_filter($here, fn ($work) => $work[6] === $best), 0), $address);
            }
        }
        $this->assertGreaterThan(30, $seen);
    }

    public function test_hidden_works_and_private_people_neither_count_nor_show(): void
    {
        [$topic] = Topics::keys();
        $theme = Topics::themesOf($topic)[0];
        $shown = $this->person('Ada Example', 4);
        $few = $this->person('Bea Example', 3);
        $objected = $this->person('Cem Example', 5);
        foreach ([$shown, $few, $objected] as $person) {
            foreach ($person->publications as $work) {
                $work->setTopics([$topic]);
                $work->setThemes([$theme]);
                $work->setCountries(['DE']);
                $work->save();
            }
        }
        $objected->forceFill(['state' => Researcher::OBJECTED, 'objected_at' => now()])->save();
        $unclear = $this->publication(['title' => 'An unclear invented work'], ['review' => Publication::UNCLEAR, 'status' => Publication::HIDDEN]);
        $unclear->setTopics([$topic]);
        $unclear->setThemes([$theme]);
        $unclear->setCountries(['DE', 'FR']);
        $unclear->setPeople([$shown->id]);
        $unclear->save();

        foreach (['topics/'.$topic, 'themes/'.$theme, 'countries/de'] as $address) {
            $this->get('/atlas/'.$address)->assertOk()->assertSee('<strong>12 works</strong>', false)
                ->assertSee('Ada Example')->assertDontSee('Bea Example')->assertDontSee('Cem Example')->assertDontSee('An unclear invented work');
        }
        $this->assertTrue(People::isPublic($shown));
        // Only the hidden work has an author in France.
        $this->get('/atlas/countries/fr')->assertNotFound();
    }

    public function test_unknown_keys_and_pages_are_not_found_and_earlier_keys_lead_on(): void
    {
        foreach (['topics/nothing', 'themes/nothing', 'countries/zz', 'countries/DE', 'countries/de', 'topics', 'themes/'.Topics::themeKeys()[0]] as $address) {
            $this->get('/atlas/'.$address)->assertNotFound();
        }
        [$topic] = Topics::keys();
        $this->get('/atlas/topics/'.$topic)->assertOk()->assertSee('No work yet.');
        $this->get('/atlas/topics/'.$topic.'?page=2')->assertNotFound();
        $this->get('/atlas/topics/'.$topic.'?page=999999')->assertNotFound();
        $this->get('/atlas/topics/'.$topic.'?page[]=1')->assertOk();

        $this->assertNotSame([], Topics::earlierThemeKeys());
        foreach (Topics::earlierThemeKeys() as $earlier => $today) {
            $this->get('/atlas/themes/'.$earlier)->assertStatus(301)->assertRedirect(route('atlas.theme', $today));
        }
    }

    public function test_fifty_works_a_page_most_cited_first_abstracts_with_their_own_address(): void
    {
        [$topic] = Topics::keys();
        for ($i = 1; $i <= 52; $i++) {
            $this->publication(['title' => 'Invented work '.$i.'.'], ['citations' => $i])->setTopics([$topic]);
        }
        $abstract = ConferenceAbstract::factory()->create(['status' => ConferenceAbstract::PUBLISHED, 'title' => 'An invented abstract']);
        $abstract->setTopics([$topic]);
        $address = '/atlas/topics/'.$topic;

        $first = $this->get($address)->assertOk()->assertSee('<strong>53 works</strong>', false)->assertSeeInOrder(['Invented work 52.', 'Invented work 51.', 'Invented work 3.'])
            ->assertDontSee('Invented work 2.')->assertSee('<link rel="canonical" href="'.url($address).'">', false)->assertDontSee('rel="prev"', false)->getContent();
        $this->assertSame(50, substr_count($first, '<li class="x-item">'));
        $this->get($address.'?page=2')->assertOk()->assertSeeInOrder(['Invented work 2.', 'Invented work 1.', 'An invented abstract'])
            ->assertSee(route('conferences.abstract', [$abstract->conference->slug, $abstract->id]), false)
            ->assertSee('<link rel="canonical" href="'.url($address).'?page=2">', false)->assertSee('<a class="page-numbers" href="'.url($address).'" rel="prev">', false)->assertDontSee('rel="next"', false);
        $this->get($address.'?page=3')->assertNotFound();
    }

    public function test_the_gap_table_follows_the_rule_and_says_it_in_words(): void
    {
        [$a, $b] = Topics::keys();
        [$one, $two] = Methods::keys();
        // 20 and 20 on the straight, 2 and 20 across: an even mix would give much more than 2.
        foreach ([[$a, $one, 20], [$a, $two, 2], [$b, $two, 20], [$b, $one, 20]] as [$topic, $method, $times]) {
            foreach (Publication::factory()->count($times)->create() as $work) {
                $work->setTopics([$topic]);
                $work->setCountries($method === $one ? ['DE'] : ['KR']);
                $work->forceFill(['method' => $method])->save();
            }
        }
        // 22 works times 22 works of 62 = 7.8: not enough to call it a gap.
        $this->assertSame([], GapTable::by('method')->gaps());
        foreach (Publication::factory()->count(10)->create() as $work) {
            $work->setTopics([$b]);
            $work->forceFill(['method' => $two])->save();
        }
        // 22 times 32 of 72 = 9.8.
        $table = GapTable::by('method');
        $this->assertSame([['topic' => $a, 'column' => $two, 'works' => 2, 'even' => 10]], $table->gaps());
        $this->assertSame([$b, $a], array_slice(array_keys($table->cells), 0, 2));

        $html = $this->get('/atlas/gaps')->assertOk()->assertSee('studied '.Methods::phrase($two).': 2 works. An even mix would give about 10.')->getContent();
        $this->assertSame(1, substr_count($html, 'class="x-gap"'));
        $this->assertSame(20, substr_count($html, '<th scope="row">'));
        $this->assertSame(1 + count(Methods::keys()), substr_count($html, '<th scope="col">'));

        $countries = GapTable::by('country');
        $this->assertSame(['DE' => 'Germany', 'KR' => (string) Countries::label('KR')], $countries->columns);
        $this->assertSame(['DE' => 20, 'KR' => 2], $countries->cells[$a]);
        $this->get('/atlas/gaps?by=country')->assertOk()->assertSee('Topics by country');
        $this->get('/atlas/gaps?by=topic')->assertOk()->assertSee('No combination counts as a gap here.');
        // Nonsense shows the first table.
        $this->get('/atlas/gaps?by=nonsense')->assertOk()->assertSee('<link rel="canonical" href="'.route('atlas.gaps').'">', false);
        $this->get('/atlas/gaps?by[]=country')->assertOk();
    }

    public function test_a_pair_of_topics_is_one_gap_and_is_marked_twice(): void
    {
        [$a, $b, $c] = Topics::keys();
        foreach ([[[$a, $c], 32], [[$b, $c], 32], [[$a, $b], 1]] as [$topics, $times]) {
            foreach (Publication::factory()->count($times)->create() as $work) {
                $work->setTopics($topics);
            }
        }
        $gaps = GapTable::by('topic')->gaps();
        $this->assertSame([[$a, $b, 1]], array_map(fn (array $gap) => [$gap['topic'], $gap['column'], $gap['works']], $gaps));
        $html = $this->get('/atlas/gaps?by=topic')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'class="x-gap"'));
        $this->assertSame(20, substr_count($html, 'the same topic'));
    }

    public function test_every_page_has_one_heading_marks_the_menu_and_asks_little_of_the_database(): void
    {
        $this->seed([ContentSeeder::class, ConferenceSeeder::class, AtlasWorkSeeder::class, ResearcherSeeder::class]);
        $topic = (string) DB::table('work_topics')->join('publications', 'publications.id', '=', 'work_topics.work_id')->where('work_type', 'publication')->where('publications.review', Publication::REVIEWED)->value('work_topics.topic');
        $theme = (string) DB::table('work_themes')->join('publications', 'publications.id', '=', 'work_themes.work_id')->where('work_type', 'publication')->where('publications.review', Publication::REVIEWED)->value('work_themes.theme');
        $titles = [];
        foreach (['topics/'.$topic, 'themes/'.$theme, 'countries/de', 'gaps', 'gaps?by=country', 'gaps?by=topic'] as $address) {
            foreach ([null, User::factory()->create()] as $user) {
                $user ? $this->actingAs($user) : $this->app['auth']->forgetGuards();
                DB::flushQueryLog();
                DB::enableQueryLog();
                $html = $this->get('/atlas/'.$address)->assertOk()->getContent();
                $asked = count(DB::getQueryLog());
                DB::disableQueryLog();
                $this->assertLessThanOrEqual(12, $asked, $address);
                $this->assertSame(1, substr_count($html, '<h1'), $address);
                $this->assertSame(1, substr_count($html, 'rel="canonical"'), $address);
                $this->assertMatchesRegularExpression('#aria-current="page">Atlas</a>#', $html, $address);
                $this->assertStringNotContainsString('atlas.js', $html);
            }
            preg_match('#<title>(.*?)</title>#', $html, $title);
            $titles[] = $title[1].strstr($address, '?');
        }
        $this->assertSame($titles, array_unique($titles));
    }

    public function test_the_tables_of_the_gaps_say_the_same_as_the_files_and_know_no_hidden_work(): void
    {
        $codes = ['DE', 'US', 'KR', 'FR', 'GB', 'CN', 'BR', 'DK', 'SE', 'FI', 'NO', 'ES', 'IT', 'PL'];
        [$topics, $methods] = [Topics::keys(), Methods::keys()];
        foreach (Publication::factory()->count(420)->create() as $i => $work) {
            // Topic 0 goes with even methods and countries, topic 1 with odd ones, and the two hardly ever go together.
            $one = $i % 3;
            $work->setTopics($i % 40 === 0 ? [$topics[0], $topics[1]] : [$topics[$one], $topics[3 + $i % 2]]);
            $work->setCountries([$codes[($i * 2 + ($one === 1 ? 1 : 0)) % 14], $codes[$i % 5]]);
            $hidden = $i % 6 === 5;
            $work->forceFill(['method' => $methods[($i * 2 + ($one === 1 ? 1 : 0)) % 6]] + ($hidden ? ['review' => Publication::UNCLEAR, 'status' => Publication::HIDDEN] : []))->save();
            if ($hidden) {
                // Many of them, so that Japan would be the first column and this pair no gap.
                $work->setCountries(['JP']);
                $work->setTopics([$topics[0], $topics[1]]);
            }
        }
        $this->built();
        [$meta, $works] = [$this->file('meta'), $this->file('works')];
        $this->assertCount(350, $works);
        $this->assertCount(14, $meta['countries']);

        $columns = [
            'method' => [$methods, fn (array $work): array => $work[12] === -1 ? [] : [$work[12]]],
            'country' => [array_slice(array_column($meta['countries'], 0), 0, 12), fn (array $work): array => $work[13]],
            'topic' => [$topics, fn (array $work): array => $work[10]],
        ];
        foreach ($columns as $by => [$keys, $of]) {
            $wanted = array_fill_keys($topics, array_fill_keys($keys, 0));
            foreach ($works as $work) {
                foreach ($work[10] as $topic) {
                    foreach ($of($work) as $column) {
                        if (isset($keys[$column]) && ! ($by === 'topic' && $topic === $column)) {
                            $wanted[$topics[$topic]][$keys[$column]]++;
                        }
                    }
                }
            }
            $table = GapTable::by($by);
            $this->assertSame($keys, array_keys($table->columns), $by);
            $this->assertEquals($wanted, $table->cells, $by);
            $this->assertSame(collect($wanted)->map(fn (array $row) => array_sum($row))->sortDesc()->values()->all(), array_map(array_sum(...), array_values($table->cells)));

            $all = array_sum(array_map(array_sum(...), $wanted));
            $missing = [];
            foreach ($topics as $row => $topic) {
                foreach ($keys as $place => $column) {
                    $even = array_sum($wanted[$topic]) * array_sum(array_column($wanted, $column)) / $all;
                    if (($by !== 'topic' || $row < $place) && $even >= 8 && $wanted[$topic][$column] < $even / 2) {
                        $missing[$topic.' '.$column] = $even - $wanted[$topic][$column];
                    }
                }
            }
            $this->assertGreaterThan($by === 'topic' ? 0 : 1, count($missing), $by);
            arsort($missing);
            $this->assertSame(array_keys($missing), array_map(fn (array $gap) => $gap['topic'].' '.$gap['column'], $table->gaps()), $by);
            $this->get('/atlas/gaps?by='.$by)->assertOk()->assertDontSee('Japan');
        }
    }
}
