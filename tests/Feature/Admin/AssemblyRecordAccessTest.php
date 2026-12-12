<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\Assembly;
use App\Models\MemberAdminLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Assembly\MakesAssemblies;
use Tests\TestCase;

/** R8-15: who may reach the result sheet, the names, the upload and the minutes download. Invented accounts, a generated PDF. */
class AssemblyRecordAccessTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $ended;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->ended = $this->assembly(Assembly::ENDED, '2027-03-12 18:00', 'Europe/Berlin', ['opened_at' => now(), 'ended_at' => now()]);
        $this->file = sys_get_temp_dir().'/ern-access-'.bin2hex(random_bytes(6)).'.bin';
        file_put_contents($this->file, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function adminAddresses(): array
    {
        return [
            'result sheet' => ['get', '/admin/assembly/{id}/result-sheet'],
            'names' => ['put', '/admin/assembly/{id}/record-names'],
            'minutes upload' => ['post', '/admin/assembly/{id}/minutes'],
        ];
    }

    private function request(?User $user, string $method, string $address, ?int $id = null): TestResponse
    {
        $address = str_replace('{id}', (string) ($id ?? $this->ended->id), $address);
        $data = match (true) {
            $method === 'put' => ['chair_name' => 'Forged Example'],
            $method === 'post' => ['minutes' => new UploadedFile($this->file, 'minutes.pdf', null, null, true)],
            default => [],
        };
        $client = $user ? $this->actingAs($user) : $this;

        return $client->{$method}($address, $data);
    }

    private function snapshot(): string
    {
        return json_encode([Assembly::orderBy('id')->get()->toArray(), MemberAdminLog::count(), Storage::disk('local')->allFiles()]);
    }

    #[DataProvider('adminAddresses')]
    public function test_admin_reaches_result_sheet_names_and_upload(string $method, string $address): void
    {
        $this->request(User::factory()->withRoles(Role::Admin)->create(), $method, $address)->assertSessionHasNoErrors()->assertStatus($method === 'get' ? 200 : 302);
    }

    #[DataProvider('adminAddresses')]
    public function test_member_editor_lecture_team_database_lead_get_403_on_admin_record_addresses(string $method, string $address): void
    {
        $before = $this->snapshot();
        foreach ([[], [Role::Editor], [Role::LectureTeam], [Role::DatabaseLead], [Role::ConferenceTeam], [Role::Reviewer], [Role::FinalEditor]] as $roles) {
            $this->request(User::factory()->withRoles(...$roles)->create(), $method, $address)->assertForbidden();
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($this->ended->fresh()->chair_name);
    }

    #[DataProvider('adminAddresses')]
    public function test_guest_sent_to_sign_in_on_admin_record_addresses(string $method, string $address): void
    {
        $before = $this->snapshot();

        $this->request(null, $method, $address)->assertRedirect('/members/sign-in');

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('adminAddresses')]
    public function test_unapproved_admin_gets_403(string $method, string $address): void
    {
        $before = $this->snapshot();

        $this->request(User::factory()->unapproved()->withRoles(Role::Admin)->create(), $method, $address)->assertForbidden();

        $this->assertSame($before, $this->snapshot());
    }

    #[DataProvider('adminAddresses')]
    public function test_unknown_assembly_404_on_admin_record_addresses(string $method, string $address): void
    {
        $this->request(User::factory()->withRoles(Role::Admin)->create(), $method, $address, 999999)->assertNotFound();
    }

    public function test_guest_sent_to_sign_in_on_minutes_download(): void
    {
        $this->get('/members/assemblies/'.$this->ended->id.'/minutes.pdf')->assertRedirect('/members/sign-in');
    }

    public function test_ended_account_refused_on_minutes_download(): void
    {
        $this->actingAs(User::factory()->ordinary()->create(['membership_ended_at' => now()]))->get('/members/assemblies/'.$this->ended->id.'/minutes.pdf')->assertForbidden();
    }

    public function test_unapproved_and_roleless_account_refused_on_minutes_download(): void
    {
        $address = '/members/assemblies/'.$this->ended->id.'/minutes.pdf';
        $this->actingAs(User::factory()->unapproved()->ordinary()->create())->get($address)->assertForbidden();
        $editor = User::factory()->withRoles(Role::Editor)->create();
        $editor->roles()->where('role', Role::Member)->delete();
        $editor->unsetRelation('roles');
        $this->actingAs($editor)->get($address)->assertForbidden();
    }

    public function test_the_gate_comes_before_the_404_on_the_minutes_download(): void
    {
        $draft = $this->assembly(Assembly::DRAFT);

        $this->get('/members/assemblies/'.$draft->id.'/minutes.pdf')->assertRedirect('/members/sign-in');
        $this->actingAs(User::factory()->unapproved()->create())->get('/members/assemblies/'.$draft->id.'/minutes.pdf')->assertForbidden();
    }
}
