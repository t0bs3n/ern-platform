<?php

namespace Tests\Feature\Logs;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\Event;
use App\Models\News;
use App\Models\Notice;
use App\Models\Page;
use App\Models\TeamMember;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R1-38: every save and delete in the Content and Conference tabs writes one line with ids and words only. */
class ContentLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ContentSeeder::class);
    }

    private function editor(): User
    {
        return User::factory()->withRoles(Role::Editor)->create();
    }

    private function page(string $slug = 'privacy'): Page
    {
        return Page::where('slug', $slug)->firstOrFail();
    }

    private function person(): TeamMember
    {
        return TeamMember::create(['group' => 'board', 'name' => 'Nora Test', 'role_title' => 'Board Member', 'position' => 10]);
    }

    private function notice(): Notice
    {
        return Notice::create(['kind' => 'General', 'title' => 'A notice', 'body' => 'Text.', 'status' => Notice::DRAFT]);
    }

    private function event(): Event
    {
        return Event::create(['title' => 'A meeting', 'kind' => 'Association', 'date' => '2027-03-01', 'timezone' => 'UTC']);
    }

    private function eventPayload(): array
    {
        return ['title' => 'A meeting', 'kind' => 'Association', 'date' => '2027-03-01', 'timezone' => 'UTC'];
    }

    private function conferencePayload(Conference $c): array
    {
        return [
            'theme' => 'A theme', 'place' => 'A place', 'mode' => 'Hybrid', 'start_date' => '2027-11-10',
            'end_date' => '2027-11-12', 'status' => 'upcoming',
        ];
    }

    private function onlyRow(): ContentLog
    {
        $this->assertSame(1, ContentLog::count());

        return ContentLog::sole();
    }

    public function test_saving_the_privacy_page_writes_a_content_log_row(): void
    {
        $editor = $this->editor();
        $page = $this->page('privacy');

        $this->actingAs($editor)->put('/admin/content/pages/'.$page->id, ['title' => 'Privacy policy', 'body' => 'New text.'])->assertRedirect('/admin/content');

        $row = $this->onlyRow();
        $this->assertSame(['page', 'edited', $editor->id, $page->id], [$row->kind, $row->action, $row->actor_id, $row->item_id]);
        $this->assertNotNull($row->created_at);
    }

    public function test_saving_the_imprint_writes_a_content_log_row(): void
    {
        $editor = $this->editor();
        $page = $this->page('imprint');

        $this->actingAs($editor)->put('/admin/content/pages/'.$page->id, ['title' => 'Imprint', 'body' => 'Who we are.'])->assertRedirect('/admin/content');

        $row = $this->onlyRow();
        $this->assertSame(['page', 'edited', $page->id], [$row->kind, $row->action, $row->item_id]);
    }

    /** @return array<string, array{string, string, string, string}> name => [kind, action, method, how] */
    public static function actions(): array
    {
        return [
            'page created' => ['page', 'created', 'post', 'page.store'],
            'page edited' => ['page', 'edited', 'put', 'page.update'],
            'news created' => ['news', 'created', 'post', 'news.store'],
            'news edited' => ['news', 'edited', 'put', 'news.update'],
            'person created' => ['person', 'created', 'post', 'person.store'],
            'person edited' => ['person', 'edited', 'put', 'person.update'],
            'person deleted' => ['person', 'deleted', 'delete', 'person.destroy'],
            'notice created' => ['notice', 'created', 'post', 'notice.store'],
            'notice edited' => ['notice', 'edited', 'put', 'notice.update'],
            'notice deleted' => ['notice', 'deleted', 'delete', 'notice.destroy'],
            'event created' => ['event', 'created', 'post', 'event.store'],
            'event edited' => ['event', 'edited', 'put', 'event.update'],
            'event deleted' => ['event', 'deleted', 'delete', 'event.destroy'],
            'conference edited' => ['conference', 'edited', 'put', 'conference.update'],
        ];
    }

    #[DataProvider('actions')]
    public function test_each_content_and_conference_save_or_delete_writes_one_row(string $kind, string $action, string $method, string $how): void
    {
        $user = $kind === 'conference'
            ? User::factory()->withRoles(Role::ConferenceTeam)->create()
            : $this->editor();
        $conference = Conference::firstOrFail();
        $news = new News(['title' => 'A post', 'summary' => 'Short.', 'body' => 'Text.', 'status' => News::DRAFT]);
        $news->slug = 'a-post';
        $news->save();
        $page = $this->page('code-of-conduct');
        $person = $this->person();
        $notice = $this->notice();
        $event = $this->event();

        [$url, $payload, $itemId] = match ($how) {
            'page.store' => ['/admin/content/pages', ['title' => 'New page', 'body' => 'Text.', 'slug' => 'new-page'], null],
            'page.update' => ['/admin/content/pages/'.$page->id, ['title' => 'Changed', 'body' => 'Text.'], $page->id],
            'news.store' => ['/admin/content/news', ['title' => 'Another', 'summary' => 'x', 'body' => 'Text.', 'status' => News::DRAFT], null],
            'news.update' => ['/admin/content/news/'.$news->id, ['title' => 'A post', 'summary' => 'x', 'body' => 'Changed.', 'status' => News::DRAFT], $news->id],
            'person.store' => ['/admin/content/people', ['group' => 'board', 'name' => 'Sam Test', 'role_title' => 'Member'], null],
            'person.update' => ['/admin/content/people/'.$person->id, ['group' => 'board', 'name' => 'Nora Test', 'role_title' => 'Chair'], $person->id],
            'person.destroy' => ['/admin/content/people/'.$person->id, [], $person->id],
            'notice.store' => ['/admin/content/notices', ['kind' => 'General', 'title' => 'New notice', 'body' => 'Text.', 'status' => Notice::DRAFT], null],
            'notice.update' => ['/admin/content/notices/'.$notice->id, ['kind' => 'General', 'title' => 'Changed', 'body' => 'Text.', 'status' => Notice::DRAFT], $notice->id],
            'notice.destroy' => ['/admin/content/notices/'.$notice->id, [], $notice->id],
            'event.store' => ['/admin/content/events', $this->eventPayload(), null],
            'event.update' => ['/admin/content/events/'.$event->id, $this->eventPayload(), $event->id],
            'event.destroy' => ['/admin/content/events/'.$event->id, [], $event->id],
            'conference.update' => ['/admin/conference/'.$conference->slug, $this->conferencePayload($conference), $conference->id],
        };

        $this->actingAs($user)->{$method}($url, $payload)->assertSessionHasNoErrors()->assertRedirect();

        $row = $this->onlyRow();
        $this->assertSame([$kind, $action, $user->id], [$row->kind, $row->action, $row->actor_id]);
        if ($itemId !== null) {
            $this->assertSame($itemId, $row->item_id);
        } else {
            $this->assertGreaterThan(0, $row->item_id);
        }
    }

    public function test_a_preview_writes_no_row(): void
    {
        $editor = $this->editor();
        $page = $this->page();

        $this->actingAs($editor)->put('/admin/content/pages/'.$page->id, ['title' => 'Privacy policy', 'body' => 'Draft.', 'preview' => '1'])->assertOk();
        $this->actingAs($editor)->post('/admin/content/news', ['title' => 'A post', 'summary' => 'x', 'body' => 'Text.', 'status' => News::DRAFT, 'preview' => '1'])->assertOk();

        $this->assertDatabaseCount('content_log', 0);
    }

    public function test_a_failed_validation_writes_no_row(): void
    {
        $editor = $this->editor();
        $page = $this->page();

        $this->actingAs($editor)->put('/admin/content/pages/'.$page->id, ['title' => '', 'body' => ''])->assertSessionHasErrors();
        $this->actingAs($editor)->post('/admin/content/people', [])->assertSessionHasErrors();

        $this->assertDatabaseCount('content_log', 0);
    }

    public function test_a_member_and_a_wrong_team_role_write_no_row(): void
    {
        $page = $this->page();

        $this->actingAs(User::factory()->create())->put('/admin/content/pages/'.$page->id, ['title' => 'X', 'body' => 'Y'])->assertForbidden();
        $this->actingAs(User::factory()->withRoles(Role::Reviewer)->create())
            ->put('/admin/conference/'.Conference::firstOrFail()->slug, $this->conferencePayload(Conference::firstOrFail()))->assertForbidden();

        $this->assertDatabaseCount('content_log', 0);
    }

    public function test_a_deleted_item_keeps_its_line(): void
    {
        $editor = $this->editor();
        $person = $this->person();
        $id = $person->id;

        $this->actingAs($editor)->delete('/admin/content/people/'.$id)->assertRedirect();

        $this->assertDatabaseMissing('team_members', ['id' => $id]);
        $this->assertDatabaseHas('content_log', ['kind' => 'person', 'action' => 'deleted', 'item_id' => $id, 'actor_id' => $editor->id]);
    }
}
