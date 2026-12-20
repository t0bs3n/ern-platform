<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CollectsPress;
use Tests\TestCase;

/** R6-03: who may press "Collect now". A wrong role gets 403 and nothing is looked up, fetched or changed. */
class PressFetchAccessTest extends TestCase
{
    use CollectsPress;
    use RefreshDatabase;

    private const HOST = 'press-a.example.org';

    private PressSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPress();
        $this->source = $this->sourceOn(self::HOST);
        $this->feedAnswers(self::HOST, $this->fixture('rss.xml', self::HOST));
    }

    protected function tearDown(): void
    {
        $this->tearDownPress();
        parent::tearDown();
    }

    private function address(?PressSource $source = null): string
    {
        return '/admin/content/press/sources/'.($source ?? $this->source)->id.'/fetch';
    }

    public function test_an_editor_and_an_admin_collect(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->post($this->address())
            ->assertRedirect(route('admin.content.press.sources.index'))->assertSessionHas('status', 'Collected: 3 new headlines.');
        $this->assertSame(3, PressItem::query()->count());

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->post($this->address())
            ->assertRedirect(route('admin.content.press.sources.index'))->assertSessionHas('status', 'Collected: 0 new headlines.');
    }

    public function test_a_guest_is_sent_to_sign_in_and_nothing_is_fetched(): void
    {
        $this->post($this->address())->assertRedirect('/members/sign-in');

        Http::assertNothingSent();
        $this->assertSame([], $this->resolver->calls);
        $this->assertSame(0, PressItem::query()->count());
        $this->assertNull($this->source->fresh()->last_fetched_at);
    }

    public function test_other_roles_are_refused_with_403_and_nothing_is_fetched(): void
    {
        $roles = [[], [Role::DatabaseLead], [Role::LectureTeam], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]];
        foreach ($roles as $set) {
            $this->actingAs(User::factory()->withRoles(...$set)->create())->post($this->address())->assertForbidden();
        }
        $this->actingAs(User::factory()->unapproved()->withRoles(Role::Editor)->create())->post($this->address())->assertForbidden();

        Http::assertNothingSent();
        $this->assertSame([], $this->resolver->calls);
        $this->assertSame(0, PressItem::query()->count());
        $this->assertNull($this->source->fresh()->last_fetched_at);
        $this->assertSame(0, $this->source->fresh()->failures);
    }

    public function test_an_unknown_source_answers_404(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        $this->actingAs($editor)->post('/admin/content/press/sources/999999/fetch')->assertNotFound();
        $this->actingAs($editor)->post('/admin/content/press/sources/abc/fetch')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_wrong_role_is_not_counted_by_the_limit(): void
    {
        $member = User::factory()->create();

        foreach (range(1, 8) as $_) {
            $this->actingAs($member)->post($this->address())->assertForbidden();
        }
    }

    public function test_it_does_not_read_any_input(): void
    {
        $editor = User::factory()->withRoles(Role::Editor)->create();

        // A feed address, a host or an id in the request body changes nothing: the address comes from the stored row only.
        $this->actingAs($editor)->post($this->address(), ['feed_url' => 'https://evil.example.org/feed', 'host' => 'evil.example.org', 'source' => 999])
            ->assertRedirect(route('admin.content.press.sources.index'));

        $this->assertSame([self::HOST], $this->resolver->calls);
        Http::assertSentCount(1);
    }
}
