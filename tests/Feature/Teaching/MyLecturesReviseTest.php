<?php

namespace Tests\Feature\Teaching;

use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R3-15: "Send the revised proposal" at "Needs changes", through the private link and as a member. */
class MyLecturesReviseTest extends TestCase
{
    use MakesMyLectures;
    use RefreshDatabase;

    private const NEEDS = ['step' => 2, 'outcome' => 'needs_changes', 'outcome_at' => '2031-01-01 10:00:00'];

    /** @return array<string, array{bool}> */
    public static function ways(): array
    {
        return ['private link' => [true], 'member' => [false]];
    }

    /** Makes a proposal and returns [proposal, address of the revision, address of the page]. */
    private function setUpWay(bool $link, array $attrs = []): array
    {
        if ($link) {
            [$proposal, $token] = $this->proposalWithToken($attrs);
            $page = '/teaching/my-lectures/'.$token;

            return [$proposal, $page, $page];
        }
        $member = User::factory()->create();
        $this->actingAs($member);
        $proposal = LectureProposal::factory()->create($attrs + ['user_id' => $member->id]);

        return [$proposal, '/teaching/my-lectures/proposals/'.$proposal->id.'/revise', '/teaching/my-lectures'];
    }

    private function send(bool $link, string $address, array $data)
    {
        return $this->post($address, ($link ? ['do' => 'revise'] : []) + $data);
    }

    #[DataProvider('ways')]
    public function test_the_revision_form_shows_only_at_needs_changes_with_the_stored_values(bool $link): void
    {
        [$proposal, , $page] = $this->setUpWay($link, self::NEEDS + [
            'title' => 'A stored invented title', 'description' => 'A stored description.', 'outcomes' => 'Stored outcomes.',
            'materials_offer' => 'Stored materials.', 'support_wish' => 'Stored support.', 'name' => 'Ada Beispiel', 'email' => 'ada@example.test',
            'level' => 'Master', 'format' => 'Other',
        ]);

        $html = $this->get($page)->assertOk()->assertSee('Send the revised proposal')->assertSee('A stored invented title')
            ->assertSee('Stored materials.')->assertSee('Stored support.')->assertSee('Name:')->assertSee('Ada Beispiel')->assertSee('E-mail address:')
            ->assertSee('ada@example.test')->assertSee('To change them, write to the lecture team at')->getContent();
        $this->assertStringContainsString('id="r'.$proposal->id.'-title"', $html);
        $this->assertStringContainsString('>The lecture</h2>', $html);
        $this->assertStringContainsString('>Materials and support</h2>', $html);
        $this->assertStringNotContainsString('name="name"', $html);
        $this->assertStringNotContainsString('name="email"', $html);
        $this->assertMatchesRegularExpression('/<option value="Master" selected>/', $html);

        foreach ([[null, null], ['declined', 1], ['deferred', 1], ['withdrawn', 1], ['canceled', 3], [null, 1]] as [$outcome, $step]) {
            $proposal->forceFill(['outcome' => $outcome, 'step' => $step ?? 0])->save();
            $this->get($page)->assertOk()->assertDontSee('Send the revised proposal');
        }
    }

    #[DataProvider('ways')]
    public function test_a_revision_saves_clears_the_outcome_sets_step_1_and_logs_revised(bool $link): void
    {
        [$proposal, $address] = $this->setUpWay($link, self::NEEDS);

        $this->send($link, $address, $this->revision(['outcomes' => '', 'support_wish' => "  Spaced support \n"]))
            ->assertRedirect()->assertSessionHas('status', 'Sent again. The lecture team reviews the revised proposal.');

        $proposal->refresh();
        $this->assertSame('A revised invented lecture', $proposal->title);
        $this->assertSame('Bachelor', $proposal->level);
        $this->assertSame('Other', $proposal->format);
        $this->assertNull($proposal->outcomes);
        $this->assertSame('Spaced support', $proposal->support_wish);
        $this->assertNull($proposal->outcome);
        $this->assertNull($proposal->outcome_at);
        $this->assertSame(1, $proposal->step);
        $line = TeachingLog::sole();
        $this->assertSame('revised', $line->action);
        $this->assertSame($proposal->id, (int) $line->lecture_proposal_id);
        $this->assertNull($line->detail);
        $link ? $this->assertNull($line->actor_id) : $this->assertSame((int) $proposal->user_id, (int) $line->actor_id);
        // The revision form is gone: the proposal is under review again.
        $this->get($link ? $address : '/teaching/my-lectures')->assertDontSee('Send the revised proposal')->assertSee('Under review');
    }

    #[DataProvider('ways')]
    public function test_a_posted_name_or_email_or_internal_field_is_ignored(bool $link): void
    {
        [$proposal, $address] = $this->setUpWay($link, self::NEEDS + ['name' => 'Ada Beispiel', 'email' => 'ada@example.test']);
        $other = LectureProposal::factory()->create(['title' => 'Untouched']);

        $this->send($link, $address, $this->revision([
            'name' => 'Mallory', 'email' => 'mallory@example.test', 'internal_notes' => 'x', 'owner_id' => 1, 'user_id' => 99, 'step' => 7,
            'outcome' => 'declined', 'token_hash' => 'z', 'id' => $other->id, 'proposal_id' => $other->id, 'expertise' => 'x', 'availability' => 'x', 'timezone_note' => 'x',
        ]))->assertRedirect();

        $proposal->refresh();
        $this->assertSame('Ada Beispiel', $proposal->name);
        $this->assertSame('ada@example.test', $proposal->email);
        $this->assertNull($proposal->internal_notes);
        $this->assertNull($proposal->owner_id);
        $this->assertNull($proposal->expertise);
        $this->assertNull($proposal->availability);
        $this->assertNull($proposal->timezone_note);
        $this->assertNotSame(99, $proposal->user_id);
        $this->assertSame(1, $proposal->step);
        $this->assertNull($proposal->outcome);
        $this->assertNotSame('z', $proposal->token_hash);
        $this->assertSame('Untouched', $other->fresh()->title);
    }

    /** @return array<string, array{string, string}> */
    public static function required(): array
    {
        return ['title' => ['title', 'This field is needed.'], 'description' => ['description', 'This field is needed.'], 'level' => ['level', 'Please choose one.'], 'format' => ['format', 'Please choose one.']];
    }

    #[DataProvider('required')]
    public function test_each_required_field_is_needed(string $field, string $message): void
    {
        foreach ([true, false] as $link) {
            [$proposal, $address, $page] = $this->setUpWay($link, self::NEEDS + ['title' => 'Stored '.($link ? 'a' : 'b')]);
            $before = $proposal->fresh()->getAttributes();

            $this->send($link, $address, $this->revision([$field => '']))->assertRedirect();
            $this->assertSame($before, $proposal->fresh()->getAttributes());
            $this->assertSame(0, TeachingLog::count());
            // Reading the page uses up the messages, so the page is the check here.
            $this->get($page)->assertOk()->assertSee('<span class="x-err" id="r'.$proposal->id.'-'.$field.'-err">'.$message.'</span>', false);
        }
    }

    /** @return array<string, array{string, int}> */
    public static function limits(): array
    {
        return ['title' => ['title', 200], 'description' => ['description', 2000], 'outcomes' => ['outcomes', 1500], 'materials_offer' => ['materials_offer', 1500], 'support_wish' => ['support_wish', 1500]];
    }

    #[DataProvider('limits')]
    public function test_each_length_at_the_limit_passes_and_one_over_is_too_long(string $field, int $max): void
    {
        [$proposal, $address] = $this->setUpWay(true, self::NEEDS);
        $this->send(true, $address, $this->revision([$field => str_repeat('a', $max + 1)]))->assertSessionHasErrors([$field => 'This is too long.'], null, 'revise'.$proposal->id);
        $this->assertSame('needs_changes', $proposal->fresh()->outcome);

        $this->send(true, $address, $this->revision([$field => str_repeat('a', $max)]))->assertSessionHasNoErrors();
        $this->assertSame(1, $proposal->fresh()->step);
    }

    public function test_a_wrong_choice_or_a_list_is_a_message_not_an_error_page(): void
    {
        [$proposal, $address] = $this->setUpWay(true, self::NEEDS);

        $this->send(true, $address, $this->revision(['level' => 'Kindergarten', 'format' => ['x'], 'title' => ['x'], 'support_wish' => ['x']]))
            ->assertRedirect()->assertSessionHasErrors(['level' => 'Please choose one.', 'format' => 'Please choose one.', 'title' => 'This field is needed.', 'support_wish' => 'This field is needed.'], null, 'revise'.$proposal->id);
        $this->assertSame('needs_changes', $proposal->fresh()->outcome);
        $this->get($address)->assertOk();
    }

    #[DataProvider('ways')]
    public function test_a_failed_revision_keeps_what_was_typed(bool $link): void
    {
        [$proposal, $address, $page] = $this->setUpWay($link, self::NEEDS);

        $this->send($link, $address, $this->revision(['title' => '', 'description' => 'Typed text that stays.']));

        $this->get($page)->assertOk()->assertSee('Typed text that stays.');
    }

    #[DataProvider('ways')]
    public function test_a_revision_after_the_outcome_changed_is_refused(bool $link): void
    {
        // The form was shown at "Needs changes"; meanwhile the team declined the proposal.
        [$proposal, $address] = $this->setUpWay($link, ['step' => 1, 'outcome' => 'declined', 'outcome_at' => now()]);
        $before = $proposal->fresh()->getAttributes();

        $this->send($link, $address, $this->revision())->assertRedirect()
            ->assertSessionHas('status', 'This proposal changed in the meantime. Reload the page to see its status.');

        $this->assertSame($before, $proposal->fresh()->getAttributes());
        $this->assertSame(0, TeachingLog::count());
    }

    #[DataProvider('ways')]
    public function test_a_revision_of_a_proposal_without_an_outcome_is_refused(bool $link): void
    {
        [$proposal, $address] = $this->setUpWay($link, ['step' => 1, 'title' => 'Stored']);

        $this->send($link, $address, $this->revision())->assertRedirect();

        $this->assertSame('Stored', $proposal->fresh()->title);
    }

    public function test_errors_appear_only_in_the_card_that_was_sent(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);
        $a = LectureProposal::factory()->create(self::NEEDS + ['user_id' => $member->id, 'title' => 'First card']);
        $b = LectureProposal::factory()->create(self::NEEDS + ['user_id' => $member->id, 'title' => 'Second card']);

        $this->post('/teaching/my-lectures/proposals/'.$a->id.'/revise', $this->revision(['title' => '']))->assertRedirect();

        $html = $this->get('/teaching/my-lectures')->assertOk()->getContent();
        $this->assertStringContainsString('id="r'.$a->id.'-title-err"', $html);
        $this->assertStringNotContainsString('id="r'.$b->id.'-title-err"', $html);
        $this->assertStringContainsString('Second card', $html);
    }

    public function test_a_member_revises_only_their_own_card_of_two(): void
    {
        $member = User::factory()->create();
        $this->actingAs($member);
        $a = LectureProposal::factory()->create(self::NEEDS + ['user_id' => $member->id]);
        $b = LectureProposal::factory()->create(self::NEEDS + ['user_id' => $member->id, 'title' => 'Second card']);

        $this->post('/teaching/my-lectures/proposals/'.$a->id.'/revise', $this->revision());

        $this->assertSame(1, $a->fresh()->step);
        $this->assertSame('needs_changes', $b->fresh()->outcome);
        $this->assertSame('Second card', $b->fresh()->title);
    }
}
