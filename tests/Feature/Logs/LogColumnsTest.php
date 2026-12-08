<?php

namespace Tests\Feature\Logs;

use App\Enums\Role;
use App\Models\ContentLog;
use App\Models\DatabaseLog;
use App\Models\MemberAdminLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Tests\TestCase;

/** R1-38: an action word longer than its column stops a save on MySQL (SQLite does not care), so the lengths are checked here. */
class LogColumnsTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> the values of the string constants of a class whose name matches */
    private function words(string $class, string $pattern = '/./'): array
    {
        $words = [];
        foreach ((new ReflectionClass($class))->getConstants() as $name => $value) {
            if (is_string($value) && preg_match($pattern, $name)) {
                $words[] = $value;
            }
        }

        return $words;
    }

    /** @return array<string, array{table: string, column: string, length: int, words: list<string>}> */
    private function map(): array
    {
        return [
            'member_admin_log.action' => ['table' => 'member_admin_log', 'column' => 'action', 'length' => 20, 'words' => $this->words(MemberAdminLog::class)],
            'database_log.action' => ['table' => 'database_log', 'column' => 'action', 'length' => 24, 'words' => $this->words(DatabaseLog::class)],
            'content_log.kind' => ['table' => 'content_log', 'column' => 'kind', 'length' => 20, 'words' => $this->words(ContentLog::class, '/^KIND_/')],
            'content_log.action' => ['table' => 'content_log', 'column' => 'action', 'length' => 20, 'words' => $this->words(ContentLog::class, '/^(CREATED|EDITED|DELETED)$/')],
            'member_admin_log.role' => ['table' => 'member_admin_log', 'column' => 'role', 'length' => 32, 'words' => array_map(fn (Role $r) => $r->value, Role::cases())],
        ];
    }

    public function test_every_action_word_fits_its_column(): void
    {
        foreach ($this->map() as $name => $column) {
            $this->assertNotEmpty($column['words'], $name);
            foreach ($column['words'] as $word) {
                $this->assertLessThanOrEqual($column['length'], strlen($word), "'$word' is too long for $name");
            }
        }
    }

    public function test_the_length_map_matches_the_real_columns_on_mysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Column lengths are only enforced on MySQL and MariaDB.');
        }

        foreach ($this->map() as $name => $column) {
            $real = collect(Schema::getColumns($column['table']))->firstWhere('name', $column['column']);
            $this->assertSame('varchar('.$column['length'].')', $real['type'], $name);
        }
    }
}
