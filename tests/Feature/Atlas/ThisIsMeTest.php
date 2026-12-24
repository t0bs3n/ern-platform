<?php

namespace Tests\Feature\Atlas;

use App\Atlas\BuildStatus;
use App\Atlas\Objection;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Members\AnonymizeMember;
use App\Members\AtlasLink;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\MakesAtlas;
use Tests\TestCase;

/** R9-25: a member's link to their person in the atlas. */
class ThisIsMeTest extends TestCase
{
    use MakesAtlas;
    use RefreshDatabase;

    private Researcher $person;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->person = $this->person('Ada Example');
        $this->member = $this->listed('Maja');
    }

    private function listed(string $name, bool $listed = true): User
    {
        return User::factory()->create(['first_name' => $name, 'last_name' => 'Sample', 'listed_in_directory' => $listed]);
    }

    private function page(?Researcher $person = null): string
    {
        return '/atlas/people/'.($person ?? $this->person)->slug;
    }

    private function claim(User $user, ?Researcher $person = null): TestResponse
    {
        return $this->actingAs($user)->post($this->page($person).'/this-is-me');
    }

    private function linked(User $user): ?int
    {
        return DB::table('users')->where('id', $user->id)->value('researcher_id');
    }

    /** For a state that the site does not make: past every check. */
    private function force(User $user, ?Researcher $person): void
    {
        DB::table('users')->where('id', $user->id)->update(['researcher_id' => $person?->id]);
    }

    private function same(TestResponse $answer): string
    {
        return (string) preg_replace('/(name="_token" value="|<meta name="csrf-token" content=")[^"]*/', '$1', (string) $answer->getContent());
    }

    // ---------- who sees what ----------

    public function test_a_guest_sees_no_trace_and_the_members_are_not_asked(): void
    {
        $before = $this->same($this->get($this->page())->assertOk());
        $this->force($this->member, $this->person);
        $asked = [];
        DB::listen(function ($query) use (&$asked): void {
            if (preg_match('/["`]users["`]/', $query->sql)) {
                $asked[] = $query->sql;
            }
        });
        $this->assertSame($before, $this->same($this->get($this->page())->assertOk()));
        $this->assertSame([], $asked);
        $this->assertStringNotContainsString('This is me', $before);
        $this->assertStringNotContainsString('Member of ERN', $before);
    }

    public function test_a_guest_is_sent_to_the_sign_in_alike_for_known_and_unknown_people(): void
    {
        foreach ([$this->person->slug, 'nobody-at-all'] as $slug) {
            $this->get('/atlas/people/'.$slug.'/this-is-me')->assertRedirect(route('login'));
            $this->post('/atlas/people/'.$slug.'/this-is-me')->assertRedirect(route('login'));
        }
        $this->delete('/members/profile/atlas')->assertRedirect(route('login'));
        $this->assertStringNotContainsString('atlas/people', json_encode(session()->all(), JSON_UNESCAPED_SLASHES));
    }

    public function test_an_account_that_is_no_member_is_refused_and_sees_the_page_of_a_guest(): void
    {
        $guest = $this->get($this->page())->getContent();
        preg_match('#<main.*?</main>#s', $guest, $main);
        $other = User::factory()->create(['approved_at' => null]);
        $this->actingAs($other)->get($this->page().'/this-is-me')->assertForbidden();
        $this->claim($other)->assertForbidden();
        $this->actingAs($other)->delete('/members/profile/atlas')->assertForbidden();
        $this->assertStringContainsString($main[0], (string) $this->actingAs($other)->get($this->page())->getContent());
    }

    public function test_a_member_confirms_and_is_linked_and_the_others_get_there(): void
    {
        $this->actingAs($this->member)->get($this->page())->assertSee('This is me');
        $this->actingAs($this->member)->get($this->page().'/this-is-me')->assertOk()->assertSee('Is this your page?')
            ->assertSee('Ada Example')->assertSee('Guests and search engines do not see it.');
        $this->assertNull($this->linked($this->member), 'Opening the question links nobody.');
        $changed = $this->member->fresh()->updated_at;
        $this->travel(5)->minutes();
        $this->claim($this->member)->assertRedirect($this->page())->assertSessionHas('status', AtlasLink::LINKED);
        $this->assertSame($this->person->id, $this->linked($this->member));
        $this->assertEquals($changed, $this->member->fresh()->updated_at);

        $this->actingAs($this->member->fresh())->get($this->page())->assertSee('You are linked to this page.')->assertDontSee('This is me')->assertDontSee('Member of ERN');
        $other = $this->listed('Noor', false);
        $this->actingAs($other)->get($this->page())->assertSee('Member of ERN: open the researcher page')->assertSee(route('members.show', $this->member->slug))
            ->assertSee('Is this you? This page is already linked to another member.')->assertDontSee('Maja');
        $elsewhere = $this->person('Bo Other');
        $third = $this->listed('Ole');
        $this->force($third, $elsewhere);
        $this->actingAs($third->fresh())->get($this->page())->assertSee('Member of ERN')->assertDontSee('Is this you? This page');
        $this->actingAs($third->fresh())->get($this->page($this->person('Cem Free')))->assertDontSee('This is me')->assertDontSee('Member of ERN');
    }

    public function test_a_member_outside_the_directory_cannot_link_and_a_hidden_member_is_never_shown(): void
    {
        $hidden = $this->listed('Hana', false);
        $this->actingAs($hidden)->get($this->page().'/this-is-me')->assertOk()->assertSee('You are not in the member directory')->assertDontSee('action="'.url($this->page().'/this-is-me').'"', false)->assertDontSee('>Cancel<', false);
        $this->actingAs($this->member)->get($this->page().'/this-is-me')->assertSee('action="'.url($this->page().'/this-is-me').'"', false);
        $this->claim($hidden)->assertSessionHas('status', AtlasLink::NOT_LISTED);
        $this->assertNull($this->linked($hidden));
        // Never made by the site: a second lock.
        $this->force($hidden, $this->person);
        $this->actingAs($this->member)->get($this->page())->assertDontSee('Member of ERN')->assertDontSee('already linked')->assertDontSee($hidden->slug);
        // The question does not give the hidden member away either: the link left behind goes.
        $this->claim($this->member)->assertSessionHas('status', AtlasLink::LINKED);
        $this->assertSame([$this->person->id, null], [$this->linked($this->member), $this->linked($hidden)]);
    }

    public function test_somebody_who_left_or_was_hidden_after_the_link_blocks_nobody(): void
    {
        foreach (['membership_end_requested_at' => now(), 'approved_at' => null] as $column => $value) {
            $gone = $this->listed('Gone');
            $this->force($gone, $this->person);
            DB::table('users')->where('id', $gone->id)->update([$column => $value]);
            $this->claim($this->member->fresh())->assertSessionHas('status', AtlasLink::LINKED);
            $this->assertNull($this->linked($gone));
            $this->force($this->member, null);
        }
    }

    public function test_asking_to_leave_and_the_removal_happen_both_or_not_at_all(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create();
        $this->force($this->member, $this->person);
        $this->failAt('/^update .users. set .membership_end_requested_at.*researcher_id/');
        $this->actingAs($this->member->fresh())->post('/members/profile/end-membership', ['confirm' => '1'])->assertStatus(500);
        $this->assertNull($this->member->fresh()->membership_end_requested_at);
        $this->assertSame($this->person->id, $this->linked($this->member));

        $this->actingAs($this->member->fresh())->post('/members/profile/end-membership', ['confirm' => '1'])->assertRedirect('/members/profile');
        $this->assertNotNull($this->member->fresh()->membership_end_requested_at);
        $this->assertNull($this->linked($this->member));
    }

    public function test_a_failed_save_says_press_again_and_logs_no_ids(): void
    {
        $lines = [];
        Log::listen(function ($line) use (&$lines): void {
            $lines[] = $line->message.json_encode($line->context);
        });
        $this->failAt('/^update .users. set .researcher_id/');
        $this->claim($this->member)->assertRedirect($this->page())->assertSessionHas('status', 'Not saved. Please press again.');
        $this->assertNull($this->linked($this->member));

        $this->force($this->member, $this->person);
        $details = ['first_name' => 'Maja', 'last_name' => 'Sample', 'institution' => 'New University (example)', 'country' => 'Germany', 'career_stage' => User::CAREER_STAGES[0]];
        $this->failAt('/^update .users. set .researcher_id/');
        $this->actingAs($this->member->fresh())->put('/members/profile', $details)->assertRedirect('/members/profile')->assertSessionHas('status', 'Not saved. Please press again.');
        $this->assertTrue($this->member->fresh()->listed_in_directory);
        $this->assertSame($this->person->id, $this->linked($this->member));
        $this->get('/members/profile')->assertSee('New University (example)')->assertDontSee('name="listed_in_directory" value="1" checked', false);
        $this->assertCount(2, $lines);
        foreach ([$this->person->slug, 'Maja', 'New University', 'researcher_id'] as $personal) {
            $this->assertStringNotContainsString($personal, implode("\n", $lines));
        }
    }

    /** The next statement of this kind fails once, as in a deadlock. */
    private function failAt(string $pattern): void
    {
        $done = false;
        DB::listen(function ($query) use (&$done, $pattern): void {
            if (! $done && preg_match($pattern, $query->sql)) {
                $done = true;
                throw new QueryException('testing', $query->sql, [], new RuntimeException('Invented failure'));
            }
        });
    }

    // ---------- the ends of a link ----------

    public function test_switching_the_directory_off_and_asking_to_leave_remove_the_link(): void
    {
        Mail::fake();
        User::factory()->withRoles(Role::Admin)->create();
        $details = ['first_name' => 'Maja', 'last_name' => 'Sample', 'institution' => 'University (example)', 'country' => 'Germany', 'career_stage' => User::CAREER_STAGES[0]];
        // The member in hand was loaded before the link was made.
        $old = $this->member->fresh();
        $this->force($this->member, $this->person);
        $this->actingAs($old)->put('/members/profile', $details + ['listed_in_directory' => '1'])->assertSessionHasNoErrors()->assertSessionHas('status', 'Your details are saved.');
        $this->assertSame($this->person->id, $this->linked($this->member));
        $this->actingAs($this->member->fresh())->get('/members/profile')->assertSee('If you switch this off, your link to the atlas is removed.');
        $this->actingAs($old)->put('/members/profile', $details)->assertSessionHas('status', 'Your details are saved. Your link to the atlas is removed, because you are not in the member directory.');
        $this->assertNull($this->linked($this->member));

        $leaver = $this->listed('Lena');
        $this->force($leaver, $this->person);
        $this->actingAs($leaver)->post('/members/profile/end-membership', ['confirm' => '1'])->assertSessionHasNoErrors();
        $this->assertNotNull($leaver->fresh()->membership_end_requested_at);
        $this->assertNull($this->linked($leaver));
        $this->claim($leaver->fresh());
        $this->assertNull($this->linked($leaver));
    }

    public function test_an_objection_the_end_of_a_membership_and_a_deleted_person_empty_the_link(): void
    {
        $this->force($this->member, $this->person);
        Objection::store($this->person);
        $this->assertNull($this->linked($this->member));
        $this->claim($this->member)->assertNotFound();

        $second = $this->person('Bo Other');
        $this->force($this->member, $second);
        app(AnonymizeMember::class)($this->member->fresh(), now());
        $this->assertNull($this->linked($this->member));
        $this->assertSame(Researcher::SHOWN, $second->fresh()->state, 'The person stays: it comes from published works.');

        $third = $this->listed('Ole');
        $this->force($third, $second);
        $second->delete();
        $this->assertNull($this->linked($third));
    }

    public function test_separating_works_keeps_the_link(): void
    {
        $person = $this->person('Dana Many', 5);
        $this->force($this->member, $person);
        $work = DB::table('work_researchers')->where('researcher_id', $person->id)->first();
        $lead = User::factory()->withRoles(Role::DatabaseLead)->create();
        app(PeopleDesk::class)->separate($person->id, [$work->work_type.'-'.$work->work_id], ['name' => 'Dana Second', 'family_name' => 'Second', 'institution' => null], PeopleDesk::stamp($person), $lead);
        $this->assertSame(4, DB::table('work_researchers')->where('researcher_id', $person->id)->count());
        $this->assertSame($person->id, $this->linked($this->member));
    }

    // ---------- the claim ----------

    public function test_a_second_person_and_a_taken_person_are_refused(): void
    {
        $this->claim($this->member);
        $this->claim($this->member->fresh())->assertSessionHas('status', AtlasLink::SAME);
        $this->claim($this->member->fresh(), $this->person('Bo Other'))->assertSessionHas('status', AtlasLink::OTHER);
        $second = $this->listed('Noor');
        $this->claim($second)->assertSessionHas('status', AtlasLink::TAKEN);
        $this->assertSame([$this->person->id, null], [$this->linked($this->member), $this->linked($second)]);
        $this->expectException(UniqueConstraintViolationException::class);
        $this->force($second, $this->person);
    }

    public function test_two_members_at_once_give_one_link(): void
    {
        $second = $this->listed('Noor');
        $done = false;
        // Another member is quicker, right after the look whether the person is free.
        DB::listen(function ($query) use (&$done): void {
            if (! $done && preg_match('/^select \* .*users.*where .*researcher_id/', $query->sql)) {
                $done = true;
                $this->force($this->member, $this->person);
            }
        });
        $this->claim($second)->assertSessionHas('status', AtlasLink::TAKEN);
        $this->assertTrue($done);
        // In this test both write in one step, so both are taken back.
        $this->assertNull($this->linked($second));
    }

    /** @return array<string, array{string}> */
    public static function nobody(): array
    {
        return ['unknown' => ['unknown'], 'held' => ['held'], 'objected' => ['objected'], 'below four' => ['few']];
    }

    #[DataProvider('nobody')]
    public function test_somebody_without_a_public_page_answers_404(string $which): void
    {
        $person = $this->person('Bo Other', $which === 'few' ? 3 : 4);
        match ($which) {
            'held' => $person->forceFill(['state' => Researcher::HELD])->save(),
            'objected' => Objection::store($person),
            'unknown' => $person->delete(),
            default => null,
        };
        $this->actingAs($this->member)->get($this->page($person).'/this-is-me')->assertNotFound();
        $this->claim($this->member, $person)->assertNotFound();
        $this->assertNull($this->linked($this->member));
    }

    public function test_the_limit_of_ten_an_hour(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->claim($this->member)->assertRedirect();
        }
        $this->claim($this->member)->assertStatus(429);
        $this->claim($this->listed('Noor'))->assertRedirect();
    }

    // ---------- my details and the data ----------

    public function test_remove_touches_only_the_own_link(): void
    {
        $second = $this->listed('Noor');
        $this->force($this->member, $this->person);
        $this->force($second, $this->person('Bo Other'));
        $this->actingAs($second)->delete('/members/profile/atlas', ['id' => $this->member->id, 'researcher_id' => $this->person->id])
            ->assertRedirect('/members/profile')->assertSessionHas('status', 'The link is removed.');
        $this->assertSame([$this->person->id, null], [$this->linked($this->member), $this->linked($second)]);
        $this->actingAs($second->fresh())->delete('/members/profile/atlas')->assertSessionHas('status', 'The link is removed.');
    }

    public function test_my_details_say_the_same_for_every_reason_a_page_is_not_shown(): void
    {
        $this->actingAs($this->member)->get('/members/profile')->assertSee('Are you in the atlas?')->assertDontSee('Ada Example');
        $this->force($this->member, $this->person);
        $card = function (): string {
            preg_match('#<div class="x-card" id="my-atlas">.*?</form>#s', $this->same($this->actingAs($this->member->fresh())->get('/members/profile')->assertOk()), $found);

            return $found[0];
        };
        $this->assertStringContainsString('Signed-in members can open your researcher page from there.', $card());
        $this->person->forceFill(['state' => Researcher::HELD])->save();
        $held = $card();
        $this->assertStringContainsString('This page is not shown in the atlas at the moment.', $held);
        $this->person->forceFill(['state' => Researcher::SHOWN])->save();
        DB::table('work_researchers')->where('researcher_id', $this->person->id)->limit(1)->delete();
        $this->assertSame($held, $card());
    }

    public function test_the_download_names_the_person_without_ids(): void
    {
        $data = fn () => $this->actingAs($this->member->fresh())->get('/members/profile/data')->assertOk()->json();
        $this->assertArrayHasKey('atlas_person', $data());
        $this->assertNull($data()['atlas_person']);
        $this->force($this->member, $this->person);
        $this->assertSame(['name' => 'Ada Example', 'page' => $this->person->slug], $data()['atlas_person']);
        $this->assertArrayNotHasKey('researcher_id', $this->member->fresh()->toArray());
    }

    // ---------- nothing goes anywhere else ----------

    public function test_the_files_the_session_and_the_log_do_not_say_who_it_is(): void
    {
        $build = $this->built();
        $before = $this->everyByte();
        $lines = [];
        Log::listen(function ($line) use (&$lines): void {
            $lines[] = $line->message;
        });
        $this->actingAs($this->member)->get('/atlas');
        $this->get($this->page().'/this-is-me');
        $this->claim($this->member);
        $session = json_encode(array_diff_key(session()->all(), ['status' => 1]));
        $this->assertStringNotContainsString($this->person->slug, $session);
        $this->assertSame(url('/atlas'), session('_previous.url'));
        $this->assertSame([], $lines);
        $this->assertDatabaseCount('database_log', 0);
        $this->assertDatabaseCount('member_admin_log', 0);
        $this->assertSame($before, $this->everyByte());
        $this->assertSame($build, BuildStatus::current());
        $this->build();
        $this->assertStringNotContainsString($this->member->slug, $this->everyByte());
    }

    public function test_members_get_no_store_and_every_answer_noindex(): void
    {
        $this->app->instance('env', 'production');
        foreach ([$this->page(), $this->page().'/this-is-me'] as $address) {
            $answer = $this->actingAs($this->member)->get($address)->assertOk()->assertHeader('X-Robots-Tag', 'noindex');
            $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        }
        $this->claim($this->member)->assertHeader('X-Robots-Tag', 'noindex');
    }
}
