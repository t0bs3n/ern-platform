<?php

namespace Tests\Feature\Teaching;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** R3-15: a stale session must not keep the private link as the page to return to after sign-in. */
class MyLecturesSessionTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    public function test_a_stale_session_does_not_keep_the_private_link_as_the_intended_address(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->proposalWithToken(['step' => 1]);
        $member = User::factory()->create();

        // Signed in, then the password was changed elsewhere: the hash kept in the session no longer matches.
        $this->actingAs($member)->withSession(['password_hash_web' => 'a-hash-from-before-the-change']);

        $response = $this->get('/teaching/my-lectures/'.$token);
        $response->assertRedirect(route('login'));

        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('my-lectures/', $text);
        }
    }

    public function test_a_stale_session_on_the_post_does_not_keep_the_private_link_either(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->proposalWithToken(['step' => 1]);
        $member = User::factory()->create();
        $this->actingAs($member)->withSession(['password_hash_web' => 'a-hash-from-before-the-change']);

        // A browser that ignored "no-referrer" would send the private address as the page it came from.
        $response = $this->withHeader('Referer', url('/teaching/my-lectures/'.$token))
            ->post('/teaching/my-lectures/'.$token, ['do' => 'withdraw', '_token' => csrf_token()]);
        $response->assertRedirect(route('login'));

        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('my-lectures/', $text);
        }
    }
}
