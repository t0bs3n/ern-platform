<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Mail\EmailChanged;
use App\Mail\PasswordResetLink;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Wording findings of the in-depth review of December 2026. */
class WordingReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_start_page_has_the_search_box_of_the_mockup(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('action="'.route('database.index').'"', false)
            ->assertSee('Search the database')
            ->assertSee('placeholder="Search research"', false);
    }

    public function test_the_news_page_tells_guests_what_members_get(): void
    {
        // R6-05: the press and the new articles exist now, so the mockup's sentence is back.
        $this->get('/news')->assertOk()
            ->assertSee('Members also get new journal articles and the esports press, picked up every day.')
            ->assertDontSee('Members get the member directory');
    }

    public function test_seeded_texts_are_fixed_and_the_ernc26_heading_appears_once(): void
    {
        $this->seed(ContentSeeder::class);

        $this->get('/conferences/ernc27/call')->assertSee('panelists')->assertDontSee('panellists');
        $this->get('/code-of-conduct')->assertSee('or e-mail')->assertDontSee('or email');
        $this->assertSame(1, substr_count((string) $this->get('/conferences/ernc26')->getContent(), 'Conference Overview'));
    }

    public function test_the_text_migration_repairs_texts_loaded_before(): void
    {
        $this->seed(ContentSeeder::class);
        DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->update(['body' => 'Three confirmed panellists.']);
        DB::table('pages')->where('slug', 'code-of-conduct')->update(['body' => 'Write or email ernc@esportsresearch.net.']);
        DB::table('conferences')->where('slug', 'ernc26')->update(['summary' => "### Conference Overview\n\nThe conference took place."]);

        (require database_path('migrations/2026_12_04_110000_fix_texts_from_the_review.php'))->up();

        $this->assertSame('Three confirmed panelists.', DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->value('body'));
        $this->assertSame('Write or e-mail ernc@esportsresearch.net.', DB::table('pages')->where('slug', 'code-of-conduct')->value('body'));
        $this->assertSame('The conference took place.', DB::table('conferences')->where('slug', 'ernc26')->value('summary'));
    }

    public function test_the_database_says_how_to_report_a_mistake(): void
    {
        $this->get('/database')->assertOk()->assertSee('Found a mistake?');
    }

    public function test_an_expired_form_gets_a_plain_page(): void
    {
        $this->app->instance('env', 'staging');

        $this->post('/join', ['email' => 'a@example.test'])->assertStatus(419)
            ->assertSee('This form has expired')
            ->assertSee('Go back, reload the page and send it again.');
    }

    public function test_server_errors_get_a_plain_page_without_the_database(): void
    {
        Route::get('/test-broken-page', fn () => throw new \RuntimeException('broken'));
        config(['app.debug' => false]);

        $this->get('/test-broken-page')->assertStatus(500)->assertSee('Something went wrong')->assertSee('board@esportsresearch.net');
    }

    public function test_admin_form_errors_never_name_an_internal_field(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->post('/admin/content/notices', ['kind' => 'Note', 'title' => 'A notice', 'body' => str_repeat('a', 5001)])
            ->assertSessionHasErrors(['body' => 'This is too long.']);
    }

    public function test_e_mails_start_their_sentences_with_a_capital(): void
    {
        $member = User::factory()->create();

        (new PasswordResetLink($member, 'token'))->assertSeeInText('Someone asked to set a new password');
        (new EmailChanged($member))->assertSeeInText('The e-mail address of your ERN membership');
    }
}
