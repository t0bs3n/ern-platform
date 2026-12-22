<?php

namespace Tests\Feature;

use App\Models\Conference;
use App\Models\News;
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
        $this->get('/conferences/'.$conference->slug)->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
