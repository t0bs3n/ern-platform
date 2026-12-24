<?php

namespace Tests\Feature;

use App\Database\SavedLibrary;
use App\Enums\Role;
use App\Models\News;
use App\Models\Publication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Logic findings of the in-depth review of December 2026. */
class CorrectnessReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_event_link_longer_than_its_column_is_refused_not_crashed(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->post('/admin/content/events', [
            'title' => 'Long link', 'kind' => 'Association', 'date' => '2027-01-02', 'timezone' => 'UTC',
            'link' => 'https://example.test/'.str_repeat('a', 240),
        ])->assertSessionHasErrors('link');
    }

    public function test_correcting_only_the_capitals_of_a_name_keeps_the_address(): void
    {
        $member = User::factory()->create(['first_name' => 'maja', 'last_name' => 'lindqvist', 'slug' => 'maja-lindqvist']);
        $details = ['institution' => 'Nordic University (example)', 'country' => 'Sweden', 'career_stage' => 'PhD student'];

        $this->actingAs($member)->put('/members/profile', ['first_name' => 'Maja', 'last_name' => 'Lindqvist'] + $details);
        $this->assertSame('maja-lindqvist', $member->refresh()->slug);

        $this->actingAs($member)->put('/members/profile', ['first_name' => 'Maja', 'last_name' => 'Berg'] + $details);
        $this->assertMatchesRegularExpression('/\Amaja-berg-[a-z0-9]{6}\z/', $member->refresh()->slug);
    }

    public function test_the_directory_topic_matches_whole_tags_only(): void
    {
        $viewer = User::factory()->create();
        User::factory()->create(['last_name' => 'Alphaquist', 'listed_in_directory' => true, 'interests' => 'AI, Esports psychology']);
        User::factory()->create(['last_name' => 'Bravoquist', 'listed_in_directory' => true, 'interests' => 'Brain training,Coaching']);
        User::factory()->create(['last_name' => 'Charliequist', 'listed_in_directory' => true, 'interests' => 'Coaching,AI']);
        User::factory()->create(['last_name' => 'Deltaquist', 'listed_in_directory' => true, 'interests' => "Coaching ,  ai\n, Games"]);

        $this->actingAs($viewer)->get('/members/directory?topic=AI')->assertOk()
            ->assertSee('Alphaquist')->assertSee('Charliequist')->assertSee('Deltaquist')->assertDontSee('Bravoquist');

        // LIKE's own special characters are plain text here.
        foreach (['%', '_'] as $topic) {
            $this->actingAs($viewer)->get('/members/directory?topic='.urlencode($topic))->assertOk()->assertDontSee('Alphaquist');
        }
    }

    public function test_saving_a_news_post_on_the_same_day_keeps_its_time(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $news = new News(['title' => 'A post', 'summary' => 'Short.', 'body' => 'Text.', 'status' => News::PUBLISHED]);
        $news->slug = News::uniqueSlug($news->title);
        $news->published_at = Carbon::parse('2026-11-20 15:30:00');
        $news->save();

        $this->actingAs($editor)->put('/admin/content/news/'.$news->id, [
            'title' => 'A corrected title', 'summary' => $news->summary, 'body' => $news->body,
            'status' => News::PUBLISHED, 'published_at' => '2026-11-20',
        ])->assertRedirect();

        $this->assertSame('2026-11-20 15:30:00', $news->refresh()->published_at->format('Y-m-d H:i:s'));
    }

    public function test_a_control_character_in_the_search_does_not_break_the_feed(): void
    {
        $xml = $this->get('/feed/database.xml?q=a%01b')->assertOk()->getContent();

        $this->assertNotFalse(simplexml_load_string((string) $xml), 'The feed must stay valid XML.');
    }

    public function test_the_feed_title_names_the_language_filter(): void
    {
        $this->assertStringContainsString('in German', (string) $this->get('/feed/database.xml?lang=de')->getContent());
    }

    public function test_hidden_saved_entries_do_not_fill_the_library(): void
    {
        $member = User::factory()->create();
        $hidden = Publication::factory()->hidden()->create();
        $visible = Publication::factory()->create();
        // 500 hidden entries saved: the limit, but none of them can be seen or removed on the page.
        $ids = [$hidden->id];
        for ($i = 1; $i < SavedLibrary::LIMIT; $i++) {
            $ids[] = DB::table('publications')->insertGetId(['type' => 'article', 'title' => 'Hidden '.$i, 'authors' => 'Mori, K.', 'year' => 2020,
                'venue' => 'X', 'language' => 'en', 'slug' => 'hidden-'.$i, 'status' => Publication::HIDDEN, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('saved_publications')->insert(array_map(fn ($id) => ['user_id' => $member->id, 'publication_id' => $id, 'created_at' => now()], $ids));

        $this->assertSame('added', app(SavedLibrary::class)->add($member, $visible));
    }
}
