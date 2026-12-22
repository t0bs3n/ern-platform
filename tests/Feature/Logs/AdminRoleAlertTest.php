<?php

namespace Tests\Feature\Logs;

use App\Enums\Role;
use App\Mail\AdminRoleAlert;
use App\Members\ChangeRoles;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/** R1-38: every admin and the person learn when the admin role is given or removed. */
class AdminRoleAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private User $other;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->withSession(['auth.password_confirmed_at' => now()->unix()]);
        $this->actor = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Ann', 'last_name' => 'Actor', 'email' => 'ann@example.test']);
        $this->other = User::factory()->withRoles(Role::Admin)->create(['first_name' => 'Otto', 'last_name' => 'Other', 'email' => 'otto@example.test']);
        $this->person = User::factory()->create(['first_name' => 'Nora', 'last_name' => 'Test', 'email' => 'nora@example.test']);
    }

    private function change(User $member, array $roles): void
    {
        $this->actingAs($this->actor)->put('/admin/members/'.$member->id.'/roles', ['shown' => $member->fresh()->roles->map(fn ($r) => $r->role->value)->all(), 'roles' => $roles])->assertRedirect();
    }

    /** @return list<string> */
    private function receivers(): array
    {
        $to = [];
        Mail::assertSent(AdminRoleAlert::class, function (AdminRoleAlert $mail) use (&$to) {
            $to[] = $mail->to[0]['address'];

            return true;
        });
        sort($to);

        return $to;
    }

    public function test_giving_the_admin_role_alerts_every_admin_and_the_person(): void
    {
        $this->change($this->person, ['admin']);

        Mail::assertSent(AdminRoleAlert::class, 3);
        $this->assertSame(['ann@example.test', 'nora@example.test', 'otto@example.test'], $this->receivers());
        Mail::assertSent(AdminRoleAlert::class, fn (AdminRoleAlert $m) => $m->given && str_contains($m->envelope()->subject, 'given'));
    }

    public function test_removing_the_admin_role_alerts_the_remaining_admins_and_the_person(): void
    {
        $this->change($this->other, []);

        Mail::assertSent(AdminRoleAlert::class, 2);
        $this->assertSame(['ann@example.test', 'otto@example.test'], $this->receivers());
        Mail::assertSent(AdminRoleAlert::class, fn (AdminRoleAlert $m) => ! $m->given && str_contains($m->envelope()->subject, 'removed'));
    }

    public function test_giving_another_role_sends_no_alert(): void
    {
        $this->change($this->person, ['editor']);

        Mail::assertNothingSent();
    }

    public function test_a_refused_change_sends_no_alert(): void
    {
        $this->actingAs($this->actor)->put('/admin/members/'.$this->actor->id.'/roles', ['shown' => $this->actor->fresh()->roles->map(fn ($r) => $r->role->value)->all(), 'roles' => []]);
        $this->assertTrue($this->actor->fresh()->hasRole(Role::Admin));

        Mail::assertNothingSent();
    }

    public function test_the_last_admin_cannot_be_removed_and_nothing_is_sent(): void
    {
        $this->other->roles()->where('role', Role::Admin->value)->delete();

        try {
            app(ChangeRoles::class)($this->person, $this->actor, []);
            $this->fail('The last admin was removed.');
        } catch (HttpException $e) {
            // The one who asks is no admin (R1-44).
            $this->assertSame(403, $e->getStatusCode());
        }

        Mail::assertNothingSent();
    }

    public function test_an_ended_or_unapproved_admin_gets_no_alert(): void
    {
        $ended = User::factory()->withRoles(Role::Admin)->create(['email' => 'ended@example.test']);
        $ended->forceFill(['membership_ended_at' => now()])->save();
        $unapproved = User::factory()->withRoles(Role::Admin)->create(['email' => 'new@example.test']);
        $unapproved->forceFill(['approved_at' => null])->save();

        $this->change($this->person, ['admin']);

        $this->assertSame(['ann@example.test', 'nora@example.test', 'otto@example.test'], $this->receivers());
    }

    public function test_the_alert_names_the_account_and_time_and_holds_no_address(): void
    {
        $this->change($this->person, ['admin']);

        Mail::assertSent(AdminRoleAlert::class, function (AdminRoleAlert $mail) {
            $html = $mail->render();
            $text = view('mail.admin-role-alert-text', ['member' => $mail->member, 'given' => $mail->given, 'at' => $mail->at])->render();
            foreach ([$html, $text] as $body) {
                $this->assertStringContainsString('Nora Test', $body);
                $this->assertStringContainsString('UTC', $body);
                $this->assertStringContainsString($mail->at->utc()->format('j F Y'), $body);
                $this->assertStringNotContainsString('Ann', $body);
                $this->assertStringNotContainsString('Changed by', $body);
                $this->assertStringNotContainsString('http', $body);
                $this->assertStringNotContainsString('nora@example.test', $body);
                $this->assertSame(['board@esportsresearch.net'], array_values(array_unique(
                    preg_match_all('/[\w.+-]+@[\w.-]+/', $body, $m) ? $m[0] : []
                )));
            }

            return true;
        });
    }

    public function test_one_failing_recipient_does_not_stop_the_others_or_the_change(): void
    {
        $sent = [];
        Mail::shouldReceive('to')->andReturnUsing(function (string $address) use (&$sent) {
            return new class($address, $sent)
            {
                public function __construct(private string $address, private array &$sent) {}

                public function send(Mailable $mail): void
                {
                    if ($this->address === 'ann@example.test') {
                        throw new \RuntimeException('Mail outage');
                    }
                    $this->sent[] = $this->address;
                }
            };
        });
        Log::spy();

        $this->change($this->person, ['admin']);

        $this->assertTrue($this->person->fresh()->hasRole(Role::Admin));
        sort($sent);
        $this->assertSame(['nora@example.test', 'otto@example.test'], $sent);
        Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
            return $message === 'An admin role alert could not be sent.'
                && $context === ['member' => $this->person->id, 'recipient' => $this->actor->id, 'error' => \RuntimeException::class];
        });
    }

    public function test_a_rolled_back_change_sends_no_alert(): void
    {
        try {
            DB::transaction(function () {
                app(ChangeRoles::class)($this->actor, $this->person, [Role::Admin]);
                throw new \RuntimeException('Rolled back');
            });
        } catch (\RuntimeException) {
            // Expected.
        }

        Mail::assertNothingSent();
        $this->assertFalse($this->person->fresh()->hasRole(Role::Admin));
    }

    public function test_a_wrong_role_cannot_trigger_the_alert(): void
    {
        foreach ([User::factory()->create(), User::factory()->withRoles(Role::Editor)->create()] as $user) {
            $this->actingAs($user)->put('/admin/members/'.$this->person->id.'/roles', ['shown' => $this->person->fresh()->roles->map(fn ($r) => $r->role->value)->all(), 'roles' => ['admin']])->assertForbidden();
        }
        auth()->logout();
        $this->flushSession();
        $this->put('/admin/members/'.$this->person->id.'/roles', ['shown' => $this->person->fresh()->roles->map(fn ($r) => $r->role->value)->all(), 'roles' => ['admin']])->assertRedirect('/members/sign-in');

        Mail::assertNothingSent();
        $this->assertFalse($this->person->fresh()->hasRole(Role::Admin));
    }
}
