<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Event;
use App\Models\LectureSeries;
use App\Models\News;
use App\Models\ReadingList;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** R1-81: input that no browser sends is refused in plain words and never crashes a page. */
class BrokenInputTest extends TestCase
{
    use RefreshDatabase;

    private const BROKEN = "a\xC3\x28\xFF";

    public function test_bytes_that_are_no_text_are_refused(): void
    {
        $this->get('/database?q=%FF%FE')->assertStatus(400)->assertSee('The page could not read what was sent.')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->get('/database?%FF=1')->assertStatus(400);
        $this->get('/database?a[b][]=%C3%28')->assertStatus(400);
        $this->get('/database?q=M%C3%BCller')->assertOk();

        $this->actingAs(User::factory()->withRoles(Role::Editor)->create());
        $this->post('/admin/content/news', ['title' => 'x', 'summary' => 'x', 'status' => News::DRAFT, 'body' => self::BROKEN])->assertStatus(400);
        $this->assertSame(0, News::count());
    }

    public function test_a_null_character_is_taken_out_and_the_text_is_kept(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())
            ->post('/admin/content/events', ['title' => "Inv\0ented", 'kind' => 'Deadline', 'date' => '2027-05-04', 'timezone' => 'Europe/Berlin', 'place' => "\0"])
            ->assertSessionHasNoErrors();

        $event = Event::sole();
        $this->assertSame('Invented', $event->title);
        $this->assertNull($event->place);
    }

    public function test_a_list_where_a_text_belongs_is_a_plain_refusal(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Editor, Role::LectureTeam)->create());
        foreach (['/admin/content/news', '/admin/content/notices', '/admin/content/pages'] as $address) {
            $this->from($address.'/new')->followingRedirects()->post($address, ['body' => ['x'], 'title' => ['x']])->assertOk();
        }
        LectureSeries::factory()->create();
        $this->from('/admin/teaching/proposals/new')->followingRedirects()->post('/admin/teaching/proposals', ['start_step' => ['x']])->assertOk();
    }

    public function test_a_list_instead_of_an_address_or_a_password_is_refused(): void
    {
        $this->post('/members/reset-password', ['token' => 'x', 'email' => ['x'], 'password' => ['x']])->assertSessionHasErrors('email');
        $this->post('/members/forgot-password', ['email' => ['x']])->assertSessionHasErrors('email');
        foreach (['reset-password', 'forgot-password', 'sign-in'] as $form) {
            $this->post('/members/'.$form.'?email[]=x', ['token' => 'x', 'password' => 'x'])->assertSessionHasErrors('email');
        }
        $this->post('/members/sign-in', ['email' => ['x'], 'password' => 'x'])->assertSessionHasErrors('email');
        $member = User::factory()->create();
        $this->actingAs($member)->post('/members/profile/email', ['new_email' => 'new@example.test', 'current_password' => ['x']])->assertSessionHasErrors('current_password');
        $this->assertNull($member->fresh()->pending_email);
    }

    /** What the database refuses because the same was saved in the same second is a sentence, and the typed text comes back. */
    public function test_the_same_saved_twice_at_the_same_moment_is_no_error_page(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::DatabaseLead, Role::Admin)->create());
        ReadingList::creating(function (ReadingList $list): void {
            DB::table('reading_lists')->insert(['name' => 'First', 'note' => 'x', 'slug' => $list->slug, 'position' => 1, 'status' => 'draft', 'order' => ReadingList::NEWEST_FIRST, 'created_at' => now(), 'updated_at' => now()]);
        });
        $form = ['name' => 'An invented list', 'note' => 'An invented note', 'order' => ReadingList::NEWEST_FIRST];

        $this->from('/admin/database/lists/new')->post('/admin/database/lists', $form)
            ->assertSessionHasNoErrors()->assertRedirect('/admin/database/lists/new')->assertSessionHas('status', fn (string $text) => str_starts_with($text, 'Not saved. The same was saved a moment ago'))
            ->assertSessionHasInput('name', 'An invented list');
    }

    /** The database gives up on one of two saves that wait for each other. Both kinds of error it can throw get the same sentence. */
    public function test_two_saves_that_block_each_other_are_no_error_page(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create());
        $gaveUp = new \PDOException('Deadlock found');
        (new \ReflectionProperty(\Exception::class, 'code'))->setValue($gaveUp, '40001');
        Route::middleware(['web', 'admin'])->post('/admin/content/invented', fn () => throw new QueryException('mysql', 'select 1', [], $gaveUp));
        Route::middleware(['web', 'admin'])->post('/admin/members/invented', fn () => throw new DeadlockException('Deadlock found'));
        Route::middleware(['web', 'admin'])->post('/admin/content/broken', fn () => throw new QueryException('mysql', 'select 1', [], new \PDOException('no such table')));

        $this->from('/admin')->post('/admin/content/invented', ['name' => 'Typed'])->assertRedirect('/admin')
            ->assertSessionHas('status', 'Nothing was changed. Somebody else was saving at the same moment. Please try again.')->assertSessionHasInput('name', 'Typed');
        $this->flushSession();
        // What was typed about a member never goes into the session.
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->from('/admin')->post('/admin/members/invented', ['name' => 'Typed'])->assertRedirect('/admin')
            ->assertSessionHas('status', 'Nothing was changed. Somebody else was saving at the same moment. Please try again.')->assertSessionMissing('_old_input');
        // Every other fault of the database stays a fault.
        $this->post('/admin/content/broken')->assertStatus(500);
    }

    /** R1-83: a number that does not fit into a whole number was an error page. */
    public function test_a_very_long_number_in_an_address_is_not_found(): void
    {
        $admin = User::factory()->withRoles(...Role::cases())->create();
        foreach (['9999999999999999999', str_repeat('9', 40)] as $n) {
            $this->get('/about/people/'.$n.'/photo')->assertNotFound();
            $this->get('/conferences/ernc26/sponsors/'.$n.'/logo')->assertNotFound();
            $this->actingAs($admin)->get('/submissions/mine/'.$n)->assertNotFound();
            $this->actingAs($admin)->delete('/admin/teaching/units/1/readings/'.$n)->assertNotFound();
        }
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $this->assertNotContains('[0-9]+', $route->wheres, $route->uri());
        }
    }
}
