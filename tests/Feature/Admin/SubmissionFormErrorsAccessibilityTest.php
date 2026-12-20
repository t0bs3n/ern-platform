<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ChangesSubmissionContact;
use Tests\TestCase;

/** R5-23: on the team's submission page, an error is tied to its field or fieldset (rendered after a refused post). Invented data only. */
class SubmissionFormErrorsAccessibilityTest extends TestCase
{
    use ChangesSubmissionContact;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpContact();
    }

    public function test_a_refused_contact_change_ties_the_errors_to_the_name_and_the_address(): void
    {
        $page = $this->actingAs($this->team)->followingRedirects()
            ->put($this->contactUrl(), $this->contactBody(['email' => 'not-an-address', 'name' => str_repeat('n', 300)]))->assertOk();
        $html = (string) $page->getContent();

        $this->assertMatchesRegularExpression('/<input[^>]*id="f-email"[^>]*aria-describedby="f-email-help f-email-err"/', $html);
        $this->assertMatchesRegularExpression('/<input[^>]*id="f-name"[^>]*aria-describedby="f-name-err"/', $html);
        $this->assertStringContainsString('id="f-email-err"', $html);
        $this->assertStringContainsString('id="f-name-err"', $html);
        $this->assertStringContainsString('id="f-email-help"', $html);
    }

    public function test_a_refused_choice_of_reviewers_ties_its_error_to_the_fieldset(): void
    {
        User::factory()->withRoles(Role::Reviewer)->create(['first_name' => 'Rita', 'last_name' => 'Reviewer']);

        $html = (string) $this->actingAs($this->team)->followingRedirects()->post($this->base().'/reviewers', [])->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<fieldset[^>]*aria-describedby="r-reviewers-err"/', $html);
        $this->assertMatchesRegularExpression('/<p class="x-err" id="r-reviewers-err"[^>]*>Please choose one or two reviewers\.<\/p>/', $html);
    }
}
