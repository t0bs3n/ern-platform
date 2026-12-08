<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Members\ActivationLink;
use App\Models\News;
use App\Models\Notice;
use App\Models\Page;
use App\Models\Publication;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** Gaps found by the test review of December 2026 (mutations that survived). */
class TestGapsReviewTest extends TestCase
{
    use RefreshDatabase;

    private const SCRIPT = '<script>alert(1)</script>';

    private function editor(): User
    {
        return User::factory()->withRoles(Role::Editor)->create();
    }

    public function test_the_admin_forms_open_for_an_editor(): void
    {
        $editor = $this->editor();
        $page = new Page(['title' => 'A page', 'body' => 'Text.']);
        $page->slug = 'a-page';
        $page->save();
        $person = TeamMember::create(['group' => 'board', 'name' => 'Placed Person', 'role_title' => 'Board Member', 'position' => 10]);
        $notice = new Notice(['kind' => 'Note', 'title' => 'A notice', 'body' => 'Text.', 'status' => Notice::DRAFT]);
        $notice->save();

        foreach (['/admin/content/pages/new', '/admin/content/pages/'.$page->id, '/admin/content/people/'.$person->id, '/admin/content/notices/'.$notice->id] as $address) {
            $this->actingAs($editor)->get($address)->assertOk()->assertSee('<form', false);
        }
    }

    public function test_titles_and_names_typed_by_people_are_escaped(): void
    {
        $editor = $this->editor();
        $news = new News(['title' => 'News '.self::SCRIPT, 'summary' => 'Short.', 'body' => 'Text.', 'status' => News::PUBLISHED]);
        $news->slug = 'news-script';
        $news->published_at = now()->subDay();
        $news->save();
        (new Notice(['kind' => 'Note', 'title' => 'Notice '.self::SCRIPT, 'body' => 'Text.', 'status' => Notice::DRAFT]))->save();
        $publication = Publication::factory()->create(['title' => 'Paper '.self::SCRIPT]);
        $member = User::factory()->create();
        DB::table('saved_publications')->insert(['user_id' => $member->id, 'publication_id' => $publication->id, 'created_at' => now()]);
        $listed = User::factory()->create(['first_name' => self::SCRIPT, 'institution' => 'Uni '.self::SCRIPT.' (example)', 'listed_in_directory' => true]);

        $pages = [
            [null, '/news/news-script'],
            [$editor, '/admin/content'],
            [$member, '/saved'],
            [$member, '/members/'.$listed->slug],
        ];
        foreach ($pages as [$user, $address]) {
            $response = $user ? $this->actingAs($user)->get($address) : $this->get($address);
            $response->assertOk();
            $this->assertStringNotContainsString(self::SCRIPT, (string) $response->getContent(), $address);
            $response->assertSee('&lt;script&gt;', false);
        }
    }

    public function test_the_activation_page_is_limited_per_internet_address(): void
    {
        $link = ActivationLink::for(User::factory()->withoutPassword()->create());
        for ($i = 1; $i <= 10; $i++) {
            $this->get($link)->assertOk();
        }

        $this->get($link)->assertTooManyRequests();
    }

    public function test_asking_for_a_new_e_mail_address_is_limited_to_five_an_hour(): void
    {
        Mail::fake();
        $member = User::factory()->create();
        for ($i = 1; $i <= 5; $i++) {
            $this->actingAs($member)->post('/members/profile/email', ['new_email' => 'new'.$i.'@example.test', 'current_password' => 'password']);
        }

        $this->actingAs($member)->post('/members/profile/email', ['new_email' => 'new6@example.test', 'current_password' => 'password'])->assertTooManyRequests();
    }

    public function test_download_my_data_is_limited_to_ten_a_minute(): void
    {
        $member = User::factory()->create();
        for ($i = 1; $i <= 10; $i++) {
            $this->actingAs($member)->get('/members/profile/data')->assertOk();
        }

        $this->actingAs($member)->get('/members/profile/data')->assertTooManyRequests();
    }

    public function test_the_scheduler_address_is_limited_to_ten_a_minute(): void
    {
        $token = str_repeat('t', 40);
        config(['ern.schedule_token' => $token]);
        Artisan::shouldReceive('call')->times(10)->with('schedule:run')->andReturn(0);
        for ($i = 1; $i <= 10; $i++) {
            $this->get('/system/run-schedule/'.$token)->assertNoContent();
        }

        $this->get('/system/run-schedule/'.$token)->assertTooManyRequests();
    }

    public function test_the_entry_editor_changes_only_the_fields_of_the_form(): void
    {
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        $entry = Publication::factory()->create(['source' => 'import', 'added_at' => null]);

        $this->actingAs($lead)->put('/admin/database/entries/'.$entry->id, [
            'type' => 'article', 'title' => 'A new title', 'authors' => 'Mori, K.', 'year' => 2024, 'venue' => 'Example Journal',
            'language' => 'en', 'source' => 'crossref', 'added_at' => '2000-01-01', 'status' => Publication::HIDDEN, 'slug' => 'other',
        ])->assertRedirect();

        $entry->refresh();
        $this->assertSame('A new title', $entry->title);
        $this->assertSame('import', $entry->source);
        $this->assertNull($entry->added_at);
        $this->assertSame(Publication::PUBLISHED, $entry->status);
        $this->assertNotSame('other', $entry->slug);
    }

    public function test_a_draft_notice_with_a_date_is_still_not_shown_to_members(): void
    {
        $notice = new Notice(['kind' => 'Note', 'title' => 'Secret draft notice', 'body' => 'Text.', 'status' => Notice::DRAFT]);
        $notice->published_at = now()->subDay();
        $notice->save();

        $this->actingAs(User::factory()->create())->get('/members')->assertOk()->assertDontSee('Secret draft notice');
    }

    public function test_the_mysql_run_really_uses_mysql(): void
    {
        // GitHub's MySQL run sets ERN_EXPECT_DB. If it ever fell back to SQLite, the MySQL-only
        // tests would silently skip instead of failing; this test fails instead.
        $expected = getenv('ERN_EXPECT_DB');
        if ($expected === false || $expected === '') {
            $this->assertNotSame('', DB::getDriverName());

            return;
        }
        $this->assertSame($expected, DB::getDriverName());

        $workflow = Yaml::parseFile(base_path('.github/workflows/check.yml'));
        $this->assertSame('mysql', $workflow['jobs']['mysql']['env']['DB_CONNECTION']);
    }

    public function test_the_mysql_job_sets_the_marker_and_phpunit_does_not_force_sqlite(): void
    {
        $workflow = Yaml::parseFile(base_path('.github/workflows/check.yml'));
        $this->assertSame('mysql', $workflow['jobs']['mysql']['env']['ERN_EXPECT_DB']);
        $this->assertSame('mysql', $workflow['jobs']['mysql']['env']['DB_CONNECTION']);
        $forced = simplexml_load_file(base_path('phpunit.xml'))->xpath('//env[@name="DB_CONNECTION"][@force="true"]');
        $this->assertSame([], $forced);
    }

    public function test_the_mariadb_run_really_uses_mariadb_10_11(): void
    {
        // R1-42: the MariaDB job sets ERN_EXPECT_DB_SERVER. If the service ever became MySQL, this fails.
        $expected = getenv('ERN_EXPECT_DB_SERVER');
        if ($expected === false || $expected === '') {
            $this->assertNotSame('', DB::getDriverName());

            return;
        }
        $this->assertSame('mariadb-10.11', $expected);
        $this->assertSame('mysql', DB::getDriverName());
        $version = (string) DB::selectOne('select version() as v')->v;
        $this->assertStringContainsStringIgnoringCase('mariadb', $version);
        $this->assertStringStartsWith('10.11.', preg_replace('/^5\.5\.5-/', '', $version));

        $job = Yaml::parseFile(base_path('.github/workflows/check.yml'))['jobs']['mariadb'];
        $this->assertSame('mysql', $job['env']['ERN_EXPECT_DB']);
        $this->assertSame('mariadb-10.11', $job['env']['ERN_EXPECT_DB_SERVER']);
    }
}
