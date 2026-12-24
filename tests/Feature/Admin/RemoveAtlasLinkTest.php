<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\MemberAdminLog;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-35: an admin removes a wrong link between a member and a person in the atlas. Everybody is invented. */
class RemoveAtlasLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $person = Researcher::factory()->withWorks(4)->create(['name' => 'Ada Example']);
        $this->member = User::factory()->create(['listed_in_directory' => true]);
        DB::table('users')->where('id', $this->member->id)->update(['researcher_id' => $person->id]);
    }

    private function linked(): bool
    {
        return DB::table('users')->where('id', $this->member->id)->value('researcher_id') !== null;
    }

    public function test_an_admin_sees_the_link_and_removes_it_once(): void
    {
        $admin = User::factory()->withRoles(Role::Admin)->create();
        $page = '/admin/members/'.$this->member->id;

        $this->actingAs($admin)->get($page)->assertOk()->assertSee('Page in the atlas')->assertSee('Ada Example');
        $this->delete($page.'/atlas')->assertRedirect($page)->assertSessionHas('status', 'The link to the atlas is removed.');
        $this->assertFalse($this->linked());
        $this->get($page)->assertDontSee('Page in the atlas');
        $this->delete($page.'/atlas')->assertSessionHas('status', 'There is no link to the atlas.');

        // One line in the log, with numbers and never with the name of the person.
        $log = MemberAdminLog::query()->where('action', MemberAdminLog::ATLAS_LINK_REMOVED)->get();
        $this->assertCount(1, $log);
        $this->assertStringNotContainsString('Ada', (string) $log->toJson());
        $this->get('/admin/system/logs/members')->assertOk()->assertSee('to a page in the atlas');
    }

    /** @return array<string, array{?Role}> */
    public static function others(): array
    {
        return collect(Role::cases())->reject(fn (Role $role) => $role === Role::Admin)
            ->mapWithKeys(fn (Role $role) => [$role->value => [$role]])->all() + ['no role' => [null]];
    }

    #[DataProvider('others')]
    public function test_nobody_else_can(?Role $role): void
    {
        $user = $role === null ? User::factory()->create() : User::factory()->withRoles($role)->create();

        $this->actingAs($user)->delete('/admin/members/'.$this->member->id.'/atlas')->assertForbidden();
        $this->assertTrue($this->linked());
    }

    public function test_an_account_that_is_not_a_member_yet_is_not_found(): void
    {
        $open = User::factory()->unapproved()->create();

        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->delete('/admin/members/'.$open->id.'/atlas')->assertNotFound();
    }

    public function test_a_guest_is_sent_to_the_sign_in(): void
    {
        $this->delete('/admin/members/'.$this->member->id.'/atlas')->assertRedirect();
        $this->assertTrue($this->linked());
    }
}
