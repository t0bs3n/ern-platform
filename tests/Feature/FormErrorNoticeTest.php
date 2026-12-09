<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Conference;
use App\Models\News;
use App\Models\Publication;
use App\Models\User;
use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * R1-52: a refused form shows a notice at the top of the main content, with a link to the first marked field.
 * The first word depends on the situation: saved, signed in, sent, confirmed.
 */
class FormErrorNoticeTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'the-old-password-2026';

    /** @return list<\DOMElement> */
    private function find(TestResponse $response, string $query): array
    {
        $dom = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML($response->getContent());
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return iterator_to_array((new \DOMXPath($dom))->query($query), false);
    }

    private const NOTICE = '//*[@role="alert"][contains(concat(" ",normalize-space(@class)," ")," x-formerr ")]';

    /** The notice is there once, in main, before the first form, and links to the one element with that id. */
    private function assertNotice(TestResponse $response, string $lead, string $id, int $marked = 1): void
    {
        $response->assertOk();
        $this->assertCount(1, $this->find($response, '//*[@role="alert"]'), 'exactly one alert on the page');
        $notices = $this->find($response, self::NOTICE);
        $this->assertCount(1, $notices, 'exactly one notice');
        $this->assertCount(1, $this->find($response, '//main'.self::NOTICE), 'the notice is inside main');
        $this->assertSame([], $this->find($response, '//form'.self::NOTICE), 'the notice is not inside a form');
        $this->assertCount(0, $this->find($response, '//main//form[following::*[@role="alert"][contains(@class,"x-formerr")]]'), 'no form comes before the notice');

        $links = $this->find($response, self::NOTICE.'//a');
        $this->assertCount(1, $links);
        $this->assertSame('#'.$id, $links[0]->getAttribute('href'));
        $this->assertSame('Please check the marked '.($marked === 1 ? 'field' : 'fields').'.', trim($links[0]->textContent));
        $this->assertSame($lead, trim($this->find($response, self::NOTICE.'//strong')[0]->textContent));

        $targets = $this->find($response, '//*[@id="'.$id.'"]');
        $this->assertCount(1, $targets, 'exactly one element has the id '.$id);
    }

    private function assertNoNotice(TestResponse $response): void
    {
        $this->assertSame([], $this->find($response, '//*[contains(@class,"x-formerr")]'));
        $this->assertStringNotContainsString('Please check the marked', $response->getContent());
    }

    private function member(array $attributes = []): User
    {
        return User::factory()->create(['password' => Hash::make(self::PASSWORD)] + $attributes);
    }

    // Profile

    public function test_a_wrong_current_password_in_change_password_links_to_its_field(): void
    {
        $member = $this->member();
        $page = $this->actingAs($member)->from('/members/profile')->followingRedirects()
            ->put('/members/profile/password', ['current_password' => 'wrong', 'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026']);

        $this->assertNotice($page, 'Not saved.', 'f-pw-current');
        $page->assertSee('The password is not right.');
        $this->assertSame('x-err', $this->find($page, '//*[@id="f-pw-current-err"]')[0]->getAttribute('class'));
    }

    public function test_two_different_new_passwords_link_to_the_new_password_field(): void
    {
        $page = $this->actingAs($this->member())->from('/members/profile')->followingRedirects()
            ->put('/members/profile/password', ['current_password' => self::PASSWORD, 'password' => 'A-new-password-2026', 'password_confirmation' => 'Another-password-2026']);

        $this->assertNotice($page, 'Not saved.', 'f-pw-new');
        $page->assertSee('The two passwords differ.');
    }

    public function test_a_wrong_password_in_sign_out_other_sessions_links_to_its_field(): void
    {
        $page = $this->actingAs($this->member())->from('/members/profile')->followingRedirects()
            ->post('/members/profile/other-sessions', ['password' => 'wrong']);

        $this->assertNotice($page, 'Not saved.', 'f-so-password');
    }

    public function test_too_many_password_tries_still_show_the_notice(): void
    {
        $member = $this->member();
        for ($i = 0; $i < 6; $i++) {
            $page = $this->actingAs($member)->from('/members/profile')->followingRedirects()
                ->put('/members/profile/password', ['current_password' => 'wrong', 'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026']);
        }

        $this->assertNotice($page, 'Not saved.', 'f-pw-current');
        $page->assertSee('Too many tries');
    }

    public function test_a_refused_details_form_links_to_the_first_marked_field(): void
    {
        $page = $this->actingAs($this->member())->from('/members/profile')->followingRedirects()
            ->put('/members/profile', ['first_name' => 'Ada', 'last_name' => 'Example', 'orcid' => '1234', 'country' => 'Norway', 'city' => 'Kristiansand']);

        $page->assertOk()->assertSee('<strong>Not saved.</strong>', false);
        $this->assertCount(1, $this->find($page, self::NOTICE));
        $href = $this->find($page, self::NOTICE.'//a')[0]->getAttribute('href');
        $this->assertCount(1, $this->find($page, '//*[@id="'.ltrim($href, '#').'"][@aria-invalid="true"]'));
    }

    public function test_a_refused_email_change_links_to_the_new_address_field(): void
    {
        $page = $this->actingAs($this->member())->from('/members/profile')->followingRedirects()
            ->post('/members/profile/email', ['new_email' => 'not-an-address', 'current_password' => self::PASSWORD]);

        $this->assertNotice($page, 'Not saved.', 'f-new_email');
    }

    public function test_a_refused_end_request_links_to_the_checkbox(): void
    {
        $page = $this->actingAs($this->member())->from('/members/profile')->followingRedirects()
            ->post('/members/profile/end-membership', []);

        $this->assertNotice($page, 'Not saved.', 'f-confirm');
        $this->assertCount(1, $this->find($page, '//*[@id="f-confirm"][@aria-invalid="true"]'));
    }

    public function test_only_the_refused_profile_form_is_marked(): void
    {
        $page = $this->actingAs($this->member())->from('/members/profile')->followingRedirects()
            ->put('/members/profile/password', ['current_password' => 'wrong', 'password' => 'A-new-password-2026', 'password_confirmation' => 'A-new-password-2026']);

        $this->assertCount(1, $this->find($page, '//*[@aria-invalid="true"]'));
        $this->assertCount(1, $this->find($page, '//*[@id="f-pw-current"][@aria-invalid="true"]'));
        $this->assertCount(0, $this->find($page, '//*[@id="f-current_password"][@aria-invalid="true"]'));
    }

    public function test_an_accepted_profile_save_shows_no_notice(): void
    {
        $member = $this->member();
        $page = $this->actingAs($member)->from('/members/profile')->followingRedirects()
            ->put('/members/profile', [
                'first_name' => $member->first_name, 'last_name' => $member->last_name, 'institution' => 'Example University (example)',
                'country' => 'Norway', 'city' => 'Kristiansand', 'career_stage' => 'PhD student', 'interests' => 'Esports', 'orcid' => '',
            ]);

        $page->assertOk()->assertSee('Your details are saved.');
        $this->assertNoNotice($page);
    }

    // Application

    /** @return array<string, string> */
    private function application(array $override = []): array
    {
        return $override + [
            'first_name' => 'Ada', 'last_name' => 'Example', 'email' => 'ada@example.test',
            'institution' => 'Example University (example)', 'country' => 'Norway', 'city' => 'Kristiansand',
            'career_stage' => 'PhD student', 'interests' => 'Esports psychology', 'discord_name' => 'ada.example', 'agree' => '1',
        ];
    }

    public function test_an_empty_application_links_to_the_first_field_and_says_fields(): void
    {
        Mail::fake();
        $page = $this->from('/join')->followingRedirects()->post('/join', []);

        $this->assertNotice($page, 'Not sent.', 'f-first_name', 2);
    }

    public function test_a_refused_concern_report_says_not_sent_and_links_to_the_first_list(): void
    {
        config(['ern.concern.address' => 'ombudsperson@example.test']);
        $page = $this->post('/report-a-concern', ['concern_description' => 'Kept text.']);

        $page->assertStatus(422);
        $this->assertSame(1, count($this->find($page, self::NOTICE)));
        $this->assertSame('Not sent.', trim($this->find($page, self::NOTICE.'//strong')[0]->textContent));
        $this->assertSame('#f-concern_events', $this->find($page, self::NOTICE.'//a')[0]->getAttribute('href'));
        $this->assertCount(1, $this->find($page, '//*[@id="f-concern_events"]'));
        $this->assertCount(1, $this->find($page, '//*[@id="f-concern_type-err"]'));
    }

    public function test_one_wrong_field_in_the_application_says_field(): void
    {
        Mail::fake();
        $page = $this->from('/join')->followingRedirects()->post('/join', $this->application(['country' => '']));

        $this->assertNotice($page, 'Not sent.', 'f-country');
    }

    public function test_a_missing_agreement_links_to_the_checkbox(): void
    {
        Mail::fake();
        $data = $this->application();
        unset($data['agree']);
        $page = $this->from('/join')->followingRedirects()->post('/join', $data);

        $this->assertNotice($page, 'Not sent.', 'f-agree');
        $this->assertCount(1, $this->find($page, '//*[@id="f-agree"][@aria-invalid="true"]'));
    }

    public function test_an_accepted_application_shows_no_notice(): void
    {
        Mail::fake();
        $page = $this->from('/join')->followingRedirects()->post('/join', $this->application());

        $this->assertNoNotice($page);
    }

    // Sign-in and account pages

    public function test_a_wrong_sign_in_links_to_the_address_field(): void
    {
        $member = $this->member();
        $page = $this->from('/members/sign-in')->followingRedirects()->post('/members/sign-in', ['email' => $member->email, 'password' => 'wrong']);

        $this->assertNotice($page, 'Not signed in.', 'f-email');
    }

    public function test_a_successful_sign_in_shows_no_notice(): void
    {
        $member = $this->member();
        $page = $this->followingRedirects()->post('/members/sign-in', ['email' => $member->email, 'password' => self::PASSWORD]);

        $page->assertOk();
        $this->assertNoNotice($page);
    }

    public function test_a_wrong_two_factor_code_says_not_signed_in(): void
    {
        $member = User::factory()->withTwoFactor()->create(['email' => 'carla@example.test']);
        $this->post('/members/sign-in', ['email' => $member->email, 'password' => 'password'])->assertRedirect('/members/two-factor-challenge');
        $page = $this->from('/members/two-factor-challenge')->followingRedirects()->post('/members/two-factor-challenge', ['code' => '000000']);

        $this->assertNotice($page, 'Not signed in.', 'f-code');
    }

    public function test_an_empty_forgotten_password_form_says_not_sent(): void
    {
        $page = $this->from('/members/forgot-password')->followingRedirects()->post('/members/forgot-password', []);

        $this->assertNotice($page, 'Not sent.', 'f-email');
    }

    public function test_a_wrong_password_check_says_not_confirmed(): void
    {
        $page = $this->actingAs($this->member())->from('/members/confirm-password')->followingRedirects()
            ->post('/members/confirm-password', ['password' => 'wrong']);

        $this->assertNotice($page, 'Not confirmed.', 'f-password');
    }

    public function test_a_wrong_two_factor_setup_code_says_not_confirmed(): void
    {
        $member = $this->member();
        $this->actingAs($member)->post('/members/two-factor');
        $page = $this->from('/members/two-factor')->followingRedirects()->post('/members/two-factor/confirm', ['code' => '123456']);

        $this->assertNotice($page, 'Not confirmed.', 'f-code');
    }

    public function test_the_other_forms_with_a_set_password_keep_the_default_wording(): void
    {
        $page = $this->from('/members/reset-password/x')->followingRedirects()->post('/members/reset-password', ['email' => 'nobody@example.test', 'token' => 'x', 'password' => 'a-long-password-2026', 'password_confirmation' => 'different-password-2026']);

        $this->assertNotice($page, 'Not saved.', 'f-email');
    }

    // Admin

    private function admin(): User
    {
        return User::factory()->withRoles(Role::Admin)->create();
    }

    /** @return array<string, array{string, string, string, string}> */
    public static function adminForms(): array
    {
        return [
            'news' => ['post', '/admin/content/news/new', '/admin/content/news', 'f-title'],
            'page' => ['post', '/admin/content/pages/new', '/admin/content/pages', 'f-title'],
            'event' => ['post', '/admin/content/events/new', '/admin/content/events', 'f-title'],
            'team' => ['post', '/admin/content/people/new', '/admin/content/people', 'f-group'],
            'database entry' => ['post', '/admin/database/entries/new', '/admin/database/entries', 'f-type'],
        ];
    }

    #[DataProvider('adminForms')]
    public function test_admin_forms_link_to_their_first_marked_field(string $method, string $form, string $action, string $id): void
    {
        $page = $this->actingAs($this->admin())->from($form)->followingRedirects()->{$method}($action, []);

        $page->assertOk();
        $this->assertCount(1, $this->find($page, self::NOTICE));
        $this->assertSame('#'.$id, $this->find($page, self::NOTICE.'//a')[0]->getAttribute('href'));
        $this->assertCount(1, $this->find($page, '//*[@id="'.$id.'"]'));
        $this->assertSame('Not saved.', trim($this->find($page, self::NOTICE.'//strong')[0]->textContent));
    }

    public function test_a_wrong_choice_in_a_group_links_to_its_fieldset(): void
    {
        $page = $this->actingAs($this->admin())->from('/admin/content/news/new')->followingRedirects()
            ->post('/admin/content/news', ['title' => 'A fine post', 'summary' => 'Short.', 'body' => 'Text.', 'status' => 'not-a-choice']);

        $this->assertNotice($page, 'Not saved.', 'f-status');
        $this->assertSame('fieldset', $this->find($page, '//*[@id="f-status"]')[0]->tagName);
        $this->assertCount(1, $this->find($page, '//*[@id="f-status"]'));
        $page->assertSee('id="f-status-err"', false);
    }

    public function test_a_wrong_key_date_is_marked_and_linked(): void
    {
        $this->seed(ContentSeeder::class);
        $conference = Conference::firstOrFail();
        $rows = [['label' => 'Deadline', 'date' => 'not a date']];
        $page = $this->actingAs($this->admin())->from(route('admin.conference.edit', $conference))->followingRedirects()
            ->put(route('admin.conference.update', $conference), ['key_dates' => $rows]);

        $page->assertOk();
        $this->assertCount(1, $this->find($page, self::NOTICE));
        $href = ltrim($this->find($page, self::NOTICE.'//a')[0]->getAttribute('href'), '#');
        $this->assertCount(1, $this->find($page, '//*[@id="'.$href.'"]'));
        $this->assertCount(1, $this->find($page, '//*[@id="f-kd-0-date"][@aria-invalid="true"]'));
    }

    public function test_a_refused_role_change_links_to_the_roles(): void
    {
        $member = User::factory()->create();
        $form = route('admin.members.show', $member);
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $page = $this->actingAs($this->admin())->from($form)->followingRedirects()
            ->put(route('admin.members.roles', $member), ['roles' => ['not-a-role']]);

        $this->assertNotice($page, 'Not saved.', 'f-roles');
        $this->assertSame('fieldset', $this->find($page, '//*[@id="f-roles"]')[0]->tagName);
    }

    public function test_an_accepted_admin_save_shows_no_notice(): void
    {
        $page = $this->actingAs($this->admin())->from('/admin/content/news/new')->followingRedirects()
            ->post('/admin/content/news', ['title' => 'A fine post', 'summary' => 'Short.', 'body' => 'Text.', 'status' => 'draft']);

        $page->assertOk();
        $this->assertNoNotice($page);
    }

    // Reports and messages

    public function test_a_refused_problem_report_links_to_the_note_and_says_not_sent(): void
    {
        $publication = Publication::factory()->create();
        $page = $this->from(route('database.show', $publication->slug))->followingRedirects()
            ->post(route('database.report', $publication->slug), ['note' => '']);

        $this->assertNotice($page, 'Not sent.', 'rep-in');
    }

    public function test_a_refused_member_message_links_to_the_message_and_says_not_sent(): void
    {
        $me = $this->member(['listed_in_directory' => true]);
        $other = User::factory()->create(['listed_in_directory' => true, 'open_to_collaboration' => true]);
        $page = $this->actingAs($me)->from(route('members.show', $other->slug))->followingRedirects()
            ->post(route('members.contact', $other->slug), ['contact_message' => '']);

        $this->assertNotice($page, 'Not sent.', 'rmsg-in');
    }

    // General

    public function test_pages_without_errors_show_no_notice(): void
    {
        foreach (['/', '/join', '/members/sign-in'] as $address) {
            $this->assertNoNotice($this->get($address));
        }
        $this->assertNoNotice($this->actingAs($this->member())->get('/members/profile'));
        $this->assertNoNotice($this->actingAs($this->admin())->get('/admin'));
    }

    public function test_an_error_without_a_field_shows_its_message_without_a_link(): void
    {
        View::share('errors', (new ViewErrorBag)->put('default', new MessageBag(['nowhere' => 'An invented message.'])));
        $html = Blade::render('<x-form-errors kind="sent" />');

        $this->assertStringContainsString('role="alert"', $html);
        $this->assertSame('Not sent. An invented message.', preg_replace('/\s+/', ' ', trim(strip_tags($html))));
        $this->assertStringNotContainsString('<a ', $html);
    }

    public function test_a_page_without_the_session_still_renders(): void
    {
        $this->get('/feed/does-not-exist')->assertNotFound();
        $this->get('/system/run-schedule')->assertNotFound();
        $page = $this->get('/feed/does-not-exist');
        $this->assertStringContainsString('id="main"', $page->getContent());
        $this->assertStringNotContainsString('x-formerr', $page->getContent());
    }

    public function test_a_refused_notice_status_links_to_its_fieldset(): void
    {
        $page = $this->actingAs($this->admin())->from('/admin/content/notices/new')->followingRedirects()
            ->post('/admin/content/notices', ['kind' => 'Info', 'title' => 'A notice', 'body' => 'Text.', 'status' => 'not-a-choice']);

        $this->assertNotice($page, 'Not saved.', 'f-status');
        $this->assertSame('fieldset', $this->find($page, '//*[@id="f-status"]')[0]->tagName);
    }

    public function test_a_refused_conference_status_links_to_its_fieldset(): void
    {
        $this->seed(ContentSeeder::class);
        $conference = Conference::firstOrFail();
        $page = $this->actingAs($this->admin())->from(route('admin.conference.edit', $conference))->followingRedirects()
            ->put(route('admin.conference.update', $conference), [
                'name' => $conference->name, 'mode' => 'On site', 'theme' => 'A theme', 'place' => 'A place',
                'start_date' => '2027-06-01', 'end_date' => '2027-06-03', 'status' => 'not-a-choice',
            ]);

        $this->assertNotice($page, 'Not saved.', 'f-status');
        $this->assertSame('fieldset', $this->find($page, '//*[@id="f-status"]')[0]->tagName);
    }

    public function test_a_refused_key_date_group_links_to_its_fieldset(): void
    {
        $this->seed(ContentSeeder::class);
        $conference = Conference::firstOrFail();
        $rows = array_fill(0, 13, ['label' => 'Deadline', 'date' => '2027-01-01']);
        $page = $this->actingAs($this->admin())->from(route('admin.conference.edit', $conference))->followingRedirects()
            ->put(route('admin.conference.update', $conference), [
                'name' => $conference->name, 'mode' => 'On site', 'theme' => 'A theme', 'place' => 'A place',
                'start_date' => '2027-06-01', 'end_date' => '2027-06-03', 'status' => 'upcoming', 'key_dates' => $rows,
            ]);

        $this->assertNotice($page, 'Not saved.', 'f-kd');
        $this->assertSame('fieldset', $this->find($page, '//*[@id="f-kd"]')[0]->tagName);
    }

    public function test_a_wrong_event_kind_and_time_zone_link_to_their_fields(): void
    {
        $base = ['title' => 'A talk', 'date' => '2027-03-01'];
        $kind = $this->actingAs($this->admin())->from('/admin/content/events/new')->followingRedirects()
            ->post('/admin/content/events', $base + ['kind' => 'not-a-kind', 'timezone' => 'UTC']);
        $this->assertNotice($kind, 'Not saved.', 'f-kind');

        $zone = $this->actingAs($this->admin())->from('/admin/content/events/new')->followingRedirects()
            ->post('/admin/content/events', $base + ['kind' => 'Lecture', 'timezone' => 'Nowhere/Land']);
        $this->assertNotice($zone, 'Not saved.', 'f-timezone');
    }

    public function test_a_refused_image_removal_links_to_its_checkbox(): void
    {
        $news = new News(['title' => 'A post', 'summary' => 'Short.', 'body' => 'Text.', 'status' => News::DRAFT, 'image_alt' => 'An example']);
        $news->image_path = 'news-images/example.jpg';
        $news->slug = News::uniqueSlug($news->title);
        $news->save();
        $page = $this->actingAs($this->admin())->from('/admin/content/news/'.$news->id)->followingRedirects()
            ->put('/admin/content/news/'.$news->id, ['title' => 'A fine post', 'summary' => 'Short.', 'body' => 'Text.', 'status' => 'draft', 'image_alt' => 'An example', 'remove_image' => 'maybe']);

        $this->assertNotice($page, 'Not saved.', 'f-remove_image');
    }

    public function test_a_refused_end_of_membership_links_to_its_message(): void
    {
        $admin = $this->admin();
        $other = User::factory()->withRoles(Role::Admin)->create();
        $page = $this->withSession(['auth.password_confirmed_at' => now()->unix()])->actingAs($admin)
            ->from('/admin/members/'.$other->id)->followingRedirects()->post('/admin/members/'.$other->id.'/end');

        $this->assertNotice($page, 'Not saved.', 'f-end-err');
        $this->assertCount(1, $this->find($page, '//*[@id="f-end-err"][contains(@class,"x-err")]'));
    }

    // Stylesheet version

    public function test_the_stylesheet_and_script_links_carry_the_file_time(): void
    {
        $page = $this->get('/');

        $css = filemtime(public_path('css/ern.css'));
        $js = filemtime(public_path('js/ern.js'));
        $page->assertSee('css/ern.css?v='.$css.'"', false)->assertSee('js/ern.js?v='.$js.'"', false);
    }
}
