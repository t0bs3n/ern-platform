<?php

namespace Tests\Feature;

use App\Database\Sources\Crossref;
use App\Database\Sources\SourceError;
use App\Enums\Role;
use App\Models\MembershipApplication;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/** R1-46 and R1-51: small points of the security review. */
class SmallFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_no_composer_plugin_is_trusted_that_is_not_installed(): void
    {
        $this->assertSame([], json_decode((string) file_get_contents(base_path('composer.json')), true)['config']['allow-plugins']);
    }

    public function test_a_new_log_file_is_readable_by_its_owner_only(): void
    {
        $folder = sys_get_temp_dir().'/ern-log-'.bin2hex(random_bytes(6));
        foreach (['single', 'daily', 'monthly'] as $channel) {
            $path = $folder.'/'.$channel.'.log';
            Log::build(['path' => $path] + config('logging.channels.'.$channel))->error('An invented line');
            $files = glob($folder.'/'.$channel.'*');
            $this->assertCount(1, $files);
            $this->assertSame('0600', substr(sprintf('%o', fileperms($files[0])), -4));
            unlink($files[0]);
        }
        rmdir($folder);
    }

    public function test_crossref_is_not_followed_to_another_address(): void
    {
        config(['services.sources.contact_email' => 'contact@example.test']);
        Http::fake(['api.crossref.org/*' => Http::response('', 301, ['Location' => 'https://elsewhere.example.test/']), '*' => Http::response(['message' => ['title' => ['Stolen']]])]);

        try {
            app(Crossref::class)->abstractByDoi('10.1234/invented');
            $this->fail('The redirect was followed.');
        } catch (SourceError) {
            Http::assertSentCount(1);
            Http::assertSent(fn (Request $request) => parse_url($request->url(), PHP_URL_HOST) === 'api.crossref.org');
        }
    }

    public function test_the_members_tab_says_what_the_platform_does_not_check(): void
    {
        $text = 'The platform does not check who an applicant is.';
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create());
        $this->get('/admin/members')->assertOk()->assertDontSee($text);

        MembershipApplication::factory()->create();
        $this->get('/admin/members')->assertOk()->assertSee($text);
    }
}
