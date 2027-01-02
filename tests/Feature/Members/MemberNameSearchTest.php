<?php

namespace Tests\Feature\Members;

use App\Assembly\VoteTopic;
use App\Members\MailingRecipients;
use App\Models\Assembly;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\VoteTestHelpers;
use Tests\TestCase;

/**
 * The one search for current members by name (MailingRecipients::named), used by the attendance list (R8-10), the boxes of a
 * vote (R8-12) and the link of an About Us entry (R8-18). The characters with a meaning of their own in a database search are
 * ordinary letters here, on SQLite as well as on MySQL and MariaDB.
 */
class MemberNameSearchTest extends TestCase
{
    use RefreshDatabase;
    use VoteTestHelpers;

    /** @return list<string> */
    private function found(string $search): array
    {
        return (new MailingRecipients)->named($search)->where('email', 'like', '%@names.example')->orderBy('id')->pluck('first_name')->all();
    }

    private function person(string $first, string $last, array $more = []): User
    {
        return User::factory()->ordinary()->create($more + ['first_name' => $first, 'last_name' => $last, 'email' => fake()->unique()->numerify('p######').'@names.example']);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function searches(): array
    {
        return [
            'part of a first name' => ['ara', ['Mara_Lin', 'Marax Lin']],
            'small letters' => ['mara', ['Mara_Lin', 'Marax Lin']],
            'a part of both names, in any order' => ['test mara_', ['Mara_Lin']],
            'every word must be found' => ['mara nobody', []],
            'an underscore is a letter' => ['a_l', ['Mara_Lin']],
            'a percent sign is a letter' => ['100%', ['Per100%']],
            'a percent sign does not stand for anything' => ['m%n', []],
            'an exclamation mark is a letter' => ['wow!', ['Wow!']],
            'a backslash is a letter' => ['back\\', ['Back\\slash']],
            'a quote is a letter' => ["o'n", ["O'Neil"]],
            'nothing typed gives everybody' => [' ', ['Mara_Lin', 'Marax Lin', 'Per100%', 'Per100x', 'Wow!', 'Back\\slash', "O'Neil"]],
        ];
    }

    /** @param  list<string>  $expected */
    #[DataProvider('searches')]
    public function test_the_search_takes_every_character_as_a_letter(string $search, array $expected): void
    {
        foreach (['Mara_Lin', 'Marax Lin', 'Per100%', 'Per100x', 'Wow!', 'Back\\slash', "O'Neil"] as $name) {
            $this->person($name, 'Testperson');
        }
        $this->person('Mara_Ended', 'Testperson', ['membership_ended_at' => now()]);
        $this->person('Mara_Leaving', 'Testperson', ['membership_end_requested_at' => now()]);
        $this->person('Mara_Applicant', 'Testperson', ['approved_at' => null]);

        $this->assertSame($expected, $this->found($search));
    }

    public function test_the_three_pages_find_a_name_with_an_underscore_and_only_that_one(): void
    {
        $this->person('Mara', 'Under_score');
        $this->person('Mara', 'Underxscore');
        $this->setUpAdmin();
        $assembly = $this->assembly(Assembly::OPEN);
        $vote = $this->addQuestion($assembly, ['topic' => VoteTopic::Expulsion->value]);
        $entry = TeamMember::create(['group' => 'board', 'name' => 'Typed Name', 'affiliation' => 'Typed Institute (example)', 'role_title' => 'Treasurer']);

        foreach (['/admin/assembly/'.$assembly->id.'/attendance?q=', $this->path($assembly, $vote).'?for=subject&q=', '/admin/content/people/'.$entry->id.'?q='] as $page) {
            $this->actingAs($this->admin)->get($page.'under_s')->assertOk()->assertSee('Mara Under_score')->assertDontSee('Mara Underxscore');
        }
    }
}
