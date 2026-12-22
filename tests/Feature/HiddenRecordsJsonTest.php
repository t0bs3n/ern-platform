<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\News;
use App\Models\Submission;
use App\Models\SubmissionReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** R1-67: a request for JSON gets the same 404 for a hidden record as for one that does not exist. */
class HiddenRecordsJsonTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_draft_answers_like_an_unknown_address(): void
    {
        $conference = Conference::factory()->create(['status' => 'draft']);
        $news = new News(['title' => 'Invented draft', 'summary' => 'Invented.', 'status' => News::DRAFT, 'published_at' => null]);
        $news->slug = 'invented-draft';
        $news->save();

        foreach (['/conferences/'.$conference->slug, '/conferences/'.$conference->slug.'/submit', '/news/'.$news->slug.'/image', '/conferences/unknown', '/news/unknown/image', '/database/unknown', '/database/lists/unknown', '/no-such-page'] as $address) {
            $this->assertSame('{"message":"Not found."}', $this->getJson($address)->assertNotFound()->getContent(), $address);
        }
        // A 404 from a policy, and one for an id that does not exist.
        $review = SubmissionReview::factory()->create();
        $draft = Submission::factory()->create(['status' => Submission::DRAFT]);
        $this->actingAs(User::factory()->withRoles(Role::Reviewer, Role::ConferenceTeam)->create());
        foreach (['reviews/'.$review->id, 'reviews/999999', $draft->conference->slug.'/submissions/'.$draft->id, $draft->conference->slug.'/submissions/999999'] as $address) {
            $this->assertSame('{"message":"Not found."}', $this->getJson('/admin/conference/'.$address)->assertNotFound()->getContent(), $address);
        }
        $this->get('/conferences/'.$conference->slug)->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
