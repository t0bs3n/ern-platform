<?php

namespace Tests\Feature\Logs;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\Event;
use App\Models\News;
use App\Models\Notice;
use App\Models\Page;
use App\Models\TeamMember;
use App\Models\User;
use App\Models\UserRole;
use Database\Factories\UserFactory;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** R1-38: the log tables hold ids, words, times and a coded network value, never a name, an address or a text. */
class NoPersonalDataInLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_log_row_holds_a_name_or_an_address(): void
    {
        Mail::fake();
        $this->seed(ContentSeeder::class);
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $admin = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada.lovelace@example.test', 'institution' => 'Somewhere University (example)']);
        $editor = User::factory()->withRoles(Role::Editor)->create(['first_name' => 'Edna', 'last_name' => 'Mode', 'email' => 'edna.mode@example.test', 'institution' => 'Elsewhere University (example)']);
        $nora = User::factory()->create(['first_name' => 'Nora', 'last_name' => 'Test', 'email' => 'nora.test@example.test', 'institution' => 'Somewhere University (example)']);

        // Sign-ins from an IPv4 and an IPv6 address.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/members/sign-in', ['email' => 'edna.mode@example.test', 'password' => 'password']);
        $this->post('/members/sign-out');
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::7'])->post('/members/sign-in', ['email' => 'ada.lovelace@example.test', 'password' => 'password']);
        $this->post('/members/two-factor-challenge', ['code' => UserFactory::currentCode()]);

        // Role changes: give and remove the admin role, and a server-made admin.
        $confirmed = ['auth.password_confirmed_at' => now()->unix()];
        $this->actingAs($admin)->withSession($confirmed)->put('/admin/members/'.$nora->id.'/roles', ['shown' => $nora->fresh()->roles->map(fn ($r) => $r->role->value)->all(), 'roles' => ['admin']])->assertRedirect('/admin/members/'.$nora->id);
        $this->actingAs($admin)->withSession($confirmed)->put('/admin/members/'.$nora->id.'/roles', ['shown' => $nora->fresh()->roles->map(fn ($r) => $r->role->value)->all(), 'roles' => []])->assertRedirect('/admin/members/'.$nora->id);
        $this->assertEqualsCanonicalizing(['role_given', 'role_removed'], DB::table('member_admin_log')->pluck('action')->all());
        // The command makes only the first admin (R1-40), so the admins of this test step aside first.
        UserRole::where('role', Role::Admin->value)->delete();
        $this->artisan('ern:create-admin', ['email' => 'first.admin@example.test'])->assertSuccessful();

        // Content: a save and a delete of each kind, with a title that must never reach a log.
        $title = 'The Secret Title Of Nora';
        $page = Page::where('slug', 'privacy')->firstOrFail();
        $this->actingAs($editor)->put('/admin/content/pages/'.$page->id, ['title' => $title, 'body' => $title])->assertRedirect();
        $this->actingAs($editor)->post('/admin/content/news', ['title' => $title, 'summary' => $title, 'body' => $title, 'status' => News::DRAFT])->assertRedirect();
        $this->actingAs($editor)->post('/admin/content/people', ['group' => 'board', 'name' => 'Nora Test', 'role_title' => $title])->assertRedirect();
        $this->actingAs($editor)->post('/admin/content/notices', ['kind' => 'General', 'title' => $title, 'body' => $title, 'status' => Notice::DRAFT])->assertRedirect();
        $this->actingAs($editor)->post('/admin/content/events', ['title' => $title, 'kind' => 'Association', 'date' => '2027-03-01', 'timezone' => 'UTC'])->assertRedirect();
        $this->actingAs($editor)->delete('/admin/content/people/'.TeamMember::where('name', 'Nora Test')->firstOrFail()->id)->assertRedirect();
        $this->actingAs($editor)->delete('/admin/content/notices/'.Notice::firstOrFail()->id)->assertRedirect();
        $this->actingAs($editor)->delete('/admin/content/events/'.Event::firstOrFail()->id)->assertRedirect();
        $conference = Conference::firstOrFail();
        $this->actingAs(User::factory()->withRoles(Role::ConferenceTeam)->create())->put('/admin/conference/'.$conference->slug, [
            'theme' => $title, 'place' => $title, 'mode' => 'Hybrid', 'start_date' => '2027-11-10', 'end_date' => '2027-11-12', 'status' => 'upcoming',
        ])->assertRedirect();

        $this->assertGreaterThan(0, DB::table('member_admin_log')->count());
        $this->assertGreaterThan(0, DB::table('content_log')->count());
        $this->assertSame(2, DB::table('team_sign_ins')->count());

        $forbidden = ['@', 'Lovelace', 'Edna', 'Mode', 'Nora', 'Test', 'Somewhere', 'Elsewhere', 'University', 'Secret', 'Privacy', '203.0.113', '2001:db8', '::', 'example'];
        foreach (['member_admin_log', 'content_log', 'team_sign_ins', 'database_log'] as $table) {
            foreach (DB::table($table)->get() as $row) {
                foreach ((array) $row as $column => $value) {
                    foreach ($forbidden as $word) {
                        $this->assertStringNotContainsStringIgnoringCase($word, (string) $value, "$table.$column holds '$word'");
                    }
                }
            }
        }
        foreach (DB::table('team_sign_ins')->pluck('network_hash') as $hash) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        }
    }
}
