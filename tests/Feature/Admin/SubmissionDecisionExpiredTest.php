<?php

namespace Tests\Feature\Admin;

use App\Models\SubmissionDecision;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesDecisions;
use Tests\TestCase;

/** R5-10: the session ran out while the decision form was open. */
class SubmissionDecisionExpiredTest extends TestCase
{
    use MakesDecisions;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDecisions();
        $this->finished();
        // As on a server: the token is checked, and the one that comes back is old.
        $this->app->instance('env', 'staging');
    }

    public function test_only_the_posted_feedback_is_shown_escaped(): void
    {
        $page = $this->actingAs($this->editor)->withSession(['_token' => 'token'])
            ->put($this->base().'/decision', ['_token' => 'old', 'do' => 'save', 'result' => 'accept', 'feedback' => 'Long Quokka <b>feedback</b> text']);

        $page->assertStatus(419)->assertSee('Your session ran out, so the decision was not saved. Copy your feedback, sign in again and paste it into the form.')
            ->assertSee('Long Quokka &lt;b&gt;feedback&lt;/b&gt; text', false)->assertDontSee('<b>feedback</b>', false)
            ->assertDontSee('Zebrafish')->assertDontSee('Gwendolyn')->assertDontSee($this->submission->reference);
        $this->assertSame(0, SubmissionDecision::count());
    }

    public function test_a_post_from_another_site_gets_the_plain_page(): void
    {
        foreach (['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'https://evil.example.test'] as $header => $value) {
            $this->actingAs($this->editor)->withSession(['_token' => 'token'])->withHeaders([$header => $value])
                ->put($this->base().'/decision', ['_token' => 'old', 'feedback' => 'Injected Quokka words'])
                ->assertStatus(419)->assertDontSee('Injected Quokka words')->assertDontSee('Your session ran out');
        }
    }
}
