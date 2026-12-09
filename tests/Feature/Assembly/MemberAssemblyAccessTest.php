<?php

namespace Tests\Feature\Assembly;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\AssemblyAttendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R8-09: who may reach the three addresses. Invented members only. */
class MemberAssemblyAccessTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function addresses(): array
    {
        return ['the list' => ['/members/assemblies'], 'the page' => ['/members/assemblies/{id}'], 'the state' => ['/members/assemblies/{id}/state']];
    }

    /** @return array<string, array{string}> */
    public static function addressesWithAnId(): array
    {
        return ['the page' => ['/members/assemblies/{id}'], 'the state' => ['/members/assemblies/{id}/state']];
    }

    private function address(string $template): string
    {
        return str_replace('{id}', (string) $this->assembly(Assembly::OPEN)->id, $template);
    }

    #[DataProvider('addresses')]
    public function test_an_approved_member_reaches_it(string $template): void
    {
        $address = $this->address($template);

        foreach ([User::factory()->ordinary()->create(), User::factory()->extraordinary()->create(), User::factory()->create(), User::factory()->withRoles(Role::Admin)->create()] as $member) {
            $this->actingAs($member)->get($address)->assertOk();
        }
    }

    #[DataProvider('addresses')]
    public function test_a_guest_is_sent_to_sign_in(string $template): void
    {
        $this->get($this->address($template))->assertRedirect('/members/sign-in');
    }

    public function test_a_guest_comes_back_to_the_assembly_page_after_signing_in(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $member = User::factory()->ordinary()->create(['email' => 'member@example.test']);

        $this->get('/members/assemblies/'.$assembly->id)->assertRedirect('/members/sign-in');
        $this->post('/members/sign-in', ['email' => 'member@example.test', 'password' => 'password'])
            ->assertRedirect(url('/members/assemblies/'.$assembly->id));
        $this->assertAuthenticatedAs($member);
    }

    #[DataProvider('addresses')]
    public function test_an_unapproved_account_is_refused_with_403(string $template): void
    {
        $this->actingAs(User::factory()->unapproved()->ordinary()->create())->get($this->address($template))->assertForbidden();
    }

    #[DataProvider('addresses')]
    public function test_an_approved_account_without_the_member_role_is_refused_with_403(string $template): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $editor->roles()->where('role', Role::Member)->delete();
        $editor->unsetRelation('roles');

        $this->actingAs($editor)->get($this->address($template))->assertForbidden();
    }

    #[DataProvider('addresses')]
    public function test_an_ended_account_is_refused_with_403(string $template): void
    {
        $this->actingAs(User::factory()->ordinary()->create(['membership_ended_at' => now()]))->get($this->address($template))->assertForbidden();
    }

    #[DataProvider('addressesWithAnId')]
    public function test_the_gate_comes_before_the_404(string $template): void
    {
        $draft = $this->assembly(Assembly::DRAFT);
        $address = str_replace('{id}', (string) $draft->id, $template);
        $this->actingAs(User::factory()->unapproved()->create())->get($address)->assertForbidden();
    }

    #[DataProvider('addressesWithAnId')]
    public function test_a_guest_asking_for_a_draft_is_sent_to_sign_in_not_told_404(string $template): void
    {
        $address = str_replace('{id}', (string) $this->assembly(Assembly::DRAFT)->id, $template);

        $this->get($address)->assertRedirect('/members/sign-in');
    }

    #[DataProvider('addresses')]
    public function test_the_pages_are_not_stored_by_the_browser(string $template): void
    {
        $response = $this->actingAs(User::factory()->create())->get($this->address($template))->assertOk();

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[DataProvider('addresses')]
    public function test_a_member_who_asked_to_end_the_membership_still_reaches_it(string $template): void
    {
        $this->actingAs(User::factory()->ordinary()->create(['membership_end_requested_at' => now()]))->get($this->address($template))->assertOk();
    }

    public function test_a_member_slugged_like_the_directory_still_has_a_page_but_assemblies_is_not_a_researcher(): void
    {
        $member = User::factory()->create(['slug' => 'assemblies-2', 'listed_in_directory' => true]);

        $this->actingAs(User::factory()->create())->get('/members/assemblies-2')->assertOk()->assertSee($member->first_name);
    }

    /** @return array<string, array{string}> R8-10 */
    public static function presenceAddresses(): array
    {
        return ['present' => ['/members/assemblies/{id}/present'], 'leave' => ['/members/assemblies/{id}/leave']];
    }

    #[DataProvider('presenceAddresses')]
    public function test_an_approved_member_may_post_presence(string $template): void
    {
        $address = $this->address($template);
        foreach ([User::factory()->ordinary()->create(), User::factory()->extraordinary()->create(), User::factory()->create(), User::factory()->withRoles(Role::Admin)->create()] as $member) {
            $this->actingAs($member)->post($address)->assertRedirect()->assertSessionHasNoErrors();
        }
    }

    #[DataProvider('presenceAddresses')]
    public function test_a_guest_is_sent_to_sign_in_from_the_presence_posts(string $template): void
    {
        $this->post($this->address($template))->assertRedirect('/members/sign-in');
        $this->assertSame(0, AssemblyAttendance::count());
    }

    #[DataProvider('presenceAddresses')]
    public function test_unapproved_ended_and_roleless_accounts_are_refused_with_403_on_the_presence_posts(string $template): void
    {
        $address = $this->address($template);
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $editor->roles()->where('role', Role::Member)->delete();
        $editor->unsetRelation('roles');

        foreach ([User::factory()->unapproved()->ordinary()->create(), User::factory()->ordinary()->create(['membership_ended_at' => now()]), $editor] as $account) {
            $this->actingAs($account)->post($address)->assertForbidden();
        }
        $this->assertSame(0, AssemblyAttendance::count());
    }

    #[DataProvider('presenceAddresses')]
    public function test_the_gate_comes_before_the_404_on_the_presence_posts(string $template): void
    {
        $address = str_replace('{id}', (string) $this->assembly(Assembly::DRAFT)->id, $template);
        $this->post($address)->assertRedirect('/members/sign-in');
        $this->actingAs(User::factory()->unapproved()->create())->post($address)->assertForbidden();
    }
}
