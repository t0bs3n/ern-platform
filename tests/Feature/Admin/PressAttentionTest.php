<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\SystemValue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MakesPressItems;
use Tests\TestCase;

/**
 * R6-11: the press and saved-search lines of "Needs attention", each for its roles only. Sources and headlines are invented
 * (example.org, "(example)"). Time is pinned to 21 December 2026, 12:00 UTC (13:00 in Berlin).
 */
class PressAttentionTest extends TestCase
{
    use MakesPressItems;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 12:00:00', 'UTC'));
    }

    private function overview(User $user): string
    {
        return $this->actingAs($user)->get('/admin')->assertOk()->getContent();
    }

    private function editor(): User
    {
        return User::factory()->withRoles(Role::Editor)->create();
    }

    private function admin(): User
    {
        return User::factory()->withRoles(Role::Admin)->create();
    }

    /** Admin roles that must see none of these lines. @return list<User> */
    private function others(): array
    {
        return array_map(fn (Role $role) => User::factory()->withRoles($role)->create(), [Role::DatabaseLead, Role::LectureTeam, Role::ConferenceTeam, Role::Reviewer, Role::FinalEditor]);
    }

    private function pauseDigests(string $since): void
    {
        SystemValue::put(SystemValue::DIGESTS_PAUSED_AT, CarbonImmutable::parse($since, 'UTC')->toIso8601String());
    }

    public function test_waiting_headlines_for_editor_and_admin_with_singular_and_plural(): void
    {
        $source = $this->makeSource();
        $this->makeItem($source);
        $editor = $this->editor();

        $page = $this->overview($editor);
        $this->assertStringContainsString('1 press headline waits for a check', $page);
        $this->assertStringContainsString(route('admin.content.press.index'), $page);
        $this->assertStringContainsString('Owner: Editor', $page);

        $this->makeItem($source);
        $this->makeItem($source, ['status' => PressItem::SHOWN]);
        $this->makeItem($source, ['status' => PressItem::LEFT_OUT]);
        $this->assertStringContainsString('2 press headlines wait for a check', $this->overview($editor));
        $this->assertStringContainsString('2 press headlines wait for a check', $this->overview($this->admin()));
    }

    public function test_a_failing_source_from_three_days_on(): void
    {
        $two = $this->makeSource(['name' => 'Two Days Press (example)', 'failures' => 2]);
        $this->makeSource(['name' => 'Three Days Press (example)', 'failures' => 3]);
        $this->makeSource(['name' => 'Paused Press (example)', 'failures' => 9, 'status' => PressSource::PAUSED]);

        foreach ([$this->editor(), $this->admin()] as $user) {
            $page = $this->overview($user);
            $this->assertStringContainsString('The press source Three Days Press (example) has failed for 3 days', $page);
            $this->assertStringContainsString('Open the sources', $page);
            $this->assertStringContainsString(route('admin.content.press.sources.index'), $page);
            $this->assertStringNotContainsString('Two Days Press', $page);
            $this->assertStringNotContainsString('Paused Press', $page);
        }

        $two->forceFill(['failures' => 4])->save();
        $page = $this->overview($this->editor());
        $this->assertStringContainsString('The press source Two Days Press (example) has failed for 4 days', $page);
        $this->assertStringContainsString('The press source Three Days Press (example) has failed for 3 days', $page);
    }

    public function test_a_source_name_is_escaped(): void
    {
        $this->makeSource(['name' => '<b>Bold</b> Press (example)', 'failures' => 5]);

        $page = $this->overview($this->editor());
        $this->assertStringContainsString('&lt;b&gt;Bold&lt;/b&gt; Press (example)', $page);
        $this->assertStringNotContainsString('<b>Bold</b>', $page);
    }

    public function test_paused_digests_for_admins_only_after_thirty_minutes(): void
    {
        $admin = $this->admin();
        $line = 'Saved-search e-mails could not be sent since';

        $this->pauseDigests('2026-12-21 11:31:00');
        $this->assertStringNotContainsString($line, $this->overview($admin));
        $this->pauseDigests('2026-12-21 11:30:00');
        $this->assertStringNotContainsString($line, $this->overview($admin));

        $this->pauseDigests('2026-12-21 11:29:00');
        $page = $this->overview($admin);
        $this->assertStringContainsString($line.' 21 December 2026, 12:29 (Berlin time)', $page);
        $this->assertStringContainsString('Open the System page', $page);
        $this->assertStringContainsString('Owner: Admin', $page);

        $this->assertStringNotContainsString($line, $this->overview($this->editor()));
        foreach ($this->others() as $user) {
            $this->assertStringNotContainsString($line, $this->overview($user));
        }
    }

    public function test_the_press_lines_are_not_shown_to_other_admin_roles(): void
    {
        $source = $this->makeSource(['failures' => 5]);
        $this->makeItem($source);

        foreach ($this->others() as $user) {
            $page = $this->overview($user);
            $this->assertStringNotContainsString('press headline', $page);
            $this->assertStringNotContainsString('The press source', $page);
        }
    }

    public function test_nothing_when_there_is_nothing_to_do(): void
    {
        $source = $this->makeSource(['failures' => 0]);
        $this->makeItem($source, ['status' => PressItem::SHOWN]);

        $page = $this->overview($this->admin());
        $this->assertStringNotContainsString('press headline', $page);
        $this->assertStringNotContainsString('The press source', $page);
        $this->assertStringNotContainsString('Saved-search e-mails could not be sent', $page);
    }

    public function test_members_and_guests_get_no_overview(): void
    {
        $source = $this->makeSource(['failures' => 5]);
        $this->makeItem($source);
        $this->pauseDigests('2026-12-21 08:00:00');

        $this->actingAs(User::factory()->create())->get('/admin')->assertForbidden();
        auth()->logout();
        $this->get('/admin')->assertRedirect(route('login'));
    }
}
