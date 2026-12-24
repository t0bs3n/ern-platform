<?php

namespace Tests\Feature\Atlas;

use App\Atlas\Countries;
use App\Atlas\FixedList;
use App\Atlas\Methods;
use App\Atlas\Topics;
use Tests\TestCase;

/** R9-01: the topics, themes, methods and countries of the atlas. */
class FixedListsTest extends TestCase
{
    public function test_there_are_20_topics_179_themes_and_7_methods(): void
    {
        $this->assertCount(20, Topics::keys());
        $this->assertCount(179, Topics::themeKeys());
        $this->assertCount(7, Methods::keys());
        $this->assertCount(20, array_filter(Topics::themeKeys(), fn (string $key) => Topics::topicOfTheme($key) === null));
    }

    /** The keys are stored in the database and in shared addresses. A changed key must break this test. */
    public function test_the_keys_of_topics_and_methods_are_these(): void
    {
        $this->assertSame([
            'is-it-a-sport', 'health-and-exercise', 'mental-health', 'disorder-and-gambling', 'cognition-and-performance', 'teams-and-coaching',
            'audiences-and-streaming', 'marketing-and-sponsors', 'business-and-economics', 'law-and-regulation', 'integrity', 'governance-and-politics',
            'gender-and-inclusion', 'toxicity', 'education', 'careers-and-work', 'analytics-and-ai', 'technology-and-design', 'community-and-culture', 'events-and-places',
        ], Topics::keys());
        // The 179 theme keys, sorted. After adding a theme on purpose, put the new value here. Never after renaming a key.
        $themes = Topics::themeKeys();
        sort($themes, SORT_STRING);
        $this->assertSame('3cf31454972690416ccb80942b19343581cc13343c71a0352d8f733e5d48d4a3', hash('sha256', implode("\n", $themes)));
        $this->assertSame(['survey', 'qualitative', 'conceptual', 'experiment', 'machine-learning', 'review', 'system-design'], Methods::keys());
    }

    public function test_every_key_is_unique_and_fits_its_column(): void
    {
        $list = FixedList::read('topics.json');
        $themes = array_merge(...array_column($list['topics'], 'themes'), ...[$list['themes_without_topic']]);
        foreach ([[array_column($list['topics'], 'key'), 40], [array_column($themes, 'key'), 60], [array_column($list['methods'], 'key'), 20]] as [$keys, $length]) {
            $this->assertSame($keys, array_values(array_unique($keys)));
            foreach ($keys as $key) {
                $this->assertMatchesRegularExpression('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $key);
                $this->assertLessThanOrEqual($length, strlen($key), $key);
            }
        }
    }

    public function test_labels_and_themes_belong_together(): void
    {
        $this->assertSame('Mental health, stress and well-being', Topics::label('mental-health'));
        $this->assertSame('Mental health', Topics::short('mental-health'));
        $this->assertSame('Stress, burnout, anxiety and what helps players to cope.', Topics::about('mental-health'));
        $this->assertContains('burnout', Topics::themesOf('mental-health'));
        $this->assertSame('mental-health', Topics::topicOfTheme('burnout'));
        $this->assertSame('Burnout', Topics::themeLabel('burnout'));
        $this->assertNull(Topics::topicOfTheme('dota-2'));
        $this->assertTrue(Topics::themeExists('dota-2'));
        $this->assertSame('with surveys', Methods::phrase('survey'));
        foreach (Topics::keys() as $key) {
            $this->assertNotSame([], Topics::themesOf($key), $key);
            $this->assertNotEmpty(Topics::about($key), $key);
        }
    }

    public function test_unknown_keys_are_answered_with_nothing(): void
    {
        $this->assertFalse(Topics::exists('Mental health'));
        $this->assertNull(Topics::label('nothing'));
        $this->assertSame([], Topics::themesOf('nothing'));
        $this->assertFalse(Topics::themeExists('nothing'));
        $this->assertFalse(Methods::exists('nothing'));
        $this->assertNull(Countries::label('de'));
        $this->assertNull(Countries::place('XX'));
    }

    public function test_the_six_earlier_topics_cover_all_new_ones(): void
    {
        $this->assertSame(['Business and management', 'Health and performance', 'Law and governance', 'Media and culture', 'Methods and foundations', 'Psychology'], array_keys(Topics::EARLIER));
        $this->assertEqualsCanonicalizing(Topics::keys(), array_values(array_unique(array_merge(...array_values(Topics::EARLIER)))));
        $this->assertSame(['law-and-regulation', 'integrity', 'governance-and-politics'], Topics::ofEarlier('Law and governance'));
        $this->assertSame([], Topics::ofEarlier('mental-health'));
    }

    public function test_the_names_are_in_us_spelling_and_the_old_keys_still_lead_to_the_themes(): void
    {
        $names = json_encode(array_map(fn (string $key) => Topics::themeLabel($key), Topics::themeKeys())).json_encode(array_map(fn (string $key) => Topics::label($key).Topics::about($key).Topics::short($key), Topics::keys()))
            .json_encode(array_map(fn (string $key) => Methods::label($key).Methods::short($key).Methods::phrase($key), Methods::keys()));
        $this->assertDoesNotMatchRegularExpression('/behaviour|organisation|labour|professionalis|visualis|programme|recognis|colour|centre|localis/i', $names);

        foreach ([
            'sedentary-behaviour' => 'sedentary-behavior', 'consumer-behaviour' => 'consumer-behavior', 'toxic-behaviour' => 'toxic-behavior',
            'teams-and-organisations-as-firms' => 'teams-and-organizations-as-firms', 'prize-money-and-labour-markets' => 'prize-money-and-labor-markets',
            'labour-and-working-conditions' => 'labor-and-working-conditions', 'professionalisation' => 'professionalization',
            'visualisation-and-dashboards' => 'visualization-and-dashboards',
        ] as $old => $new) {
            $this->assertSame($new, Topics::themeByEarlierKey($old));
            $this->assertTrue(Topics::themeExists($new));
        }
        $this->assertNull(Topics::themeByEarlierKey('burnout'));
    }

    public function test_every_country_has_a_place_on_the_map_of_about_us(): void
    {
        $map = FixedList::read('map.json');
        $this->assertCount(249, Countries::codes());
        foreach (Countries::codes() as $code) {
            $this->assertMatchesRegularExpression('/\A[A-Z]{2}\z/', $code);
            [$x, $y] = Countries::place($code);
            $this->assertTrue($x > 0 && $x < 1000 && $y > 0 && $y < 470, $code);
        }
        $this->assertSame('Germany', Countries::label('DE'));
        foreach (['DE' => [523.6, 83.3], 'US' => [253.6, 119.9], 'AU' => [858.2, 356.6], 'BR' => [352.9, 302.4], 'JP' => [847.9, 130.9]] as $code => $place) {
            $this->assertEqualsWithDelta($place, Countries::place($code), 1.0, $code);
        }

        // The dots are the ones of the picture on About Us.
        preg_match_all('/cx="([\d.]+)" cy="([\d.]+)"/', file_get_contents(public_path('img/members.svg')), $found, PREG_SET_ORDER);
        $sort = fn (array $dots) => collect($dots)->map(fn (array $dot) => (float) $dot[0].'/'.(float) $dot[1])->sort()->values()->all();
        $this->assertSame($sort(array_map(fn (array $dot) => [$dot[1], $dot[2]], $found)), $sort($map['dots']));
    }

    public function test_the_files_hold_no_person(): void
    {
        $this->assertSame(['topics', 'themes_without_topic', 'methods'], array_keys(FixedList::read('topics.json')));
        $this->assertSame(['layouts', 'map', 'countries', 'dots'], array_keys(FixedList::read('map.json')));
        foreach (FixedList::read('map.json')['layouts'] as $layout) {
            $this->assertSame(Topics::keys(), array_keys($layout['topics']));
        }
    }
}
