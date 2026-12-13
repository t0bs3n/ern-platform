<?php

namespace Tests\Feature\Conference;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\MakesSubmitForm;
use Tests\TestCase;

/** R5-04: a stale session must not keep the private link as the page to return to after sign-in (as R3-15). */
class SubmissionDraftSessionTest extends TestCase
{
    use MakesSubmitForm;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeConference();
    }

    private function assertNoLinkInSessions(string $token): void
    {
        $this->assertGreaterThan(0, DB::table('sessions')->count(), 'No session row was written, so this check could not fail.');
        foreach (DB::table('sessions')->get() as $row) {
            $text = json_encode($row).base64_decode((string) $row->payload);
            $this->assertStringNotContainsString($token, $text);
            $this->assertStringNotContainsString('/submissions/', $text);
        }
    }

    public function test_a_stale_session_does_not_keep_the_private_link_as_the_intended_address(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->makeDraft();
        $member = User::factory()->create();

        // Signed in, then the password was changed elsewhere: the hash kept in the session no longer matches.
        $this->actingAs($member)->withSession(['password_hash_web' => 'a-hash-from-before-the-change']);

        $this->get('/submissions/'.$token)->assertRedirect(route('login'));

        $this->assertNoLinkInSessions($token);
    }

    public function test_a_stale_session_on_the_post_does_not_keep_the_private_link_either(): void
    {
        config(['session.driver' => 'database']);
        [, $token] = $this->makeDraft();
        $member = User::factory()->create();
        $this->actingAs($member)->withSession(['password_hash_web' => 'a-hash-from-before-the-change']);

        // A browser that ignored "no-referrer" would send the private address as the page it came from.
        $this->withHeader('Referer', url('/submissions/'.$token))
            ->post('/submissions/'.$token, ['do' => 'draft', 'sub_title' => 'Typed text', '_token' => csrf_token()])->assertRedirect(route('login'));

        $this->assertNoLinkInSessions($token);
    }
}
