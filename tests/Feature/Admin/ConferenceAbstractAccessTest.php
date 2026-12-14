<?php

namespace Tests\Feature\Admin;

use App\Conference\AbstractRecording;
use App\Enums\Role;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-04: who may use the twelve abstract addresses of the Conference tab. Invented abstracts only. */
class ConferenceAbstractAccessTest extends TestCase
{
    use RefreshDatabase;

    private Conference $conference;

    private ConferenceAbstract $abstract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-12 12:00');
        $this->conference = Conference::factory()->upcoming()->create(['slug' => 'ernc26', 'name' => 'ERNC26']);
        $this->abstract = ConferenceAbstract::factory()->for($this->conference)->create(['position' => 1]);
    }

    /** @return array<string, array{string, string, int}> method, address ({a} the abstract), status for an allowed person */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/conference/ernc26/abstracts', 200],
            'new' => ['get', '/admin/conference/ernc26/abstracts/new', 200],
            'add' => ['post', '/admin/conference/ernc26/abstracts/new', 302],
            'publish all drafts page' => ['get', '/admin/conference/ernc26/abstracts/publish-drafts', 200],
            'publish all drafts' => ['post', '/admin/conference/ernc26/abstracts/publish-drafts', 302],
            'edit' => ['get', '/admin/conference/ernc26/abstracts/{a}', 200],
            'save' => ['put', '/admin/conference/ernc26/abstracts/{a}', 302],
            'save the recording' => ['put', '/admin/conference/ernc26/abstracts/{a}/recording', 302],
            'publish' => ['post', '/admin/conference/ernc26/abstracts/{a}/publish', 302],
            'hide' => ['post', '/admin/conference/ernc26/abstracts/{a}/hide', 302],
            'delete page' => ['get', '/admin/conference/ernc26/abstracts/{a}/delete', 200],
            'delete' => ['delete', '/admin/conference/ernc26/abstracts/{a}', 302],
        ];
    }

    /** @return array<string, array{string, string, int}> */
    public static function nonDeleteAddresses(): array
    {
        return array_filter(self::addresses(), fn (array $row) => ! str_ends_with($row[1], '/delete') && ! ($row[0] === 'delete'));
    }

    /** @return array<string, array{string, string, int}> */
    public static function deleteAddresses(): array
    {
        return array_diff_key(self::addresses(), self::nonDeleteAddresses());
    }

    /** @return array<string, mixed> */
    private function body(string $method, string $address): array
    {
        if ($method === 'post' && str_contains($address, 'publish-drafts')) {
            return ['count' => ConferenceAbstract::where('status', 'draft')->count()];
        }
        if ($method === 'put' && str_ends_with($address, '/recording')) {
            return ['recording_form' => '1', 'recording_stamp' => AbstractRecording::fingerprint($this->abstract->fresh()), 'recording_minutes' => '20'];
        }
        if (in_array($method, ['post', 'put'], true) && ! str_ends_with($address, '/publish') && ! str_ends_with($address, '/hide')) {
            return [
                'title' => 'An invented changed title', 'byline' => 'Invented Author, Example University (example)', 'format' => 'talk',
                'position' => '3', 'sections' => [['heading' => 'Introduction', 'text' => 'An invented text.']],
            ];
        }

        return [];
    }

    private function send(?User $user, string $method, string $address, bool $fresh = false): TestResponse
    {
        $address = str_replace('{a}', (string) $this->abstract->id, $address);
        $client = $user ? $this->actingAs($user) : $this;
        if ($fresh) {
            $client = $client->withSession(['auth.password_confirmed_at' => now()->unix()]);
        }

        return $client->{$method}($address, $this->body($method, $address));
    }

    private function snapshot(): string
    {
        return json_encode([ConferenceAbstract::orderBy('id')->get()->toArray(), ContentLog::count()]);
    }

    #[DataProvider('nonDeleteAddresses')]
    public function test_the_conference_team_and_an_admin_pass(string $method, string $address, int $status): void
    {
        $this->send(User::factory()->withRoles(Role::ConferenceTeam)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->send(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method, $address, fresh: true)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_conference_team_member_is_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->send(User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(), $method, $address, fresh: true)->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('deleteAddresses')]
    public function test_the_conference_team_gets_403_on_delete_before_any_password_page(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $team = User::factory()->withRoles(Role::ConferenceTeam)->create();

        $response = $this->send($team, $method, $address);

        $response->assertForbidden();
        $this->assertNull(session('url.intended'));
        $this->assertSame($before, $this->snapshot());
        $this->assertDatabaseHas('conference_abstracts', ['id' => $this->abstract->id]);
    }

    #[DataProvider('deleteAddresses')]
    public function test_an_admin_is_asked_for_the_password_on_delete_when_the_check_is_older_than_15_minutes(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $address = str_replace('{a}', (string) $this->abstract->id, $address);

        // No check at all, then one that is 16 minutes old.
        $this->actingAs($admin)->{$method}($address)->assertRedirect(route('password.confirm'));
        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->unix()])->actingAs($admin)->{$method}($address)->assertRedirect(route('password.confirm'));

        $this->assertSame($before, $this->snapshot());
    }

    public function test_an_admin_with_a_fresh_password_check_sees_the_delete_page_and_deletes(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $address = '/admin/conference/ernc26/abstracts/'.$this->abstract->id;

        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)->get($address.'/delete')->assertOk();
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)->delete($address)->assertRedirect('/admin/conference/ernc26/abstracts');

        $this->assertDatabaseMissing('conference_abstracts', ['id' => $this->abstract->id]);
    }

    #[DataProvider('addresses')]
    public function test_an_abstract_of_another_conference_answers_404_on_every_abstract_address(string $method, string $address, int $status = 0): void
    {
        if (! str_contains($address, '{a}')) {
            $this->assertTrue(true);

            return;
        }
        $other = Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);
        $foreign = ConferenceAbstract::factory()->for($other)->create();
        $before = $this->snapshot();
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $address = str_replace('{a}', (string) $foreign->id, $address);
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)->{$method}($address, $this->body($method, $address))->assertNotFound();

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('addresses')]
    public function test_an_unknown_conference_or_abstract_answers_404(string $method, string $address, int $status = 0): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $client = fn () => $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin);
        $before = $this->snapshot();

        $unknownConference = str_replace(['ernc26', '{a}'], ['nope', (string) $this->abstract->id], $address);
        $client()->{$method}($unknownConference, $this->body($method, $unknownConference))->assertNotFound();

        if (str_contains($address, '{a}')) {
            $unknownAbstract = str_replace('{a}', '999999', $address);
            $client()->{$method}($unknownAbstract, $this->body($method, $unknownAbstract))->assertNotFound();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_get_on_the_recording_address_is_not_allowed(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        $this->actingAs($admin)->get('/admin/conference/ernc26/abstracts/'.$this->abstract->id.'/recording')->assertStatus(405);
    }

    public function test_a_non_numeric_abstract_id_answers_404(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();

        foreach (['get' => '', 'put' => '', 'delete' => '', 'post' => '/publish'] as $method => $tail) {
            $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)
                ->{$method}('/admin/conference/ernc26/abstracts/abc'.$tail)->assertNotFound();
        }
        $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)->get('/admin/conference/ernc26/abstracts/1x/delete')->assertNotFound();
    }

    public function test_reviewers_and_final_editors_see_the_tab_without_counts_or_abstract_links(): void
    {
        // A reviewer sees the link "My reviews" (R5-09). A final editor sees the Submissions card instead (R5-07), and neither sees abstracts.
        $this->actingAs(User::factory()->withRoles(Role::Reviewer)->create())->get('/admin/conference')->assertOk()
            ->assertSee('My reviews')->assertSee('href="'.route('admin.conference.reviews.index').'"', false)
            ->assertDontSee('/abstracts')
            ->assertDontSee('1 abstract')
            ->assertDontSee($this->conference->theme);

        $this->actingAs(User::factory()->withRoles(Role::FinalEditor)->create())->get('/admin/conference')->assertOk()
            ->assertSee('No conference takes submissions on this site yet.')
            ->assertDontSee('/abstracts')
            ->assertDontSee('1 abstract')
            ->assertDontSee($this->conference->theme);
    }
}
