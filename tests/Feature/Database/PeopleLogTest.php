<?php

namespace Tests\Feature\Database;

use App\Admin\LogLines;
use App\Atlas\BuildStatus;
use App\Atlas\PeopleDesk;
use App\Enums\Role;
use App\Http\Controllers\Admin\DatabasePeopleController;
use App\Models\DatabaseLog;
use App\Models\Researcher;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R9-13: what the logs say about people. Never a name. */
class PeopleLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create());
        $this->withSession(['auth.password_confirmed_at' => time()]);
    }

    public function test_every_step_writes_one_line_without_a_name(): void
    {
        $person = Researcher::factory()->held()->withWorks(3)->create(['name' => 'Alex Secretname', 'family_name' => 'Secretname']);
        $url = '/admin/database/people/'.$person->id;
        $seen = fn (): array => ['seen' => PeopleDesk::stamp($person->fresh())];
        $this->post($url.'/show', $seen());
        $this->post($url.'/separate', $seen() + ['do' => 'move', 'works' => ['publication-'.$person->publications()->first()->id], 'name' => 'Kim Secretname', 'family_name' => 'Secretname']);
        $this->post($url.'/objection', $seen());
        $this->delete($url, $seen());

        $this->assertSame(['person_shown', 'person_unlinked', 'person_objected', 'person_deleted'], DatabaseLog::query()->orderBy('id')->pluck('action')->all());
        $this->assertStringNotContainsStringIgnoringCase('secretname', json_encode(DB::table('database_log')->get()));
        $words = DatabaseLog::query()->orderBy('id')->get()->map(fn (DatabaseLog $line) => LogLines::detail($line))->all();
        $this->assertSame('person '.$person->id.', 2 works', $words[2]);
        $this->get('/admin/system/logs/database')->assertOk()->assertSee('Took a person out of the atlas')->assertSee('Decided that a person is somebody else and shows them')
            ->assertSee('Separated works from a person')->assertSee('Deleted the row of a person who was taken out')->assertDontSee('Secretname');
    }

    /** @return array<string, array{string}> */
    public static function refusals(): array
    {
        return ['an error' => ['Alex Secretname'], 'a deadlock that five tries did not solve' => ['Alex Secretname Deadlock found when trying to get lock']];
    }

    #[DataProvider('refusals')]
    public function test_a_refusal_by_the_database_says_so_without_a_name(string $message): void
    {
        $person = Researcher::factory()->withWorks(1)->create(['name' => 'Alex Secretname', 'family_name' => 'Secretname']);
        $seen = PeopleDesk::stamp($person);
        $log = Log::spy();
        DB::listen(function ($query) use ($message): void {
            if (str_starts_with($query->sql, 'delete from')) {
                throw new QueryException('mysql', 'delete Alex Secretname', [], new \PDOException($message));
            }
        });
        $this->post('/admin/database/people/'.$person->id.'/objection', ['seen' => $seen])->assertRedirect()->assertSessionHas('status', DatabasePeopleController::BUSY);
        $log->shouldHaveReceived('error')->once()->withArgs(fn (string $text) => ! str_contains($text, 'Secretname'));
        $this->assertSame([Researcher::SHOWN, 1], [$person->fresh()->state, $person->publications()->count()]);
        $this->assertDatabaseCount('database_log', 0);
    }

    /** A person who is shown after the check appears in the atlas only when it is built again. */
    public function test_showing_a_person_asks_for_a_new_atlas(): void
    {
        $person = Researcher::factory()->held()->withWorks(4)->create();
        $before = BuildStatus::marks();
        $this->travel(5)->seconds();

        $this->post('/admin/database/people/'.$person->id.'/show', ['seen' => PeopleDesk::stamp($person->fresh())])->assertSessionHasNoErrors();

        $this->assertSame(Researcher::SHOWN, $person->fresh()->state);
        $this->assertNotEquals($before, BuildStatus::marks());
    }
}
