<?php

namespace Tests\Feature\Assembly;

use App\Assembly\PageState;
use App\Models\Assembly;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** R8-09: the number the open assembly page asks for. Invented members only. */
class AssemblyStateTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    /** @var array<string, string> */
    private array $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    public function test_the_state_is_a_single_number_and_holds_no_name(): void
    {
        $other = User::factory()->ordinary()->create(['first_name' => 'Zora', 'last_name' => 'Otherperson', 'email' => 'zora.other@example.test']);
        $assembly = $this->assembly(Assembly::OPEN);

        $response = $this->actingAs(User::factory()->ordinary()->create())->getJson('/members/assemblies/'.$assembly->id.'/state')->assertOk();

        $this->assertSame(['state'], array_keys($response->json()));
        $this->assertIsInt($response->json('state'));
        $this->assertSame((string) $response->json('state'), trim($response->getContent(), "{}\"state: \n"));
        $response->assertDontSee('Zora')->assertDontSee('Otherperson')->assertDontSee('zora.other@example.test');
        $this->assertNotNull($other);
    }

    public function test_the_state_is_the_same_for_every_member(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $numbers = [];
        foreach ([User::factory()->ordinary()->create(), User::factory()->extraordinary()->create(), User::factory()->create()] as $member) {
            $numbers[] = $this->actingAs($member)->getJson('/members/assemblies/'.$assembly->id.'/state')->json('state');
        }

        $this->assertCount(1, array_unique($numbers));
        $this->assertSame(PageState::of($assembly), $numbers[0]);
    }

    public function test_the_state_changes_when_the_status_changes(): void
    {
        $assembly = $this->assembly(Assembly::INVITED);
        $before = PageState::of($assembly);

        $assembly->forceFill(['status' => Assembly::OPEN, 'opened_at' => now()])->save();
        $open = PageState::of($assembly->fresh());
        $assembly->forceFill(['status' => Assembly::ENDED, 'ended_at' => now()->addHour()])->save();
        $ended = PageState::of($assembly->fresh());

        $this->assertCount(3, array_unique([$before, $open, $ended]));
        $this->assertSame($before, PageState::of($this->assembly(Assembly::INVITED)));
    }

    public function test_the_page_carries_the_number_the_state_address_gives(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->create();

        $page = $this->actingAs($member)->get('/members/assemblies/'.$assembly->id);
        $page->assertSee('data-state="'.PageState::of($assembly).'"', false);
    }

    public function test_a_guest_with_the_script_header_gets_401(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);

        $this->withHeaders($this->ajax)->get('/members/assemblies/'.$assembly->id.'/state')->assertUnauthorized();
    }

    public function test_a_guest_without_the_script_header_is_sent_to_sign_in(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);

        $this->get('/members/assemblies/'.$assembly->id.'/state')->assertRedirect('/members/sign-in');
    }

    public function test_the_state_address_does_not_become_the_previous_address(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->create();

        $this->actingAs($member)->get('/members/assemblies/'.$assembly->id)->assertOk();
        $previous = session('_previous.url');
        $this->assertSame(url('/members/assemblies/'.$assembly->id), $previous);

        $this->withHeaders($this->ajax)->get('/members/assemblies/'.$assembly->id.'/state')->assertOk();

        $this->assertSame($previous, session('_previous.url'));
    }

    public function test_the_state_address_is_limited(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->create();
        RateLimiter::clear('assembly-state');

        for ($i = 0; $i < 20; $i++) {
            $this->actingAs($member)->getJson('/members/assemblies/'.$assembly->id.'/state')->assertOk();
        }
        $this->actingAs($member)->getJson('/members/assemblies/'.$assembly->id.'/state')->assertStatus(429);
        // Another member has their own allowance.
        $this->actingAs(User::factory()->create())->getJson('/members/assemblies/'.$assembly->id.'/state')->assertOk();
    }

    public function test_the_state_changes_when_someone_checks_in_or_leaves(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create();
        $before = PageState::of($assembly);

        $this->actingAs($member)->post('/members/assemblies/'.$assembly->id.'/present');
        $in = PageState::of($assembly->fresh());
        $this->actingAs($member)->post('/members/assemblies/'.$assembly->id.'/leave');
        $out = PageState::of($assembly->fresh());

        $this->assertCount(3, array_unique([$before, $in, $out]));
    }

    public function test_the_state_holds_no_name_after_a_check_in(): void
    {
        $assembly = $this->assembly(Assembly::OPEN);
        $member = User::factory()->ordinary()->create(['first_name' => 'Nameless', 'last_name' => 'Check']);
        $this->actingAs($member)->post('/members/assemblies/'.$assembly->id.'/present');

        $this->actingAs(User::factory()->ordinary()->create())->getJson('/members/assemblies/'.$assembly->id.'/state')->assertOk()->assertDontSee('Nameless');
    }
}
