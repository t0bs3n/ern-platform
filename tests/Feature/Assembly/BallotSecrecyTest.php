<?php

namespace Tests\Feature\Assembly;

use App\Assembly\BallotNotStored;
use App\Assembly\CastBallot;
use App\Assembly\Tally;
use App\Models\Assembly;
use App\Models\AssemblyBallot;
use App\Models\AssemblyCandidate;
use App\Models\AssemblyVote;
use App\Models\AssemblyVoter;
use App\Models\User;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** R8-11: trying to link a ballot to a person, and finding nothing. Invented members only. */
class BallotSecrecyTest extends TestCase
{
    use MakesAssemblies;
    use RefreshDatabase;

    private Assembly $assembly;

    private AssemblyVote $question;

    private AssemblyVote $election;

    /** @var list<AssemblyCandidate> */
    private array $candidates = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assembly = $this->assembly(Assembly::OPEN);
        $this->question = $this->vote($this->assembly);
        $this->election = $this->vote($this->assembly, AssemblyVote::OPEN, ['kind' => AssemblyVote::ELECTION, 'places' => 2, 'position' => 2]);
        foreach ([1, 2, 3] as $i) {
            $this->candidates[] = $this->candidate($this->election, null, 'Candidate '.$i.' (example)', $i);
        }
    }

    private function caster(): CastBallot
    {
        return app(CastBallot::class);
    }

    /** Every refusal and one success, so a test can look at all of them. */
    private function castEverything(): void
    {
        $caster = $this->caster();
        $member = $this->voter($this->assembly);
        $caster->question($member, $this->question, 'maybe');
        $caster->question($member, $this->question, 'abstain');
        $caster->question($member, $this->question, 'no');
        $caster->election($member, $this->election, [(string) $this->candidates[0]->id, (string) $this->candidates[0]->id]);
        $caster->election($member, $this->election, ['999999']);
        $caster->election($member, $this->election, array_map(fn ($c) => (string) $c->id, $this->candidates));
        $caster->election($member, $this->election, [(string) $this->candidates[1]->id]);
        $caster->question(User::factory()->extraordinary()->create(), $this->question, 'yes');
        $caster->question(User::factory()->ordinary()->create(), $this->question, 'yes');
        $this->question->forceFill(['status' => AssemblyVote::CLOSED])->save();
        $caster->question($this->voter($this->assembly), $this->question, 'yes');
    }

    /** @return array<string, list<string>> every table with its rows as text, in a fixed order */
    private function snapshot(): array
    {
        $all = [];
        foreach (Schema::getTables() as $table) {
            $name = $table['name'];
            $rows = DB::table($name)->get()->map(fn ($row) => json_encode((array) $row))->sort()->values()->all();
            $all[$name] = $rows;
        }

        return $all;
    }

    public function test_a_cast_changes_only_one_voter_row_and_one_ballot_row_in_the_whole_database(): void
    {
        config(['cache.default' => 'database', 'session.driver' => 'database']);
        $member = $this->voter($this->assembly);
        $before = $this->snapshot();

        $this->assertNull($this->caster()->question($member, $this->question, 'yes'));
        $after = $this->snapshot();

        $changed = [];
        foreach ($after as $table => $rows) {
            if ($rows !== $before[$table]) {
                $changed[$table] = array_values(array_diff($rows, $before[$table]));
                $this->assertSame([], array_values(array_diff($before[$table], $rows)), $table.' lost a row');
            }
        }
        $this->assertSame(['assembly_ballots', 'assembly_voters'], array_keys($changed));
        $this->assertCount(1, $changed['assembly_ballots']);
        $this->assertSame([json_encode(['vote_id' => $this->question->id, 'user_id' => $member->id])], $changed['assembly_voters']);
        foreach (['cache', 'sessions', 'jobs', 'failed_jobs', 'member_admin_log', 'content_log', 'database_log', 'teaching_log'] as $table) {
            $this->assertSame($before[$table] ?? [], $after[$table] ?? [], $table);
        }
    }

    public function test_a_cast_through_the_member_page_changes_only_one_voter_row_and_one_ballot_row(): void
    {
        config(['cache.default' => 'database', 'session.driver' => 'database', 'cache.stores.database.table' => 'cache']);
        $member = $this->voter($this->assembly);
        $before = $this->snapshot();

        $this->actingAs($member)->post('/members/assemblies/'.$this->assembly->id.'/votes/'.$this->question->id.'/ballot', ['ballot_end' => 'end', 'ballot_answer' => 'yes'])->assertRedirect();
        $after = $this->snapshot();

        $changed = [];
        foreach ($after as $table => $rows) {
            if ($rows !== $before[$table]) {
                $changed[] = $table;
            }
        }
        // The throttle counter lives in the cache table and the session table holds the flash "Your vote is counted.".
        // Neither holds the choice; the two ballot tables change by one row each.
        $this->assertSame(['assembly_ballots', 'assembly_voters'], array_values(array_diff($changed, ['cache', 'sessions', 'cache_locks'])));
        foreach (['sessions', 'cache'] as $table) {
            $this->assertStringNotContainsString('ballot_answer', implode("\n", $after[$table] ?? []));
        }
        // The session is stored in base64, so the words are looked for in the decoded text (R8-42).
        $sessions = DB::table('sessions')->get();
        $this->assertNotEmpty($sessions);
        foreach ($sessions as $row) {
            $payload = (string) base64_decode((string) $row->payload);
            $this->assertStringContainsString('_token', $payload);
            foreach (['ballot_answer', '_old_input', '"yes"'] as $word) {
                $this->assertStringNotContainsString($word, $payload);
            }
        }
    }

    public function test_no_table_except_assembly_ballots_holds_a_ballot_id(): void
    {
        $this->castEverything();
        $ids = AssemblyBallot::query()->pluck('id')->all();
        $this->assertNotEmpty($ids);
        foreach ($this->snapshot() as $table => $rows) {
            if ($table === 'assembly_ballots') {
                continue;
            }
            foreach ($ids as $id) {
                $this->assertStringNotContainsString($id, implode("\n", $rows), $table);
            }
        }
    }

    public function test_no_ballot_holds_a_member_id_name_address_or_session_id(): void
    {
        $member = User::factory()->ordinary()->create(['first_name' => 'Zora', 'last_name' => 'Unique-Invented', 'email' => 'zora.unique@example.test']);
        $this->attend($this->assembly, $member);
        $this->actingAs($member);
        $this->caster()->question($member, $this->question, 'yes');
        $this->caster()->election($member, $this->election, [(string) $this->candidates[0]->id]);

        $sessionId = session()->getId();
        foreach (DB::table('assembly_ballots')->get() as $row) {
            $this->assertSame(['id', 'vote_id', 'answer', 'choices'], array_keys((array) $row));
            $text = strtolower(json_encode((array) $row));
            foreach (['zora', 'unique', 'example.test', $sessionId] as $needle) {
                $this->assertStringNotContainsString(strtolower($needle), $text);
            }
            foreach ([(string) $member->id, $member->email, $member->first_name] as $secret) {
                foreach (['md5', 'sha1', 'sha256', 'crc32b'] as $algorithm) {
                    $this->assertNotSame(hash($algorithm, $secret), $row->id);
                }
                if (strlen($secret) >= 5) {
                    $this->assertStringNotContainsString(bin2hex($secret), $row->id);
                }
            }
        }
    }

    public function test_fifty_ballot_ids_are_random_hex_not_in_insertion_order_and_not_sorted_by_time(): void
    {
        $order = [];
        DB::listen(function (QueryExecuted $query) use (&$order) {
            if (str_starts_with(strtolower($query->sql), 'insert into') && str_contains($query->sql, 'assembly_ballots')) {
                $order[] = $query->bindings[0];
            }
        });
        for ($i = 0; $i < 50; $i++) {
            $this->assertNull($this->caster()->question($this->voter($this->assembly), $this->question, ['yes', 'no', 'abstain'][$i % 3]));
        }

        $this->assertCount(50, $order);
        $this->assertCount(50, array_unique($order));
        foreach ($order as $id) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        }
        $ascending = $order;
        sort($ascending);
        $descending = array_reverse($ascending);
        $this->assertNotSame($ascending, $order, 'ids rise in the order of casting');
        $this->assertNotSame($descending, $order, 'ids fall in the order of casting');
        // A time-ordered UUID (version 7) has the version digit 7 in position 13 and a rising time in front.
        $this->assertLessThan(50, count(array_filter($order, fn ($id) => $id[12] === '7')));
        $prefixes = array_map(fn ($id) => substr($id, 0, 12), $order);
        $sorted = $prefixes;
        sort($sorted);
        $this->assertNotSame($sorted, $prefixes);
        $this->assertSame(50, AssemblyBallot::query()->count());
    }

    public function test_reading_ballots_without_an_order_follows_the_random_key_on_mysql_and_mariadb(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SQLite keeps a hidden row number in insertion order. The order of stored rows is a property of InnoDB (MySQL, MariaDB).');
        }
        $order = [];
        DB::listen(function (QueryExecuted $query) use (&$order) {
            if (str_starts_with(strtolower($query->sql), 'insert into') && str_contains($query->sql, 'assembly_ballots')) {
                $order[] = $query->bindings[0];
            }
        });
        for ($i = 0; $i < 50; $i++) {
            $this->caster()->question($this->voter($this->assembly), $this->question, 'yes');
        }
        $stored = DB::table('assembly_ballots')->pluck('id')->all();
        $byVote = DB::table('assembly_ballots')->where('vote_id', $this->question->id)->pluck('id')->all();
        $sorted = $order;
        sort($sorted);

        $this->assertSame($sorted, $stored);
        $this->assertSame($sorted, $byVote);
        $this->assertNotSame($order, $stored);
    }

    public function test_reading_voters_without_an_order_follows_the_member_id_on_mysql_and_mariadb(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('SQLite keeps a hidden row number in insertion order. The order of stored rows is a property of InnoDB (MySQL, MariaDB).');
        }
        $members = [];
        for ($i = 0; $i < 12; $i++) {
            $members[] = $this->voter($this->assembly);
        }
        foreach (array_reverse($members) as $member) {
            $this->assertNull($this->caster()->question($member, $this->question, 'yes'));
        }
        $expected = collect($members)->pluck('id')->all();

        $this->assertSame($expected, array_map('intval', DB::table('assembly_voters')->pluck('user_id')->all()));
        $this->assertSame($expected, array_map('intval', DB::table('assembly_voters')->where('vote_id', $this->question->id)->pluck('user_id')->all()));
    }

    public function test_a_cast_writes_no_log_record(): void
    {
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records) {
            $records[] = $event->message;
        });

        $this->castEverything();

        $this->assertSame([], $records);
        $this->assertGreaterThan(0, AssemblyBallot::query()->count());
    }

    public function test_a_cast_queues_nothing_and_sends_no_mail(): void
    {
        Queue::fake();
        Mail::fake();
        $this->castEverything();

        Queue::assertNothingPushed();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_cast_writes_nothing_to_the_session(): void
    {
        $member = $this->voter($this->assembly);
        $this->actingAs($member);
        session()->put('marker', 'kept');
        $before = session()->all();
        $this->castEverything();
        $this->caster()->question($member, $this->question, 'yes');

        $this->assertSame($before, session()->all());
        $this->assertNull(session()->get('errors'));
        $this->assertSame([], session()->get('_flash.new', []));
        $this->assertSame([], session()->get('_old_input', []));
    }

    public function test_a_cast_reads_and_writes_no_cache_key(): void
    {
        config(['cache.default' => 'database']);
        $events = [];
        foreach ([CacheHit::class, CacheMissed::class, KeyWritten::class, KeyForgotten::class] as $class) {
            Event::listen($class, function ($event) use (&$events) {
                $events[] = $event::class;
            });
        }
        $this->castEverything();

        $this->assertSame([], $events);
        $this->assertSame(0, DB::table('cache')->count());
    }

    /** A real database error on the ballot insert, with the bindings in the message, as a real server would give. */
    private function failTheBallotInsert(): void
    {
        DB::connection()->beforeExecuting(function (string $query, array $bindings) {
            if (str_starts_with(strtolower($query), 'insert into') && str_contains($query, 'assembly_ballots')) {
                throw new QueryException(DB::getDefaultConnection(), $query, $bindings, new \PDOException('SQLSTATE[HY000]: duplicate entry '.implode(',', array_map('strval', $bindings))));
            }
        });
    }

    public function test_a_forced_database_error_gives_ballot_not_stored_without_message_bindings_or_previous(): void
    {
        $this->failTheBallotInsert();
        $member = $this->voter($this->assembly);

        try {
            $this->caster()->question($member, $this->question, 'abstain');
            $this->fail('BallotNotStored expected');
        } catch (BallotNotStored $e) {
            $this->assertSame('The ballot was not stored.', $e->getMessage());
            $this->assertNull($e->getPrevious());
            $this->assertSame(0, $e->getCode());
            $this->assertFalse(method_exists($e, 'context'));
            foreach (['abstain', 'insert', 'assembly_ballots', 'SQLSTATE', 'duplicate'] as $needle) {
                $this->assertStringNotContainsString($needle, $e->getMessage());
            }
        }
        $this->assertSame(0, AssemblyVoter::query()->count());
    }

    public function test_the_trace_of_ballot_not_stored_holds_no_choice_even_with_exception_args_on(): void
    {
        $before = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
        try {
            $this->failTheBallotInsert();
            $member = $this->voter($this->assembly);
            $choice = 'abstain';
            $ids = [(string) $this->candidates[2]->id, (string) $this->candidates[0]->id];

            foreach ([fn () => $this->caster()->question($member, $this->question, $choice), fn () => $this->caster()->election($member, $this->election, $ids)] as $cast) {
                try {
                    $cast();
                    $this->fail('BallotNotStored expected');
                } catch (BallotNotStored $e) {
                    $text = $e->getTraceAsString();
                    $this->assertStringNotContainsString('abstain', $text);
                    foreach ($e->getTrace() as $frame) {
                        if (($frame['class'] ?? '') === CastBallot::class) {
                            foreach ($frame['args'] ?? [] as $argument) {
                                $this->assertFalse(is_string($argument) || is_array($argument), 'a string or array argument is in the trace of '.$frame['function']);
                            }
                        }
                    }
                    $this->assertStringContainsString('SensitiveParameterValue', $text);
                    $trace = $e->getTrace();
                    array_walk_recursive($trace, function ($value) use ($choice) {
                        $this->assertNotSame($choice, $value);
                    });
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $before);
        }
    }

    public function test_reporting_ballot_not_stored_logs_no_choice_no_sql_and_no_binding(): void
    {
        $records = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records) {
            $records[] = json_encode([$event->level, $event->message, $event->context], JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $bindings = [];
        DB::connection()->beforeExecuting(function (string $query, array $values) use (&$bindings) {
            if (str_contains($query, 'assembly_ballots')) {
                $bindings = $values;
            }
        });
        $this->failTheBallotInsert();
        $member = $this->voter($this->assembly);
        $this->actingAs($member);

        try {
            $this->caster()->question($member, $this->question, 'abstain');
            $this->fail('BallotNotStored expected');
        } catch (BallotNotStored $e) {
            app(ExceptionHandler::class)->report($e);
        }

        $this->assertNotEmpty($records, 'the framework reports the exception');
        $all = implode("\n", $records);
        $this->assertStringContainsString('The ballot was not stored.', $all);
        foreach (['abstain', 'insert into', 'assembly_ballots', 'SQLSTATE', 'duplicate entry'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $all);
        }
        foreach ($bindings as $value) {
            if (is_string($value) && strlen($value) >= 16) {
                $this->assertStringNotContainsString($value, $all);
            }
        }
    }

    public function test_the_app_registers_no_query_listener(): void
    {
        // The framework's own debug page keeps the queries of a request when APP_DEBUG is on (never on the live site). Nothing else may listen.
        $listeners = (fn () => $this->listeners[QueryExecuted::class] ?? [])->call(app('events'));
        foreach ($listeners as $listener) {
            $file = (new \ReflectionFunction($listener))->getFileName();
            $this->assertStringEndsWith('Illuminate/Foundation/Exceptions/Renderer/Listener.php', (string) $file);
        }
        $this->assertFalse(app('events')->hasListeners('Illuminate\Database\Events\*'));
        $needles = ['DB::listen', 'Connection::listen', '->listen(', 'beforeExecuting', 'whenQueryingForLongerThan', 'QueryExecuted', 'DB::enableQueryLog', 'enableQueryLog', 'whenRequestLifecycleIsLongerThan'];
        foreach (['app', 'bootstrap', 'config', 'routes'] as $folder) {
            foreach ($this->phpFiles(base_path($folder)) as $file) {
                $source = (string) file_get_contents($file);
                foreach ($needles as $needle) {
                    $this->assertStringNotContainsString($needle, $source, $file);
                }
            }
        }
    }

    /** @return list<string> */
    private function phpFiles(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (in_array($file->getExtension(), ['php', 'blade'], true)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    public function test_only_the_listed_classes_name_the_ballot_and_voter_tables(): void
    {
        // Each file names the tables on purpose. R8-12 and R8-14 add their class here when they are built.
        $allowed = [
            'app/Models/AssemblyBallot.php', 'app/Models/AssemblyVoter.php',
            'app/Assembly/CastBallot.php', 'app/Assembly/Eligibility.php', 'app/Assembly/Tally.php',
            // Counts voters for "N of M have voted" and deletes voters and ballots when a vote is canceled (R8-12). Never calls Tally.
            'app/Assembly/VoteControl.php',
            // Closing counts the voters against the ballots by grouped counts and writes the result (R8-14). Never a single ballot.
            'app/Assembly/VoteResult.php',
            // Confirming counts again, then deletes the vote's ballots, voters and exclusions in one transaction (R8-14).
            'app/Assembly/Confirm.php',
            // On staging only: asks whether an example member has a row at all, so that "remove" leaves them (R1-96). Never for which vote.
            'app/ExampleData/ExampleData.php',
            // The list of references to users, the dump that leaves the rows out, and the restore that cancels open votes.
            'app/Members/AnonymizeMember.php', 'app/Backup/SqlDumper.php', 'app/Console/Commands/RestoreBackup.php',
        ];
        $found = [];
        foreach (['app', 'resources', 'routes', 'bootstrap', 'config', 'database/seeders', 'database/factories'] as $folder) {
            foreach ($this->phpFiles(base_path($folder)) as $file) {
                if (preg_match('/assembly_ballots|assembly_voters|AssemblyBallot|AssemblyVoter\b/', (string) file_get_contents($file)) === 1) {
                    $found[] = str_replace(base_path().'/', '', $file);
                }
            }
        }
        sort($found);
        $allowed = array_values(array_unique($allowed));
        sort($allowed);
        $this->assertSame([], array_values(array_diff($found, $allowed)), 'another file names the ballot or voter tables');
    }

    public function test_tally_runs_only_grouped_count_queries_on_ballots(): void
    {
        $this->caster()->question($this->voter($this->assembly), $this->question, 'yes');
        $this->caster()->election($this->voter($this->assembly), $this->election, [(string) $this->candidates[0]->id]);
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries) {
            if (str_contains($query->sql, 'assembly_ballots')) {
                $queries[] = strtolower($query->sql);
            }
        });

        (new Tally)->forVote($this->question);
        (new Tally)->forVote($this->election);

        $this->assertCount(2, $queries);
        foreach ($queries as $sql) {
            $this->assertStringContainsString('count(', $sql);
            $this->assertStringContainsString('group by', $sql);
            $this->assertStringNotContainsString('select *', $sql);
            $this->assertDoesNotMatchRegularExpression('/^select\s.*\bid\b.*\sfrom\b/', $sql);
        }
    }

    public function test_unopposed_cast_writes_one_voter_and_one_answer_ballot(): void
    {
        $solo = $this->unopposed($this->assembly, AssemblyVote::OPEN, null, 'Una Solo (example)', ['position' => 3]);
        $member = $this->voter($this->assembly);
        $before = $this->snapshot();

        $this->assertNull($this->caster()->question($member, $solo, 'yes'));
        $after = $this->snapshot();

        $changed = array_keys(array_filter($after, fn ($rows, $table) => $rows !== $before[$table], ARRAY_FILTER_USE_BOTH));
        sort($changed);
        $this->assertSame(['assembly_ballots', 'assembly_voters'], $changed);
        $ballot = AssemblyBallot::query()->where('vote_id', $solo->id)->get();
        $this->assertCount(1, $ballot);
        $this->assertSame(['yes', null], [$ballot[0]->answer, $ballot[0]->choices]);
    }

    /** R8-42: with the same member and the same vote the number is a new one every time, so it is not made from them. */
    public function test_the_same_member_and_vote_give_a_different_ballot_number_each_time(): void
    {
        $member = $this->voter($this->assembly);
        $ids = [];
        for ($i = 0; $i < 3; $i++) {
            DB::table('assembly_ballots')->delete();
            DB::table('assembly_voters')->delete();
            $this->assertNull($this->caster()->question($member, $this->question, 'yes'));
            $ids[] = DB::table('assembly_ballots')->sole()->id;
        }
        $this->assertCount(3, array_unique($ids));
    }
}
