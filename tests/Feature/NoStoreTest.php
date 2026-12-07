<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Signed-in pages are not stored by the browser (R1-27, SEC-24).
 */
class NoStoreTest extends TestCase
{
    use RefreshDatabase;

    private function assertNoStore(TestResponse $response, string $what): void
    {
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'), $what);
    }

    /** @return array<string, array{0: Role}> */
    public static function signedInRoles(): array
    {
        return ['member' => [Role::Member], 'admin' => [Role::Admin]];
    }

    #[DataProvider('signedInRoles')]
    public function test_member_pages_are_not_stored(Role $role): void
    {
        $user = User::factory()->withRoles($role)->create(['listed_in_directory' => true]);
        $other = User::factory()->create(['listed_in_directory' => true]);

        foreach (['/members', '/members/profile', '/members/directory', '/members/'.$other->slug, '/saved', '/members/no-such-person'] as $address) {
            $this->assertNoStore($this->actingAs($user)->get($address), $address);
        }
    }

    public function test_every_admin_tab_is_not_stored(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $addresses = ['/admin', '/admin/members', '/admin/conference', '/admin/system', '/admin/content', '/admin/database', '/admin/database/entries', '/admin/nothing-here'];
        foreach ($addresses as $address) {
            $this->assertNoStore($this->actingAs($admin)->get($address), $address);
        }
    }

    public function test_refusals_and_redirects_in_the_private_areas_are_not_stored(): void
    {
        $member = User::factory()->create();

        $this->assertNoStore($this->actingAs($member)->get('/admin'), 'forbidden');
        auth()->logout();
        $this->assertNoStore($this->get('/members'), 'guest redirected to sign-in');
        $this->assertNoStore($this->get('/admin/members'), 'guest redirected from admin');
    }

    public function test_the_sign_in_page_and_saved_page_are_not_stored_for_guests(): void
    {
        $this->assertNoStore($this->get('/members/sign-in'), 'sign-in');
        $this->assertNoStore($this->get('/saved'), 'saved, guest');
    }

    public function test_a_signed_in_visitor_on_a_public_page_and_a_signed_in_404(): void
    {
        $member = User::factory()->create();

        $this->assertNoStore($this->actingAs($member)->get('/'), 'home');
        $this->assertNoStore($this->actingAs($member)->get('/database'), 'database');
        $this->assertNoStore($this->actingAs($member)->get('/database/no-such-entry'), 'public 404');
        $this->assertNoStore($this->actingAs($member)->get('/no/such/page'), 'unknown address');
    }

    public function test_downloads_and_streams_get_the_header_too(): void
    {
        $member = User::factory()->create();
        $file = tempnam(sys_get_temp_dir(), 'ern');
        file_put_contents($file, 'x');

        Route::middleware('web')->get('/members/test-download', fn () => response()->download($file));
        Route::middleware('web')->get('/members/test-stream', fn () => response()->streamDownload(fn () => print ('x'), 'x.txt'));

        $this->assertNoStore($this->actingAs($member)->get('/members/test-download'), 'download');
        $this->assertNoStore($this->actingAs($member)->get('/members/test-stream'), 'stream');
        unlink($file);
    }

    public function test_the_feeds_keep_their_own_caching_also_for_a_signed_in_visitor(): void
    {
        $member = User::factory()->create();

        foreach (['/feed/database.xml', '/feed/news.xml'] as $address) {
            $guest = $this->get($address)->headers->get('Cache-Control');
            $signedIn = $this->actingAs($member)->get($address)->headers->get('Cache-Control');
            $this->assertSame($guest, $signedIn, $address);
        }

        $header = (string) $this->actingAs($member)->get('/feed/database.xml')->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $header);
        $this->assertStringContainsString('max-age=900', $header);
        $this->assertStringNotContainsString('no-store', $header);
    }

    public function test_public_pages_for_a_guest_are_unchanged(): void
    {
        foreach (['/', '/join', '/database', '/news', '/imprint'] as $address) {
            $header = (string) $this->get($address)->headers->get('Cache-Control');
            $this->assertStringNotContainsString('no-store', $header, $address);
        }
    }
}
