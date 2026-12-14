<?php

namespace Tests\Feature\Conference;

use App\Conference\SubmissionLink;
use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use SensitiveParameter;
use Tests\TestCase;

/** R5-02: the private link of a submission. Only the sha256 of the token is stored. */
class SubmissionLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_stores_only_the_hash_and_no_column_holds_the_token(): void
    {
        $submission = Submission::factory()->create();

        $token = SubmissionLink::issue($submission);

        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{48}\z/', $token);
        $this->assertSame(hash('sha256', $token), $submission->fresh()->token_hash);
        foreach (Schema::getColumnListing('submissions') as $column) {
            $this->assertNotSame($token, (string) DB::table('submissions')->value($column), $column);
        }
        $this->assertDatabaseMissing('submissions', ['token_hash' => $token]);
    }

    public function test_find_opens_its_submission(): void
    {
        $submission = Submission::factory()->create();
        Submission::factory()->create();
        $token = SubmissionLink::issue($submission);

        $this->assertTrue(SubmissionLink::find($token)?->is($submission));
    }

    public function test_find_refuses_a_wrong_shape_without_a_query(): void
    {
        $submission = Submission::factory()->create();
        $token = SubmissionLink::issue($submission);

        $hash = $submission->fresh()->token_hash;
        DB::enableQueryLog();
        foreach ([substr($token, 0, 47), $token.'a', substr($token, 0, 47).'-', $token."\n", '', $hash, str_repeat('a', 47), str_repeat('a', 49)] as $wrong) {
            $this->assertNull(SubmissionLink::find($wrong));
        }
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_find_refuses_a_wrong_token(): void
    {
        Submission::factory()->create();

        $this->assertNull(SubmissionLink::find(str_repeat('a', 48)));
    }

    public function test_a_new_link_ends_the_old_one(): void
    {
        $submission = Submission::factory()->create();
        $old = SubmissionLink::issue($submission);
        $new = SubmissionLink::issue($submission);

        $this->assertNotSame($old, $new);
        $this->assertNull(SubmissionLink::find($old));
        $this->assertTrue(SubmissionLink::find($new)?->is($submission));
    }

    public function test_the_url_uses_the_configured_host(): void
    {
        config(['app.url' => 'https://staging.example.org/']);
        $token = str_repeat('b', 48);

        $this->assertSame('https://staging.example.org/submissions/'.$token, SubmissionLink::url($token));
    }

    public function test_the_token_parameters_are_marked_sensitive(): void
    {
        foreach (['find', 'url'] as $method) {
            $parameter = (new ReflectionMethod(SubmissionLink::class, $method))->getParameters()[0];
            $this->assertNotEmpty($parameter->getAttributes(SensitiveParameter::class), $method);
        }
    }
}
