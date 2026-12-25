<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\User;
use App\Support\PhpLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-38: the "PHP limits" block on the System page, the file that sets them, and the rule that hides it. */
class SystemPhpLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_user_ini_holds_exactly_these_values(): void
    {
        $lines = array_values(array_filter(array_map('trim', file(base_path('public/.user.ini'))), fn ($l) => $l !== '' && ! str_starts_with($l, ';')));

        $this->assertSame(['upload_max_filesize = 41M', 'post_max_size = 42M', 'max_input_time = 300', 'memory_limit = 256M', 'opcache.revalidate_path = 1'], $lines);
    }

    public function test_the_htaccess_refuses_files_that_start_with_a_dot(): void
    {
        $rules = file_get_contents(base_path('public/.htaccess'));

        $this->assertMatchesRegularExpression('/<FilesMatch "\^\\\\\.">\s*Require all denied\s*<\/FilesMatch>/', $rules);
        $this->assertLessThan(strpos($rules, 'RewriteEngine'), strpos($rules, 'FilesMatch'));
    }

    public function test_an_admin_sees_enough_and_too_low(): void
    {
        $this->app->instance(PhpLimits::class, new PhpLimits(['upload_max_filesize' => '2M', 'post_max_size' => '64M', 'max_input_time' => '-1', 'max_execution_time' => '0', 'memory_limit' => '128M']));

        $html = $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertOk()
            ->assertSee('PHP limits')
            ->assertSee('upload_max_filesize')
            ->assertSee('all-inkl reads')
            ->assertSee('with a delay of up to 5 minutes after an upload.')
            ->getContent();

        $this->assertSame(2, substr_count($html, 'too low'));
        $this->assertMatchesRegularExpression('/post_max_size.*?64M.*?42M.*?enough/s', $html);
    }

    public function test_the_values_php_reports_are_shown_when_nothing_is_injected(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')
            ->assertOk()->assertSee('memory_limit')->assertSee('<td>'.e((string) ini_get('memory_limit')).'</td>', false);
    }

    /** @return array<string, array{Role}> */
    public static function otherRoles(): array
    {
        return ['conference team' => [Role::ConferenceTeam], 'reviewer' => [Role::Reviewer]];
    }

    #[DataProvider('otherRoles')]
    public function test_other_roles_are_refused(Role $role): void
    {
        $this->actingAs(User::factory()->withRoles($role)->create())->get('/admin/system')->assertForbidden();
    }

    public function test_a_member_is_refused_and_a_guest_goes_to_sign_in(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/system')->assertForbidden();
        auth()->logout();
        $this->get('/admin/system')->assertRedirect('/members/sign-in');
    }
}
