<?php

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** R1-39: the System page shows the newest backup and warns after 26 hours. */
class SystemBackupWarningTest extends TestCase
{
    use RefreshDatabase;

    private const WARNING = 'The newest backup is older than a day. Check the scheduled job.';

    private const NONE = 'There is no backup yet. Check the scheduled job.';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('backups');
        $this->travelTo(now()->utc()->setDate(2026, 12, 8)->setTime(12, 0));
    }

    private function backup(string $name): void
    {
        Storage::disk('backups')->put($name, 'x');
    }

    private function page(): TestResponse
    {
        return $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin/system')->assertOk();
    }

    public function test_no_warning_when_the_newest_backup_is_26_hours_old(): void
    {
        $this->backup('db-2026-12-07-100000.sql.gz'); // exactly 26 hours before 12:00

        $this->page()->assertDontSee(self::WARNING)->assertDontSee(self::NONE)->assertSee('Newest backup');
    }

    public function test_the_warning_when_the_newest_backup_is_older_than_26_hours(): void
    {
        $this->backup('db-2026-12-07-095959.sql.gz');

        $this->page()->assertSee(self::WARNING)->assertDontSee(self::NONE);
    }

    public function test_the_no_backup_yet_warning_when_there_is_none(): void
    {
        $this->page()->assertSee(self::NONE)->assertSee('None yet.')->assertDontSee(self::WARNING);
    }

    public function test_a_half_written_file_does_not_count_as_a_backup(): void
    {
        $this->backup('db-2026-12-05-030000.sql.gz');
        $this->backup('db-2026-12-08-110000.sql.gz.part');

        $this->page()->assertSee(self::WARNING)->assertSee('5 December 2026, 03:00 UTC');
    }

    public function test_a_file_name_with_an_impossible_date_does_not_count(): void
    {
        $this->backup('db-2026-12-07-030000.sql.gz');
        $this->backup('db-2026-13-45-250000.sql.gz');

        $this->page()->assertSee('7 December 2026, 03:00 UTC')->assertSee(self::WARNING);
    }

    public function test_the_newest_backup_row_shows_the_time_in_utc(): void
    {
        $this->backup('db-2026-12-07-030000.sql.gz');
        $this->backup('db-2026-12-08-030000.sql.gz');

        $this->page()->assertSee('8 December 2026, 03:00 UTC')->assertDontSee(self::WARNING);
    }

    public function test_the_warning_is_not_shown_to_an_editor(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Editor)->create())->get('/admin/system')
            ->assertForbidden()->assertDontSee(self::WARNING)->assertDontSee(self::NONE);
    }

    public function test_the_overview_does_not_show_the_warning(): void
    {
        $this->actingAs(User::factory()->withRoles(Role::Admin)->create())->get('/admin')
            ->assertOk()->assertDontSee(self::WARNING)->assertDontSee(self::NONE);
    }
}
