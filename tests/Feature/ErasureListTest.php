<?php

namespace Tests\Feature;

use App\Members\ErasureList;
use App\Members\ErasureListException;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** R1-32: the list of ended memberships, outside the database. */
class ErasureListTest extends TestCase
{
    use RefreshDatabase;

    private ErasureList $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->list = new ErasureList;
    }

    private function file(): string
    {
        return (string) File::get(config('ern.erasure_list'));
    }

    /** @return list<string> */
    private function lines(): array
    {
        return explode("\n", rtrim($this->file(), "\n"));
    }

    public function test_the_first_line_is_the_check_value_and_each_ending_is_one_line(): void
    {
        $this->travelTo(now('UTC')->addDay()->setTime(12, 0));
        $member = User::factory()->create();
        $this->list->append($member, now());

        $lines = $this->lines();
        $this->assertCount(2, $lines);
        $this->assertSame('ern-ended-memberships v1 '.hash_hmac('sha256', 'ern-ended-memberships-check', config('ern.erasure_key')), $lines[0]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64} \d{4}-\d{2}-\d{2}$/', $lines[1]);
        $this->assertSame([$this->list->hash($member) => now(config('ern.event_timezone'))->format('Y-m-d')], $this->list->entries());
    }

    public function test_the_date_is_the_day_in_the_event_time_zone(): void
    {
        foreach ([['2026-12-13 23:30:00', '2026-12-14'], ['2026-07-01 22:30:00', '2026-07-02'], ['2026-07-01 21:30:00', '2026-07-01']] as [$moment, $day]) {
            File::delete(config('ern.erasure_list'));
            $this->travelTo(CarbonImmutable::parse($moment, 'UTC'));
            $member = User::factory()->create();

            $this->list->append($member, now());

            $this->assertSame([$this->list->hash($member) => $day], $this->list->entries());
        }
    }

    public function test_old_and_new_lines_in_one_file_are_both_read(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-13 23:30:00', 'UTC'));
        $old = User::factory()->create();
        $new = User::factory()->create();
        $key = (string) config('ern.erasure_key');
        File::ensureDirectoryExists(dirname(config('ern.erasure_list')));
        // A line as the code before R8-34 wrote it: the UTC day.
        File::put(config('ern.erasure_list'), 'ern-ended-memberships v1 '.hash_hmac('sha256', 'ern-ended-memberships-check', $key)."\n".$this->list->hash($old)." 2026-12-13\n");

        $this->list->append($new, now());

        $this->assertSame([$this->list->hash($old) => '2026-12-13', $this->list->hash($new) => '2026-12-14'], $this->list->entries());
    }

    public function test_the_list_holds_no_plain_id_name_or_address(): void
    {
        $member = User::factory()->create(['id' => 4711, 'first_name' => 'Lukas', 'last_name' => 'Brandt', 'email' => 'lukas.brandt@uni-example.test', 'slug' => 'lukas-brandt']);
        $this->list->append($member, now());

        $content = $this->file();
        // A hash is hex, so only text with letters beyond a-f cannot turn up in it by chance. The id is checked as a whole field.
        foreach (['Lukas', 'Brandt', 'lukas', 'uni-example', 'brandt'] as $text) {
            $this->assertStringNotContainsString($text, $content);
        }
        foreach (array_slice($this->lines(), 1) as $line) {
            $this->assertNotContains('4711', explode(' ', $line));
        }
        $this->assertNotSame(hash('sha256', '4711'), $this->list->hash($member));
        $this->assertNotContains(hash('sha256', 'member|4711'), explode(' ', $this->lines()[1]));
    }

    public function test_the_hash_does_not_change_when_the_application_key_changes(): void
    {
        $member = User::factory()->create();
        $before = $this->list->hash($member);

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);

        $this->assertSame($before, $this->list->hash($member));
    }

    public function test_the_hash_changes_with_the_erasure_key(): void
    {
        $member = User::factory()->create();
        $before = $this->list->hash($member);

        config(['ern.erasure_key' => str_repeat('k', 40)]);

        $this->assertNotSame($before, $this->list->hash($member));
    }

    public function test_the_same_id_with_another_creation_time_gives_another_hash(): void
    {
        $a = User::factory()->create(['id' => 5, 'created_at' => '2027-01-01 10:00:00']);
        $hashA = $this->list->hash($a);
        $a->forceFill(['created_at' => '2027-03-01 10:00:00']);

        $this->assertNotSame($hashA, $this->list->hash($a));
    }

    public function test_a_withdrawn_line_cancels_an_ending_and_a_later_ending_counts_again(): void
    {
        $member = User::factory()->create();
        $hash = $this->list->hash($member);

        $this->list->append($member, now());
        $this->assertArrayHasKey($hash, $this->list->entries());

        $this->list->withdraw($member, now());
        $this->assertSame([], $this->list->entries());

        $this->list->append($member, now());
        $this->assertArrayHasKey($hash, $this->list->entries());
    }

    public function test_a_damaged_line_is_reported_as_damaged(): void
    {
        $member = User::factory()->create();
        $this->list->append($member, now());
        $path = config('ern.erasure_list');

        foreach (["not a record\n", substr($this->lines()[1], 0, 30).'!'."\n"] as $bad) {
            File::put($path, $this->lines()[0]."\n".$bad);
            try {
                $this->list->entries();
                $this->fail('A damaged list must stop.');
            } catch (ErasureListException $e) {
                $this->assertSame('The list of ended memberships is damaged. Nothing was changed. Tell the person who maintains the platform.', $e->getMessage());
            }
        }
    }

    public function test_a_wrong_key_is_refused_for_reading_and_writing_and_the_file_is_unchanged(): void
    {
        $member = User::factory()->create();
        $this->list->append($member, now());
        $before = $this->file();
        config(['ern.erasure_key' => str_repeat('x', 40)]);

        foreach ([fn () => $this->list->entries(), fn () => $this->list->assertUsable(true), fn () => $this->list->append($member, now())] as $action) {
            try {
                $action();
                $this->fail('A wrong key must stop.');
            } catch (ErasureListException $e) {
                $this->assertSame("The erasure key does not match the list. Put back ERN_ERASURE_KEY from the key holders' copy first.", $e->getMessage());
            }
        }
        $this->assertSame($before, $this->file());
    }

    public function test_a_missing_key_with_an_empty_list_refuses_writing_but_allows_reading(): void
    {
        config(['ern.erasure_key' => '']);

        $this->assertSame([], $this->list->entries());
        $this->list->assertUsable(false);
        $this->expectException(ErasureListException::class);
        $this->expectExceptionMessage('The erasure key is missing. Upload the site again, then try once more.');
        $this->list->assertUsable(true);
    }

    public function test_a_missing_key_with_a_list_is_refused_for_reading(): void
    {
        $this->list->append(User::factory()->create(), now());
        config(['ern.erasure_key' => '']);

        $this->expectException(ErasureListException::class);
        $this->expectExceptionMessage('The erasure key does not match the list.');
        $this->list->entries();
    }

    public function test_appending_never_shortens_the_file(): void
    {
        $this->list->append(User::factory()->create(), now());
        $first = $this->file();
        $this->list->append(User::factory()->create(), now());

        $this->assertStringStartsWith($first, $this->file());
        $this->assertGreaterThan(strlen($first), strlen($this->file()));
        $this->assertCount(2, $this->list->entries());
    }

    public function test_the_file_and_folder_are_readable_by_the_owner_only(): void
    {
        $this->list->append(User::factory()->create(), now());
        clearstatcache();

        $this->assertSame('0600', substr(sprintf('%o', fileperms(config('ern.erasure_list'))), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms(dirname(config('ern.erasure_list')))), -4));
    }

    public function test_a_cut_off_line_does_not_block_the_list_and_the_next_write_repairs_it(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->list->append($first, now());
        // A write that failed part-way: half a hash, no line break.
        file_put_contents(config('ern.erasure_list'), substr(hash('sha256', 'x'), 0, 30), FILE_APPEND);

        // Reading works before the repair, and holds the real entry only.
        $this->assertSame([$this->list->hash($first)], array_keys($this->list->entries()));

        $this->list->append($second, now());

        $this->assertEqualsCanonicalizing([$this->list->hash($first), $this->list->hash($second)], array_keys($this->list->entries()));
        $this->assertCount(4, $this->lines());
        $this->assertStringEndsWith("\n", $this->file());
    }

    public function test_a_cut_off_line_with_a_date_or_withdrawn_word_is_also_skipped(): void
    {
        $member = User::factory()->create();
        $this->list->append($member, now());
        $hash = $this->list->hash($member);

        foreach ([$hash.' 2027-0', $hash.' 2027-01-02 with', hash('sha256', 'y')] as $cut) {
            file_put_contents(config('ern.erasure_list'), $cut, FILE_APPEND);
            $this->assertContains($hash, array_keys($this->list->entries()));
            $this->list->append(User::factory()->create(), now());
        }
        $this->assertCount(4, $this->list->entries());
    }
}
