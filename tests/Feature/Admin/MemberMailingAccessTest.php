<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\MemberMailing;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-05: access to every address of the e-mails to all members. */
class MemberMailingAccessTest extends TestCase
{
    use RefreshDatabase;

    private MemberMailing $mailing;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->mailing = (new MemberMailing)->fill(['subject' => 'Invented subject', 'body' => 'Invented text'])
            ->forceFill(['kind' => 'general', 'status' => 'draft']);
        $this->mailing->save();
    }

    /** @return array<string, array{string, string, int}> method, address ({m} the mailing), status of an admin */
    public static function addresses(): array
    {
        return [
            'list' => ['get', '/admin/members/mailings', 200],
            'new' => ['get', '/admin/members/mailings/new', 200],
            'store' => ['post', '/admin/members/mailings', 302],
            'edit' => ['get', '/admin/members/mailings/{m}', 200],
            'update' => ['put', '/admin/members/mailings/{m}', 302],
            'delete' => ['delete', '/admin/members/mailings/{m}', 302],
            'test' => ['post', '/admin/members/mailings/{m}/test', 302],
        ];
    }

    private function asUser(?User $user, string $method, string $address): TestResponse
    {
        $address = str_replace('{m}', (string) $this->mailing->id, $address);
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, in_array($method, ['post', 'put'], true) ? ['subject' => 'Changed', 'body' => 'Changed'] : []);
    }

    private function snapshot(): string
    {
        return json_encode(MemberMailing::orderBy('id')->get()->toArray());
    }

    #[DataProvider('addresses')]
    public function test_an_admin_passes(string $method, string $address, int $status): void
    {
        $this->asUser(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status)->assertSessionHasNoErrors();
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->asUser(null, $method, $address)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_a_member_an_editor_a_lecture_team_member_a_database_lead_and_the_conference_team_are_refused_with_403(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->asUser(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_admin_is_refused(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $response = $this->asUser(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, $address);
        $this->assertContains($response->getStatusCode(), [302, 403]);
        if ($response->getStatusCode() === 302) {
            $this->assertStringNotContainsString('/admin/members/mailings', (string) $response->headers->get('Location'));
        }
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    /** @return array<string, array{string, string, int}> R8-06: sending and stopping; method, address, status of an admin with a fresh password check */
    public static function sendAddresses(): array
    {
        return [
            'confirm' => ['get', '/admin/members/mailings/{m}/send', 200],
            'send' => ['post', '/admin/members/mailings/{m}/send', 302],
            'cancel' => ['post', '/admin/members/mailings/{m}/cancel', 302],
        ];
    }

    private function sendAs(?User $user, string $method, string $address, bool $confirmed = true, ?MemberMailing $mailing = null): TestResponse
    {
        $address = str_replace('{m}', (string) ($mailing ?? $this->mailing)->id, $address);
        $client = $confirmed ? $this->withSession(['auth.password_confirmed_at' => now()->unix()]) : $this;
        $client = $user ? $client->actingAs($user) : $client;

        return $client->{$method}($address);
    }

    #[DataProvider('sendAddresses')]
    public function test_an_admin_passes_the_sending_addresses(string $method, string $address, int $status): void
    {
        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'array'], 'mail.from.address' => 'board@example.test']);

        $this->sendAs(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertStatus($status);
    }

    #[DataProvider('sendAddresses')]
    public function test_a_member_an_editor_a_lecture_team_member_and_a_database_lead_get_403_before_any_password_page(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $user = User::factory()->withRoles(...$roles)->create();
            // Without a fresh check the answer is still 403, not the password page; with one it is 403 as well.
            $this->sendAs($user, $method, $address, false)->assertForbidden();
            $this->sendAs($user, $method, $address, true)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
    }

    #[DataProvider('sendAddresses')]
    public function test_a_guest_is_sent_to_sign_in_from_the_sending_addresses(string $method, string $address, int $status = 0): void
    {
        $before = $this->snapshot();
        $this->sendAs(null, $method, $address, false)->assertRedirect('/members/sign-in');
        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('sendAddresses')]
    public function test_an_invitation_mailing_answers_404_on_the_sending_addresses(string $method, string $address, int $status = 0): void
    {
        $invitation = (new MemberMailing)->fill(['subject' => 'Invitation', 'body' => ''])->forceFill(['kind' => 'invitation', 'status' => 'draft']);
        $invitation->save();
        $before = $this->snapshot();

        $this->sendAs(User::factory()->withRoles(Role::Admin)->create(), $method, $address, true, $invitation)->assertNotFound();
        $this->assertSame($before, $this->snapshot());
        $this->sendAs(User::factory()->withRoles(Role::Admin)->create(), $method, str_replace('{m}', '999999', $address), true)->assertNotFound();
    }
}
