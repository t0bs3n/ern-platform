<?php

namespace Tests\Feature\Atlas;

use App\Atlas\Objection;
use App\Atlas\People;
use App\Atlas\Topics;
use App\Enums\Role;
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
use Illuminate\Testing\TestResponse;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-23: the people of the atlas as plain pages. */
class AtlasPeoplePagesTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /** The page without what is new in every answer. */
    private function same(TestResponse $answer): string
    {
        return (string) preg_replace('/(name="_token" value="|<meta name="csrf-token" content=")[^"]*/', '$1', (string) $answer->getContent());
    }

    /** Two people who wrote four works together, all under one topic. @return array{Researcher, Researcher} */
    private function pair(): array
    {
        $a = Researcher::factory()->create(['name' => 'Ada Example', 'family_name' => 'Example']);
        $b = Researcher::factory()->create(['name' => 'Bo Sample', 'family_name' => 'Sample']);
        for ($i = 1; $i <= 4; $i++) {
            $work = $this->publication(['title' => 'Joint invented work '.$i, 'authors' => 'Example, A., & Sample, B.']);
            $work->setPeople([$a->id, $b->id]);
            $work->setTopics([Topics::keys()[0]]);
        }

        return [$a, $b];
    }

    public function test_a_person_has_a_page_from_four_public_works_on(): void
    {
        $three = $this->person('Cem Example', 3);
        $four = $this->person('Dana Example', 4);
        $this->get('/atlas/people/'.$three->slug)->assertNotFound();
        $this->get('/atlas/people/'.$four->slug)->assertOk()->assertSee('<h1>Dana Example</h1>', false)->assertSee('<strong>4 works</strong>', false)
            ->assertSee('University of Harbor Lights (example)')->assertSee('The number of works says nothing about quality. People with the same name can be mixed up.')
            ->assertSee(route('atlas').'#person-'.$four->slug, false);
        $this->get('/atlas/people')->assertOk()->assertSee('Dana Example')->assertDontSee('Cem Example');
    }

    public function test_unknown_held_objected_and_below_four_answer_the_same_404(): void
    {
        $held = $this->person('Ada Held', 5);
        $held->forceFill(['state' => Researcher::HELD])->save();
        $gone = $this->person('Bo Gone', 5);
        $gone->forceFill(['state' => Researcher::OBJECTED, 'objected_at' => now()])->save();
        $few = $this->person('Cem Few', 3);
        $shown = $this->person('Dana Shown', 4);

        $unknown = $this->same($this->get('/atlas/people/nobody-at-all')->assertNotFound());
        foreach ([$held->slug, $gone->slug, $few->slug] as $slug) {
            $this->assertSame($unknown, $this->same($this->get('/atlas/people/'.$slug)->assertNotFound()), $slug);
        }
        $this->get('/atlas/people/'.strtoupper($shown->slug))->assertNotFound();
        // The route refuses capitals already. MariaDB would not tell them apart.
        $this->assertNull(People::find(strtoupper($shown->slug)));
        $this->get('/atlas/people/'.$shown->slug)->assertOk();
    }

    public function test_an_objector_is_gone_everywhere_while_the_works_stay(): void
    {
        [$a, $b] = $this->pair();
        $this->get('/atlas/people/'.$a->slug)->assertOk()->assertSee(route('atlas.person', $b->slug), false)->assertSee('Bo Sample');
        $this->get('/atlas/people/'.$b->slug)->assertOk();

        Objection::store($b);

        $this->get('/atlas/people/'.$b->slug)->assertNotFound();
        $html = $this->get('/atlas/people/'.$a->slug)->assertOk()->assertDontSee('Bo Sample')->assertDontSee($b->slug)->assertDontSee('Publishes with')
            // The works stay, with the name in the citation.
            ->assertSee('Joint invented work 4')->getContent();
        $this->assertSame(4, substr_count($html, 'class="x-item-title"'));
        foreach (['/atlas/people', '/atlas/people?letter=e', '/atlas/topics/'.Topics::keys()[0]] as $address) {
            $this->get($address)->assertOk()->assertSee('Ada Example')->assertDontSee('Bo Sample')->assertDontSee($b->slug);
        }
        // The letter is empty now.
        $this->get('/atlas/people')->assertDontSee('letter=s', false)->assertSee('letter=e', false);
        // The search answers as for an invented name.
        $answer = fn (string $q) => str_replace($q, '', $this->same($this->get('/atlas/people?q='.$q)->assertOk()->assertSee('Nobody found. Only people with at least four works in the atlas are listed here.')));
        $this->assertSame($answer('Nobodyknows'), $answer('Sample'));
    }

    public function test_hidden_works_and_drafts_neither_count_nor_show(): void
    {
        $person = $this->person('Ada Example', 4);
        $this->publication(['title' => 'Hidden invented work'], ['review' => Publication::UNCLEAR, 'status' => Publication::HIDDEN])->setPeople([$person->id]);
        ConferenceAbstract::factory()->create(['title' => 'Draft of an invented abstract', 'status' => ConferenceAbstract::DRAFT])->setPeople([$person->id]);
        ConferenceAbstract::factory()->create(['title' => 'Public invented abstract', 'status' => ConferenceAbstract::PUBLISHED])->setPeople([$person->id]);

        $this->get('/atlas/people/'.$person->slug)->assertOk()->assertSee('<strong>5 works</strong>', false)->assertSee('Public invented abstract')
            ->assertDontSee('Hidden invented work')->assertDontSee('Draft of an invented abstract');
    }

    public function test_the_pages_say_the_same_numbers_as_the_files(): void
    {
        $this->seed([ContentSeeder::class, ConferenceSeeder::class, AtlasWorkSeeder::class, ResearcherSeeder::class]);
        $this->built();
        [$meta, $works] = [$this->file('meta'), $this->file('works')];
        $this->assertGreaterThan(3, count($meta['people']));
        $list = $this->get('/atlas/people')->assertOk()->getContent();
        $this->assertSame(count($meta['people']), substr_count($list, '<li><a href="'.url('/atlas/people').'/'));

        foreach ($meta['people'] as $place => $person) {
            $own = array_filter($works, fn (array $work) => in_array($place, $work[14], true));
            $html = $this->get('/atlas/people/'.$person[4])->assertOk()->assertSee('<strong>'.count($own).' works</strong>', false)->getContent();
            $with = $topics = [];
            foreach ($own as $work) {
                foreach ($work[14] as $other) {
                    $with[$other] = ($with[$other] ?? 0) + 1;
                }
                foreach ($work[10] as $topic) {
                    $topics[$topic] = ($topics[$topic] ?? 0) + 1;
                }
            }
            unset($with[$place]);
            $this->assertSame(min(20, count($with)), substr_count($html, ' together</span>'), $person[4]);
            foreach (count($with) <= 20 ? $with : [] as $other => $times) {
                $this->assertMatchesRegularExpression('#/atlas/people/'.$meta['people'][$other][4].'">.*?</a><span class="x-muted">'.$times.'<span class="x-vh"> works? together#', $html);
            }
            foreach ($topics as $topic => $times) {
                $this->assertMatchesRegularExpression('#/atlas/topics/'.Topics::keys()[$topic].'">[^<]*</a><span class="x-muted">'.$times.'<#', $html);
            }
        }
    }

    public function test_every_answer_says_noindex_also_on_live(): void
    {
        $person = $this->person('Ada Example', 4);
        $addresses = ['/atlas/people' => 200, '/atlas/people?q=ada' => 200, '/atlas/people?page=9' => 404, '/atlas/people/'.$person->slug => 200, '/atlas/people/nobody' => 404];
        foreach ($addresses as $address => $status) {
            $this->get($address)->assertStatus($status)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        $this->app->instance('env', 'production');
        foreach ($addresses as $address => $status) {
            $this->get($address)->assertStatus($status)->assertHeader('X-Robots-Tag', 'noindex');
        }
        $this->post('/atlas/people')->assertHeader('X-Robots-Tag', 'noindex');
        // The pages of the topics may be found.
        $this->get('/atlas/topics/'.Topics::keys()[0])->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $this->assertStringNotContainsString('atlas/people', (string) @file_get_contents(public_path('robots.txt')));
    }

    public function test_everybody_sees_the_same_and_nothing_that_is_not_public(): void
    {
        $person = $this->person('Ada Example', 4);
        $person->forceFill(['orcid' => '0000-0002-1825-0097', 'literature_key' => 'inventedkey77'])->save();
        User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Example', 'email' => 'ada@example.test']);

        foreach ([null, User::factory()->create(), User::factory()->withRoles(Role::Admin)->create()] as $user) {
            foreach (['/atlas/people', '/atlas/people/'.$person->slug] as $address) {
                $html = ($user ? $this->actingAs($user) : $this)->get($address)->assertOk()->getContent();
                preg_match('#<main.*?</main>#s', $html, $main);
                $seen[$address][] = $main[0];
                foreach (['0000-0002-1825-0097', 'inventedkey77', 'ada@example.test', $person->fresh()->match_name, 'og:title'] as $hidden) {
                    $this->assertStringNotContainsString($hidden, $html);
                }
            }
        }
        // Members see their own line on the page of a person (R9-25, ThisIsMeTest). The rest is the same for all.
        foreach ($seen as $pages) {
            $pages = array_map(fn (string $page) => preg_replace('#\s*<p><a [^>]*>This is me</a></p>#', '', $page), $pages);
            $this->assertCount(1, array_unique($pages));
        }
    }

    public function test_the_session_does_not_say_whose_page_somebody_opened(): void
    {
        $person = $this->person('Ada Example', 4);
        $this->get('/atlas')->assertOk();
        foreach (['/atlas/people?q=ada', '/atlas/people/'.$person->slug, '/atlas/people/nobody'] as $address) {
            $this->withSession(['url.intended' => url($address)])->get($address);
            $this->assertStringNotContainsString('atlas/people', json_encode(session()->all(), JSON_UNESCAPED_SLASHES), $address);
            $this->assertSame(url('/atlas'), session('_previous.url'));
        }
    }

    public function test_a_to_z_by_family_name_with_particles_accents_and_other_scripts(): void
    {
        foreach (['Zoe Example' => 'Example', 'Jan van der Test' => 'van der Test', 'Örjan Ångström Invented' => 'Ångström Invented', '山田 太郎' => '山田'] as $name => $family) {
            Researcher::factory()->withWorks(4)->create(['name' => $name, 'family_name' => $family]);
        }
        $this->assertSame(4, People::public()->count());
        $this->get('/atlas/people')->assertSeeInOrder(['Örjan Ångström Invented', 'Zoe Example', 'Jan van der Test']);
        foreach (['a' => 'Örjan', 'e' => 'Zoe', 't' => 'Jan van', 'T' => 'Jan van', 'other' => '山田'] as $letter => $name) {
            $html = $this->get('/atlas/people?letter='.$letter)->assertOk()->assertSee($name)->getContent();
            $this->assertSame(1, substr_count($html, '<li><a href="'.url('/atlas/people').'/'), $letter);
        }
        // A letter without people, or no letter at all, shows everybody.
        foreach (['b', '7', 'nonsense', '%25'] as $letter) {
            $this->assertSame(4, substr_count($this->get('/atlas/people?letter='.$letter)->assertOk()->getContent(), ' works</span></li>'), $letter);
        }
        // The server finds "orjan" too, SQLite does not: only the family name is stored without accents.
        foreach (['angstrom', 'ANGSTROM', 'Örjan', 'Örjan Ångström'] as $q) {
            $this->get('/atlas/people?q='.urlencode($q))->assertOk()->assertSee('Örjan Ångström Invented');
        }
    }

    public function test_a_hundred_a_page_and_404_after_the_last(): void
    {
        $works = Publication::factory()->count(4)->create();
        $people = Researcher::factory()->count(101)->sequence(fn ($at) => ['name' => 'Ada Person'.sprintf('%03d', $at->index), 'family_name' => 'Person'.sprintf('%03d', $at->index)])->create();
        foreach ($works as $work) {
            DB::table('work_researchers')->insert($people->map(fn ($one, $at) => ['work_type' => 'publication', 'work_id' => $work->id, 'researcher_id' => $one->id, 'position' => $at + 1])->all());
        }
        $first = $this->get('/atlas/people?q=ada')->assertOk()->assertSee('Person099')->assertDontSee('Person100')->getContent();
        $this->assertStringContainsString('q=ada&amp;page=2', $first);
        $this->get('/atlas/people?q=ada&page=2')->assertOk()->assertSee('Person100')->assertDontSee('Person099');
        $this->get('/atlas/people?q=ada&page=3')->assertNotFound();
        $this->assertStringContainsString('letter=p&amp;page=2', $this->get('/atlas/people?letter=p')->assertOk()->getContent());
        // At most twenty co-authors, and no word about the others.
        $this->assertSame(20, substr_count($this->get('/atlas/people/'.$people[0]->slug)->assertOk()->getContent(), ' together</span>'));
    }

    public function test_odd_input_does_no_harm(): void
    {
        $this->person('Ada Example', 4);
        $this->get('/atlas/people?q[]=ada&letter[]=a&page[]=2')->assertOk()->assertSee('Ada Example');
        $this->get('/atlas/people?q=%25')->assertOk()->assertSee('Nobody found');
        $this->get('/atlas/people?q=_')->assertOk()->assertSee('Nobody found');
        $this->get('/atlas/people?q='.urlencode('"><script>alert(1)</script>'))->assertOk()->assertDontSee('<script>alert', false);
        $this->get('/atlas/people?q='.str_repeat('a', 5000))->assertOk();
        $this->get('/atlas/people?q=%FF%FE')->assertStatus(400);
    }

    public function test_every_page_has_one_heading_marks_the_menu_and_asks_little_of_the_database(): void
    {
        [$a] = $this->pair();
        $this->actingAs(User::factory()->create());
        foreach (['/atlas/people', '/atlas/people?q=ada&letter=e', '/atlas/people/'.$a->slug] as $address) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $html = $this->get($address)->assertOk()->getContent();
            $asked = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertLessThanOrEqual(12, $asked, $address);
            $this->assertSame(1, substr_count($html, '<h1'), $address);
            $this->assertMatchesRegularExpression('#aria-current="page">Atlas</a>#', $html, $address);
        }
    }

    public function test_another_page_to_return_to_after_sign_in_is_kept(): void
    {
        $this->withSession(['url.intended' => url('/members/profile')])->get('/atlas/people')->assertOk()->assertSessionHas('url.intended', url('/members/profile'));
    }
}
