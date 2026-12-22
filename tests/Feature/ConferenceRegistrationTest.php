<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\ContentLog;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R4-02: the Registration tab hands the visitor over to the host; the conference team fills it in. */
class ConferenceRegistrationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ContentSeeder::class);
    }

    /** ERNC27 is in America/New_York. */
    private function fill(array $extra = []): Conference
    {
        $c = Conference::where('slug', 'ernc27')->firstOrFail();
        $c->forceFill($extra + [
            'registration_host' => 'Invented Host University (example)',
            'registration_button' => 'Register at Invented Host',
            'registration_url' => 'https://register.example.test/ernc27?a=1',
            'registration_opens_on' => '2027-04-03',
            'registration_facts' => [['label' => 'Opens', 'text' => 'Saturday 3 April 2027'], ['label' => 'Fees', 'text' => 'Announced later']],
        ])->save();

        return $c;
    }

    // The public tab.

    public function test_without_a_host_there_is_no_tab_and_the_address_is_404(): void
    {
        $this->get('/conferences/ernc27/registration')->assertNotFound();
        $this->get('/conferences/ernc27/call')->assertOk()->assertDontSee('Registration</a>', false);
    }

    public function test_the_tab_is_404_for_a_past_and_a_draft_conference(): void
    {
        $this->fill();
        $this->get('/conferences/ernc27/registration')->assertOk();

        Conference::where('slug', 'ernc27')->update(['status' => Conference::PAST]);
        $this->get('/conferences/ernc27/registration')->assertNotFound();

        Conference::where('slug', 'ernc27')->update(['status' => Conference::DRAFT]);
        $this->get('/conferences/ernc27/registration')->assertNotFound();
    }

    public function test_with_a_host_the_tab_shows_in_the_navigation_and_the_page_has_its_texts(): void
    {
        $this->travelTo('2027-03-01 12:00');
        $this->fill();

        $this->get('/conferences/ernc27/call')->assertOk()->assertSee('/conferences/ernc27/registration', false);
        $this->get('/conferences/ernc27/registration')->assertOk()
            ->assertSee('Registration is handled by Invented Host University (example)')
            ->assertSeeInOrder(['Opens', 'Saturday 3 April 2027', 'Fees', 'Announced later'])
            ->assertSee('What happens where')
            ->assertSee('Call for Abstracts, submission, review, program and your agenda')
            ->assertSee('At Invented Host University (example)')
            ->assertSee('Registration, payment and your receipt')
            ->assertSee('Questions about registration')
            ->assertSee('ernc@esportsresearch.net')
            ->assertSee('We pass questions on payment to the team at Invented Host University (example).')
            ->assertSee('Remind me')
            ->assertSee('Open the calendar')
            ->assertSee('href="'.route('events.index').'"', false);
    }

    public function test_the_questions_address_comes_from_the_config(): void
    {
        $this->fill();
        config(['ern.conference_email' => 'questions@example.test']);
        $this->get('/conferences/ernc27/registration')->assertSee('questions@example.test')->assertDontSee('ernc@esportsresearch.net');
    }

    public function test_before_the_opening_day_the_button_is_disabled_and_has_no_link(): void
    {
        // 02:59 UTC on 3 April is still 2 April 22:59 in New York (EDT).
        $this->travelTo('2027-04-03 02:59:00');
        $this->fill();

        $html = $this->get('/conferences/ernc27/registration')->assertOk()
            ->assertSee('The button opens the registration page of Invented Host University (example) from 3 April 2027.')
            ->assertDontSee('register.example.test')
            ->getContent();
        $this->assertMatchesRegularExpression('/<button type="button" class="btn btn-primary" disabled aria-disabled="true">Register at Invented Host<\/button>/', $html);
        $this->assertStringNotContainsString('target="_blank"', $this->main($html));
    }

    /** The page without the footer (its social links open in new tabs). */
    private function main(string $html): string
    {
        return substr($html, 0, (int) strpos($html, '<footer'));
    }

    public function test_on_the_opening_day_in_the_conferences_zone_the_button_is_a_link(): void
    {
        // 04:00 UTC on 3 April is midnight in New York (EDT): the day has begun there.
        $this->travelTo('2027-04-03 04:00:00');
        $this->fill();

        $html = $this->get('/conferences/ernc27/registration')->assertOk()->getContent();
        $this->assertStringContainsString('href="https://register.example.test/ernc27?a=1" target="_blank" rel="noopener noreferrer">Register at Invented Host<span class="x-vh"> (opens in a new tab)</span></a>', $html);
        $this->assertStringNotContainsString('disabled', $this->main($html));
        $this->assertStringNotContainsString('The button opens the registration page', $html);
    }

    public function test_the_zone_decides_not_the_server_clock(): void
    {
        // 23:30 UTC on 2 April is already 3 April in Tokyo, but still 2 April in New York.
        $this->travelTo('2027-04-02 23:30:00');
        $this->fill();
        $this->get('/conferences/ernc27/registration')->assertDontSee('register.example.test');

        Conference::where('slug', 'ernc27')->update(['timezone' => 'Asia/Tokyo']);
        $this->get('/conferences/ernc27/registration')->assertSee('register.example.test');
    }

    public function test_a_later_day_keeps_the_link(): void
    {
        $this->travelTo('2027-09-01 10:00:00');
        $this->fill();
        $this->get('/conferences/ernc27/registration')->assertSee('href="https://register.example.test/ernc27?a=1"', false);
    }

    public function test_without_an_opening_day_the_link_shows_at_once_and_without_an_address_the_button_stays_disabled(): void
    {
        $this->travelTo('2027-01-01 10:00:00');
        $this->fill(['registration_opens_on' => null]);
        $this->get('/conferences/ernc27/registration')->assertSee('href="https://register.example.test/ernc27?a=1"', false)
            ->assertSee('The events calendar lists the dates of the conference.');

        Conference::where('slug', 'ernc27')->update(['registration_url' => null]);
        $html = $this->get('/conferences/ernc27/registration')->getContent();
        $this->assertStringNotContainsString('target="_blank"', $this->main($html));
        $this->get('/conferences/ernc27/registration')
            ->assertSee('The button will open the registration page of Invented Host University (example) when it is ready.')
            ->assertSee('disabled', false);
    }

    public function test_the_button_text_falls_back_to_register_at_the_host(): void
    {
        $this->travelTo('2027-09-01 10:00:00');
        $this->fill(['registration_button' => null]);
        $this->get('/conferences/ernc27/registration')->assertSee('>Register at Invented Host University (example)<span class="x-vh"> (opens in a new tab)</span></a>', false);
    }

    public function test_text_from_the_form_is_escaped(): void
    {
        $this->fill(['registration_host' => '<script>alert(1)</script>']);
        $this->get('/conferences/ernc27/registration')->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_the_page_holds_no_form_that_posts_anywhere(): void
    {
        $this->fill();
        $html = $this->get('/conferences/ernc27/registration')->assertOk()->getContent();
        $main = substr($html, (int) strpos($html, 'x-hero-conf'));
        $this->assertDoesNotMatchRegularExpression('/<form\b[^>]*method="post"/i', $main);
        $this->assertStringNotContainsString('<form', substr($main, 0, (int) strpos($main, '</main>') ?: null));
    }

    // The edit form.

    private function team(): User
    {
        return User::factory()->withRoles(Role::ConferenceTeam)->create();
    }

    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return $override + [
            'theme' => 'Think & Do: An invented line', 'place' => 'Invented hall (example)', 'mode' => 'In person', 'host' => 'Invented Host',
            'start_date' => '2027-11-09', 'end_date' => '2027-11-11', 'status' => 'upcoming', 'timezone' => 'America/New_York', 'time_label' => 'Raleigh time',
            'registration_host' => 'Invented Host University (example)', 'registration_button' => 'Register at Invented Host',
            'registration_url' => 'https://register.example.test/ernc27', 'registration_opens_on' => '2027-04-03',
            'registration_facts' => [['label' => 'Opens', 'text' => 'Saturday 3 April 2027'], ['label' => '', 'text' => '']],
        ];
    }

    public function test_the_team_saves_the_registration_fields_and_the_form_shows_them(): void
    {
        $this->actingAs($this->team())->put('/admin/conference/ernc27', $this->payload())->assertRedirect('/admin/conference')->assertSessionHasNoErrors();

        $c = Conference::where('slug', 'ernc27')->firstOrFail();
        $this->assertSame('Invented Host University (example)', $c->registration_host);
        $this->assertSame('https://register.example.test/ernc27', $c->registration_url);
        $this->assertSame('2027-04-03', $c->registration_opens_on->toDateString());
        $this->assertSame([['label' => 'Opens', 'text' => 'Saturday 3 April 2027']], $c->registration_facts);
        $this->assertSame(1, ContentLog::where('kind', ContentLog::KIND_CONFERENCE)->where('action', ContentLog::EDITED)->count());

        $this->actingAs($this->team())->get('/admin/conference/ernc27')->assertOk()
            ->assertSee('Registration')->assertSee('Address of the host&#039;s registration page', false)
            ->assertSee('value="https://register.example.test/ernc27"', false);
    }

    public function test_emptying_the_host_removes_the_tab_and_a_form_without_the_fields_keeps_them(): void
    {
        $this->fill();
        $old = $this->payload();
        foreach (array_keys($old) as $k) {
            if (str_starts_with($k, 'registration_')) {
                unset($old[$k]);
            }
        }
        $this->actingAs($this->team())->put('/admin/conference/ernc27', $old)->assertSessionHasNoErrors();
        $this->assertSame('Invented Host University (example)', Conference::where('slug', 'ernc27')->value('registration_host'));
        $this->assertCount(2, Conference::where('slug', 'ernc27')->firstOrFail()->registration_facts);

        $this->actingAs($this->team())->put('/admin/conference/ernc27', $this->payload([
            'registration_host' => '', 'registration_button' => '', 'registration_url' => '', 'registration_opens_on' => '', 'registration_facts' => [],
        ]))->assertSessionHasNoErrors();
        $c = Conference::where('slug', 'ernc27')->firstOrFail();
        $this->assertNull($c->registration_host);
        $this->assertNull($c->registration_url);
        $this->assertNull($c->registration_facts);
        $this->get('/conferences/ernc27/registration')->assertNotFound();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refusedValues(): array
    {
        $many = array_map(fn ($i) => ['label' => 'L'.$i, 'text' => 'T'.$i], range(1, 9));

        return [
            'http address' => [['registration_url' => 'http://register.example.test/'], 'registration_url'],
            'javascript address' => [['registration_url' => 'javascript:alert(1)'], 'registration_url'],
            'data address' => [['registration_url' => 'data:text/html,hello'], 'registration_url'],
            'user part' => [['registration_url' => 'https://user@register.example.test/'], 'registration_url'],
            'user and password' => [['registration_url' => 'https://user:secret@register.example.test/'], 'registration_url'],
            'user part in disguise' => [['registration_url' => 'https://register.example.test@evil.example.test/'], 'registration_url'],
            'backslash' => [['registration_url' => 'https://register.example.test\\@evil.example.test/'], 'registration_url'],
            'a space' => [['registration_url' => 'https://register.example.test/a b'], 'registration_url'],
            'no host' => [['registration_url' => 'https:///path'], 'registration_url'],
            'no scheme' => [['registration_url' => 'register.example.test/ernc27'], 'registration_url'],
            'protocol relative' => [['registration_url' => '//register.example.test/'], 'registration_url'],
            '501 characters' => [['registration_url' => 'https://register.example.test/'.str_repeat('a', 501 - 30)], 'registration_url'],
            'a list' => [['registration_url' => ['https://register.example.test/']], 'registration_url'],
            'encoded at sign' => [['registration_url' => 'https://evil.test%40good.test/'], 'registration_url'],
            'cyrillic look-alike' => [['registration_url' => "https://\u{0430}pple.test/"], 'registration_url'],
            'punycode host' => [['registration_url' => 'https://xn--pple-43d.test/'], 'registration_url'],
            'right-to-left override' => [['registration_url' => "https://good.test/\u{202E}txt"], 'registration_url'],
            'no-break space' => [['registration_url' => "https://good.test/a\u{00A0}b"], 'registration_url'],
            'quote in host' => [['registration_url' => 'https://a"onmouseover="x/'], 'registration_url'],
            'facts without host' => [['registration_host' => '', 'registration_button' => '', 'registration_url' => '', 'registration_opens_on' => ''], 'registration_host'],
            'host too long' => [['registration_host' => str_repeat('h', 121)], 'registration_host'],
            'address without host' => [['registration_host' => ''], 'registration_host'],
            'button too long' => [['registration_button' => str_repeat('b', 61)], 'registration_button'],
            'not a date' => [['registration_opens_on' => 'soon'], 'registration_opens_on'],
            'nine facts' => [['registration_facts' => $many], 'registration_facts'],
            'label without text' => [['registration_facts' => [['label' => 'Fees', 'text' => '']]], 'registration_facts.0.text'],
            'text without label' => [['registration_facts' => [['label' => '', 'text' => 'Free']]], 'registration_facts.0.label'],
            'label too long' => [['registration_facts' => [['label' => str_repeat('l', 61), 'text' => 'x']]], 'registration_facts.0.label'],
            'text too long' => [['registration_facts' => [['label' => 'x', 'text' => str_repeat('t', 301)]]], 'registration_facts.0.text'],
        ];
    }

    #[DataProvider('refusedValues')]
    public function test_wrong_values_are_refused_and_nothing_is_stored(array $override, string $field): void
    {
        $before = Conference::where('slug', 'ernc27')->firstOrFail()->toArray();
        $logs = ContentLog::count();

        $this->actingAs($this->team())->put('/admin/conference/ernc27', $this->payload($override))->assertSessionHasErrors($field);

        $this->assertSame($before, Conference::where('slug', 'ernc27')->firstOrFail()->toArray());
        $this->assertSame($logs, ContentLog::count());
    }

    public function test_the_limits_themselves_pass(): void
    {
        $facts = array_map(fn ($i) => ['label' => str_repeat('l', 60), 'text' => str_repeat('t', 300)], range(1, 8));
        $url = 'https://register.example.test/'.str_repeat('a', 500 - 30);
        $this->assertSame(500, strlen($url));

        $this->actingAs($this->team())->put('/admin/conference/ernc27', $this->payload([
            'registration_host' => str_repeat('h', 120), 'registration_button' => str_repeat('b', 60), 'registration_url' => $url, 'registration_facts' => $facts,
        ]))->assertSessionHasNoErrors();
        $this->assertSame(8, count(Conference::where('slug', 'ernc27')->firstOrFail()->registration_facts));
    }

    public function test_an_at_sign_in_the_path_is_fine(): void
    {
        $this->actingAs($this->team())->put('/admin/conference/ernc27', $this->payload(['registration_url' => 'https://good.test/@page']))->assertSessionHasNoErrors();
        $this->assertSame('https://good.test/@page', Conference::where('slug', 'ernc27')->value('registration_url'));
    }

    public function test_a_saved_address_is_https_only_in_the_page(): void
    {
        $this->actingAs($this->team())->put('/admin/conference/ernc27', $this->payload(['registration_opens_on' => '2020-01-01']))->assertSessionHasNoErrors();
        $this->get('/conferences/ernc27/registration')->assertSee('href="https://register.example.test/ernc27"', false);
    }

    // Access on the edit form (the release rule).

    private function send(?User $user, string $method): TestResponse
    {
        $client = $user ? $this->actingAs($user) : $this;

        return $method === 'get' ? $client->get('/admin/conference/ernc27') : $client->put('/admin/conference/ernc27', $this->payload(['registration_host' => 'Changed Host']));
    }

    #[DataProvider('methods')]
    public function test_the_conference_team_and_an_admin_pass(string $method, int $status): void
    {
        $this->send($this->team(), $method)->assertStatus($status);
        $this->send(User::factory()->withRoles(Role::Admin)->create(), $method)->assertStatus($status);
    }

    #[DataProvider('methods')]
    public function test_other_roles_are_refused_with_403_and_nothing_changes(string $method, int $status): void
    {
        $before = Conference::orderBy('id')->get()->toJson();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->send(User::factory()->withRoles(...$roles)->create(), $method)->assertForbidden();
        }
        $this->send(User::factory()->unapproved()->withRoles(Role::ConferenceTeam)->create(), $method)->assertForbidden();
        $this->assertSame($before, Conference::orderBy('id')->get()->toJson());
    }

    #[DataProvider('methods')]
    public function test_a_guest_is_sent_to_sign_in(string $method, int $status): void
    {
        $before = Conference::orderBy('id')->get()->toJson();
        $this->send(null, $method)->assertRedirect('/members/sign-in');
        $this->assertSame($before, Conference::orderBy('id')->get()->toJson());
    }

    /** @return array<string, array{string, int}> */
    public static function methods(): array
    {
        return ['show the form' => ['get', 200], 'save the form' => ['put', 302]];
    }

    // The migration.

    public function test_the_new_columns_are_empty_for_existing_conferences(): void
    {
        foreach (Conference::all() as $c) {
            $this->assertNull($c->registration_host);
            $this->assertNull($c->registration_url);
            $this->assertNull($c->registration_opens_on);
            $this->assertNull($c->registration_facts);
            $this->assertFalse($c->hasRegistration());
        }
    }
}
