<?php

namespace Tests\Unit;

use App\Teaching\WithdrawalRecord;
use App\Teaching\WithdrawalRecordException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\UnreadableFolderStream;
use Tests\TestCase;

/** R3-32: the record of withdrawn permissions, as a file. No database, no real person. */
class WithdrawalRecordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 10:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        UnreadableFolderStream::unregister();
        parent::tearDown();
    }

    private function folder(): string
    {
        return config('ern.withdrawal_folder');
    }

    private function file(string $month = '2026-12'): string
    {
        return $this->folder().'/withdrawals-'.$month.'.txt';
    }

    public function test_a_missing_folder_and_an_empty_file_mean_no_entries(): void
    {
        $this->assertSame([], (new WithdrawalRecord)->entries());

        File::ensureDirectoryExists($this->folder());
        File::put($this->file(), '');

        $this->assertSame([], (new WithdrawalRecord)->entries());
    }

    public function test_a_line_is_added_and_read_back(): void
    {
        (new WithdrawalRecord)->append([['unit', 12, 1795000000, 'share', 'speaker'], ['proposal', 7, 1794000000, 'rec', 'team']]);

        $this->assertSame(Carbon::now()->getTimestamp().' unit 12 1795000000 share speaker'."\n".Carbon::now()->getTimestamp().' proposal 7 1794000000 rec team'."\n", file_get_contents($this->file()));
        $this->assertSame([
            ['time' => Carbon::now()->getTimestamp(), 'kind' => 'unit', 'id' => 12, 'created' => 1795000000, 'permission' => 'share', 'by' => 'speaker'],
            ['time' => Carbon::now()->getTimestamp(), 'kind' => 'proposal', 'id' => 7, 'created' => 1794000000, 'permission' => 'rec', 'by' => 'team'],
        ], (new WithdrawalRecord)->entries());
    }

    public function test_the_record_holds_no_personal_data(): void
    {
        (new WithdrawalRecord)->append([['unit', 12, 1795000000, 'rec', 'speaker']]);

        foreach (explode("\n", trim((string) file_get_contents($this->file()))) as $line) {
            $this->assertMatchesRegularExpression('/^\d+ (unit|proposal) \d+ \d+ (rec|share|adapt) (speaker|team)$/', $line);
        }
        // A line with anything else is refused, never written.
        $this->expectException(WithdrawalRecordException::class);
        (new WithdrawalRecord)->append([['unit', 12, 1795000000, 'Zora Invented', 'speaker']]);
    }

    public function test_the_files_are_created_with_mode_600_in_a_700_folder(): void
    {
        $folder = $this->folder().'/new-folder';
        config(['ern.withdrawal_folder' => $folder]);
        $old = umask(0022);
        try {
            (new WithdrawalRecord)->append([['unit', 1, 1795000000, 'rec', 'speaker']]);
        } finally {
            umask($old);
        }

        $this->assertSame('0700', substr(sprintf('%o', fileperms($folder)), -4));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($folder.'/withdrawals-2026-12.txt')), -4));
    }

    public function test_lines_are_only_added_and_never_cut_short(): void
    {
        $record = new WithdrawalRecord;
        $record->append([['unit', 1, 1795000000, 'rec', 'speaker']]);
        $first = (string) file_get_contents($this->file());
        $record->append([['unit', 2, 1795000000, 'rec', 'speaker']]);

        $this->assertStringStartsWith($first, (string) file_get_contents($this->file()));
        $this->assertCount(2, $record->entries());
    }

    public function test_a_cut_off_last_line_is_skipped_and_the_next_write_ends_it(): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->file(), "1797160000 unit 12 1795000000 share speaker\n1797160001 unit 13 17950");

        $this->assertCount(1, (new WithdrawalRecord)->entries());

        (new WithdrawalRecord)->append([['unit', 14, 1795000000, 'rec', 'team']]);
        $entries = (new WithdrawalRecord)->entries();

        $this->assertSame([12, 14], array_column($entries, 'id'));
    }

    #[DataProvider('cutOffLines')]
    public function test_every_start_of_a_line_counts_as_cut_off(string $line): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->file(), "1797160000 unit 12 1795000000 share speaker\n".$line);

        $this->assertCount(1, (new WithdrawalRecord)->entries());
    }

    /** @return array<string, array{string}> */
    public static function cutOffLines(): array
    {
        return ['digits' => ['17971'], 'time and space' => ['1797160001 '], 'kind part' => ['1797160001 prop'], 'id' => ['1797160001 unit 1'], 'created' => ['1797160001 unit 1 17950'], 'permission' => ['1797160001 unit 1 1795000000 sh'], 'by' => ['1797160001 unit 1 1795000000 share spe']];
    }

    #[DataProvider('damagedLines')]
    public function test_a_damaged_line_stops_the_reading(string $content): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->file(), $content);

        $this->expectException(WithdrawalRecordException::class);
        $this->expectExceptionMessage('The list of withdrawn permissions is damaged. Nothing was changed.');
        (new WithdrawalRecord)->entries();
    }

    /** @return array<string, array{string}> */
    public static function damagedLines(): array
    {
        return [
            'words' => ["hello world\n"],
            'a name' => ["1797160000 unit 12 1795000000 share Zora\n"],
            'a bad middle line' => ["1797160000 unit 12 1795000000 share speaker\nnonsense\n1797160000 unit 12 1795000000 share speaker\n"],
            'a bad last line' => ["1797160000 unit 12 1795000000 share speaker\n1797160000 unit x"],
            'too many parts' => ["1797160000 unit 12 1795000000 share speaker extra\n"],
        ];
    }

    public function test_a_failed_write_is_reported_with_the_class_only_and_does_not_throw(): void
    {
        // The "folder" is a file, so nothing can be written there.
        $file = sys_get_temp_dir().'/ern-not-a-folder-'.bin2hex(random_bytes(4));
        File::put($file, 'x');
        config(['ern.withdrawal_folder' => $file]);
        Log::spy();

        WithdrawalRecord::appendSafely([['unit', 1, 1795000000, 'rec', 'speaker']]);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['error' => WithdrawalRecordException::class]);
        File::delete($file);
    }

    public function test_prune_deletes_month_files_older_than_45_days_and_nothing_else(): void
    {
        File::ensureDirectoryExists($this->folder());
        // Today is 9 December 2026. 45 days ago is 25 October: a month that ended on 31 October stays, one that ended on 30 September goes.
        foreach (['2026-08', '2026-09', '2026-10', '2026-11', '2026-12'] as $month) {
            File::put($this->file($month), "1797160000 unit 12 1795000000 share speaker\n");
        }
        File::put($this->folder().'/ended-memberships.txt', 'keep');
        File::put($this->folder().'/withdrawals-2026-09.txt.bak', 'keep');
        File::put($this->folder().'/notes.txt', 'keep');

        $deleted = (new WithdrawalRecord)->prune();

        $this->assertSame(2, $deleted);
        $this->assertFileDoesNotExist($this->file('2026-08'));
        $this->assertFileDoesNotExist($this->file('2026-09'));
        $this->assertFileExists($this->file('2026-10'));
        $this->assertFileExists($this->file('2026-11'));
        $this->assertFileExists($this->file('2026-12'));
        $this->assertSame('keep', file_get_contents($this->folder().'/ended-memberships.txt'));
        $this->assertFileExists($this->folder().'/withdrawals-2026-09.txt.bak');
        $this->assertFileExists($this->folder().'/notes.txt');
    }

    public function test_prune_with_no_folder_does_nothing(): void
    {
        $this->assertSame(0, (new WithdrawalRecord)->prune());
    }

    public function test_an_unreadable_folder_or_file_gives_the_fixed_text_and_never_a_path(): void
    {
        foreach (['folder', 'file'] as $mode) {
            UnreadableFolderStream::register($mode);
            config(['ern.withdrawal_folder' => 'unreadable://secret-server-path/erasures']);

            try {
                (new WithdrawalRecord)->entries();
                $this->fail('An unreadable record must throw.');
            } catch (WithdrawalRecordException $e) {
                $this->assertSame('The list of withdrawn permissions could not be read. Nothing was changed. Tell the person who maintains the platform.', $e->getMessage());
                $this->assertStringNotContainsString('secret-server-path', $e->getMessage());
            }
            UnreadableFolderStream::unregister();
        }
    }

    public function test_an_abstract_line_is_added_to_its_own_file_and_read_back_in_order(): void
    {
        (new WithdrawalRecord)->appendAbstract([[31, 1797000000, 'hidden'], [31, 1797000000, 'shown']]);
        (new WithdrawalRecord)->append([['unit', 12, 1795000000, 'share', 'speaker']]);

        $now = Carbon::now()->getTimestamp();
        $this->assertSame($now.' abstract 31 1797000000 hidden'."\n".$now.' abstract 31 1797000000 shown'."\n", file_get_contents($this->folder().'/abstracts-2026-12.txt'));
        $this->assertSame([
            ['time' => $now, 'id' => 31, 'created' => 1797000000, 'word' => 'hidden'],
            ['time' => $now, 'id' => 31, 'created' => 1797000000, 'word' => 'shown'],
        ], (new WithdrawalRecord)->abstractEntries());
        // The teaching reader never sees the abstract lines.
        $this->assertCount(1, (new WithdrawalRecord)->entries());
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->folder().'/abstracts-2026-12.txt')), -4));
    }

    public function test_an_abstract_line_of_the_wrong_shape_is_refused_and_nothing_is_written(): void
    {
        try {
            (new WithdrawalRecord)->appendAbstract([[31, 1797000000, 'hidden'], [31, 1797000000, 'A title']]);
            $this->fail('A word that is not allowed must be refused.');
        } catch (WithdrawalRecordException) {
            $this->assertFileDoesNotExist($this->folder().'/abstracts-2026-12.txt');
        }
    }

    public function test_a_damaged_abstract_file_is_refused_and_a_cut_off_last_line_is_skipped(): void
    {
        File::ensureDirectoryExists($this->folder());
        $file = $this->folder().'/abstracts-2026-12.txt';
        File::put($file, "1797160000 abstract 31 1797000000 hidden\n1797160001 abstract 32 1797000000 wit");
        $this->assertCount(1, (new WithdrawalRecord)->abstractEntries());

        // Ended by a later write, the cut-off line stays skipped.
        File::put($file, "1797160000 abstract 31 1797000000 hidden\n1797160001 abstract 32 1\n1797160002 abstract 33 1797000000 deleted\n");
        $this->assertCount(2, (new WithdrawalRecord)->abstractEntries());

        File::put($file, "1797160000 abstract 31 1797000000 hidden\nthis is not a record\n");
        $this->expectException(WithdrawalRecordException::class);
        $this->expectExceptionMessage('The list of withdrawn permissions is damaged.');
        (new WithdrawalRecord)->abstractEntries();
    }

    public function test_prune_deletes_old_abstract_month_files_too(): void
    {
        File::ensureDirectoryExists($this->folder());
        foreach (['2026-08', '2026-09', '2026-10', '2026-12'] as $month) {
            File::put($this->folder().'/abstracts-'.$month.'.txt', "1797160000 abstract 31 1797000000 hidden\n");
        }
        File::put($this->folder().'/abstracts-2026-09.txt.bak', 'keep');

        $this->assertSame(2, (new WithdrawalRecord)->prune());

        $this->assertFileDoesNotExist($this->folder().'/abstracts-2026-08.txt');
        $this->assertFileDoesNotExist($this->folder().'/abstracts-2026-09.txt');
        $this->assertFileExists($this->folder().'/abstracts-2026-10.txt');
        $this->assertFileExists($this->folder().'/abstracts-2026-12.txt');
        $this->assertFileExists($this->folder().'/abstracts-2026-09.txt.bak');
    }

    public function test_a_submission_line_is_added_to_its_own_file_with_the_exact_shape_and_the_other_readers_never_see_it(): void
    {
        (new WithdrawalRecord)->appendSubmission([[41, 1797000000]]);
        WithdrawalRecord::appendSubmissionSafely([[42, 1797000100]]);
        (new WithdrawalRecord)->append([['unit', 12, 1795000000, 'share', 'speaker']]);
        (new WithdrawalRecord)->appendAbstract([[31, 1797000000, 'hidden']]);

        $now = Carbon::now()->getTimestamp();
        $this->assertSame($now.' submission 41 1797000000 deleted'."\n".$now.' submission 42 1797000100 deleted'."\n", file_get_contents($this->folder().'/submissions-2026-12.txt'));
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->folder().'/submissions-2026-12.txt')), -4));
        $this->assertCount(1, (new WithdrawalRecord)->entries());
        $this->assertCount(1, (new WithdrawalRecord)->abstractEntries());
    }

    public function test_a_submission_line_of_the_wrong_shape_is_refused_and_nothing_is_written(): void
    {
        try {
            (new WithdrawalRecord)->appendSubmission([[41, 1797000000], [41, 'A title']]);
            $this->fail('A value that is not a number must be refused.');
        } catch (WithdrawalRecordException) {
            $this->assertFileDoesNotExist($this->folder().'/submissions-2026-12.txt');
        }
        WithdrawalRecord::appendSubmissionSafely([]);
        $this->assertFileDoesNotExist($this->folder().'/submissions-2026-12.txt');
    }

    public function test_prune_deletes_old_submission_month_files_and_nothing_else(): void
    {
        File::ensureDirectoryExists($this->folder());
        foreach (['2026-08', '2026-09', '2026-10', '2026-12'] as $month) {
            File::put($this->folder().'/submissions-'.$month.'.txt', "1797160000 submission 41 1797000000 deleted\n");
        }
        File::put($this->folder().'/submissions-2026-09.txt.bak', 'keep');
        File::put($this->folder().'/submissions.txt', 'keep');

        $this->assertSame(2, (new WithdrawalRecord)->prune());

        $this->assertFileDoesNotExist($this->folder().'/submissions-2026-08.txt');
        $this->assertFileDoesNotExist($this->folder().'/submissions-2026-09.txt');
        $this->assertFileExists($this->folder().'/submissions-2026-10.txt');
        $this->assertFileExists($this->folder().'/submissions-2026-12.txt');
        $this->assertFileExists($this->folder().'/submissions-2026-09.txt.bak');
        $this->assertFileExists($this->folder().'/submissions.txt');
    }

    private function submissionFile(string $month = '2026-12'): string
    {
        return $this->folder().'/submissions-'.$month.'.txt';
    }

    public function test_submission_entries_are_read_in_record_order(): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->submissionFile('2026-12'), "1797160000 submission 7 1797000000 deleted\n1797160100 submission 3 1797000500 deleted\n");
        File::put($this->submissionFile('2026-11'), "1795000000 submission 9 1794000000 deleted\n");

        $this->assertSame([
            ['time' => 1795000000, 'id' => 9, 'created' => 1794000000],
            ['time' => 1797160000, 'id' => 7, 'created' => 1797000000],
            ['time' => 1797160100, 'id' => 3, 'created' => 1797000500],
        ], (new WithdrawalRecord)->submissionEntries());
    }

    public function test_an_empty_or_missing_folder_gives_no_submission_entries(): void
    {
        $this->assertSame([], (new WithdrawalRecord)->submissionEntries());

        File::ensureDirectoryExists($this->folder());
        File::put($this->submissionFile(), '');

        $this->assertSame([], (new WithdrawalRecord)->submissionEntries());
    }

    /** @return array<string, array{string}> */
    public static function cutOffSubmissionLines(): array
    {
        return ['only the time' => ['1797160'], 'nothing' => [''], 'to the word' => ['1797160100 submis'], 'to the id' => ['1797160100 submission 4'], 'to the created time' => ['1797160100 submission 4 17970'], 'to the end word' => ['1797160100 submission 4 1797000500 del']];
    }

    #[DataProvider('cutOffSubmissionLines')]
    public function test_a_cut_off_submission_line_is_skipped_and_ended_later(string $cut): void
    {
        File::ensureDirectoryExists($this->folder());
        // As the last line (no line break), and in the middle (a later write ended it with a line break).
        File::put($this->submissionFile(), "1797160000 submission 7 1797000000 deleted\n".$cut);
        $this->assertCount(1, (new WithdrawalRecord)->submissionEntries());

        File::put($this->submissionFile(), "1797160000 submission 7 1797000000 deleted\n".$cut."\n1797160200 submission 8 1797000800 deleted\n");
        $this->assertCount(2, (new WithdrawalRecord)->submissionEntries());
    }

    /** @return array<string, array{string}> */
    public static function damagedSubmissionLines(): array
    {
        return [
            'an abstract line' => ['1797160000 abstract 7 1797000000 deleted'],
            'a unit line' => ['1797160000 unit 7 1797000000 rec speaker'],
            'another word' => ['1797160000 submission 7 1797000000 hidden'],
            'a name in it' => ['1797160000 submission 7 1797000000 deleted Invented Person'],
            'text' => ['this is not a record'],
        ];
    }

    #[DataProvider('damagedSubmissionLines')]
    public function test_a_line_of_another_kind_in_a_submission_file_is_damaged(string $line): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->submissionFile(), "1797160000 submission 6 1797000000 deleted\n".$line."\n");

        $this->expectException(WithdrawalRecordException::class);
        $this->expectExceptionMessage('is damaged. Nothing was changed.');

        (new WithdrawalRecord)->submissionEntries();
    }

    public function test_abstract_and_withdrawal_reading_is_unchanged(): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->file(), "1797160000 unit 12 1795000000 share speaker\n1797160100 prop");
        File::put($this->folder().'/abstracts-2026-12.txt', "1797160000 abstract 31 1797000000 hidden\n1797160100 abstract 31 17970");
        File::put($this->submissionFile(), "1797160000 submission 7 1797000000 deleted\n");

        $this->assertSame([['time' => 1797160000, 'kind' => 'unit', 'id' => 12, 'created' => 1795000000, 'permission' => 'share', 'by' => 'speaker']], (new WithdrawalRecord)->entries());
        $this->assertSame([['time' => 1797160000, 'id' => 31, 'created' => 1797000000, 'word' => 'hidden']], (new WithdrawalRecord)->abstractEntries());
        // A submission line is not an abstract line and the other way round.
        File::put($this->folder().'/abstracts-2026-12.txt', "1797160000 submission 31 1797000000 deleted\n");
        $this->expectException(WithdrawalRecordException::class);
        (new WithdrawalRecord)->abstractEntries();
    }

    public function test_search_lines_are_written_and_pruned_with_their_month(): void
    {
        WithdrawalRecord::appendSearchSafely([[7, 1767000000]]);

        $this->assertSame("1796810400 search 7 1767000000 emails-off\n", file_get_contents($this->folder().'/searches-2026-12.txt'));
        $this->assertFileDoesNotExist($this->file());

        // A wrong shape is refused and nothing is written.
        $this->assertCount(1, glob($this->folder().'/searches-*.txt'));
        try {
            (new WithdrawalRecord)->appendSearch([[-1, 5]]);
            $this->fail('A line of the wrong shape was written.');
        } catch (WithdrawalRecordException) {
            $this->assertSame("1796810400 search 7 1767000000 emails-off\n", file_get_contents($this->folder().'/searches-2026-12.txt'));
        }

        foreach (['2026-08', '2026-09', '2026-10'] as $month) {
            File::put($this->folder().'/searches-'.$month.'.txt', "1797160000 search 41 1797000000 emails-off\n");
        }
        File::put($this->folder().'/searches-2026-09.txt.bak', 'keep');

        $this->assertSame(2, (new WithdrawalRecord)->prune());
        $this->assertFileDoesNotExist($this->folder().'/searches-2026-08.txt');
        $this->assertFileDoesNotExist($this->folder().'/searches-2026-09.txt');
        $this->assertFileExists($this->folder().'/searches-2026-10.txt');
        $this->assertFileExists($this->folder().'/searches-2026-12.txt');
        $this->assertFileExists($this->folder().'/searches-2026-09.txt.bak');
    }

    public function test_append_press_writes_the_line_to_the_month_file(): void
    {
        WithdrawalRecord::appendPressSafely([[7, 1767000000]]);

        $this->assertSame("1796810400 press 7 1767000000 hidden\n", file_get_contents($this->folder().'/press-2026-12.txt'));
        $this->assertFileDoesNotExist($this->file());
        $this->assertFileDoesNotExist($this->folder().'/searches-2026-12.txt');
        $this->assertSame([], (new WithdrawalRecord)->entries());

        // A second line is added at the end; a wrong shape is refused and nothing is written.
        WithdrawalRecord::appendPressSafely([[8, 1767000001]]);
        $this->assertSame("1796810400 press 7 1767000000 hidden\n1796810400 press 8 1767000001 hidden\n", file_get_contents($this->folder().'/press-2026-12.txt'));
        foreach ([[-1, 5], [1, -5], [12345678901, 5]] as $item) {
            try {
                (new WithdrawalRecord)->appendPress([$item]);
                $this->fail('A line of the wrong shape was written.');
            } catch (WithdrawalRecordException) {
                $this->assertCount(2, file($this->folder().'/press-2026-12.txt'));
            }
        }
        WithdrawalRecord::appendPressSafely([]);
        $this->assertCount(2, file($this->folder().'/press-2026-12.txt'));
    }

    public function test_prune_deletes_old_press_files(): void
    {
        foreach (['2026-08', '2026-09', '2026-10', '2026-12'] as $month) {
            File::ensureDirectoryExists($this->folder());
            File::put($this->folder().'/press-'.$month.'.txt', "1797160000 press 41 1797000000 hidden\n");
        }
        File::put($this->folder().'/press-2026-09.txt.bak', 'keep');

        $this->assertSame(2, (new WithdrawalRecord)->prune());

        $this->assertFileDoesNotExist($this->folder().'/press-2026-08.txt');
        $this->assertFileDoesNotExist($this->folder().'/press-2026-09.txt');
        $this->assertFileExists($this->folder().'/press-2026-10.txt');
        $this->assertFileExists($this->folder().'/press-2026-12.txt');
        $this->assertFileExists($this->folder().'/press-2026-09.txt.bak');
    }

    public function test_member_lines_are_written_and_pruned_with_their_month(): void
    {
        WithdrawalRecord::appendSearchMemberSafely([[12, 1767000000]]);
        WithdrawalRecord::appendSearchSafely([[7, 1767000000]]);

        // Same file as the search lines, one line each, nothing else in them.
        $this->assertSame("1796810400 member 12 1767000000 emails-off\n1796810400 search 7 1767000000 emails-off\n", file_get_contents($this->folder().'/searches-2026-12.txt'));
        WithdrawalRecord::appendSearchMemberSafely([]);
        $this->assertCount(2, file($this->folder().'/searches-2026-12.txt'));

        foreach ([[-1, 5], [1, -5]] as $wrong) {
            try {
                (new WithdrawalRecord)->appendSearchMember([$wrong]);
                $this->fail('A line of the wrong shape was written.');
            } catch (WithdrawalRecordException) {
                $this->assertCount(2, file($this->folder().'/searches-2026-12.txt'));
            }
        }

        File::put($this->folder().'/searches-2026-08.txt', "1797160000 member 41 1797000000 emails-off\n");
        $this->assertSame(1, (new WithdrawalRecord)->prune());
        $this->assertFileDoesNotExist($this->folder().'/searches-2026-08.txt');
        $this->assertFileExists($this->folder().'/searches-2026-12.txt');
    }

    public function test_a_failing_member_line_write_is_reported_with_the_class_only(): void
    {
        Log::spy();
        config(['ern.withdrawal_folder' => '/proc/ern-no-such-folder/x']);

        WithdrawalRecord::appendSearchMemberSafely([[12, 1767000000]]);

        Log::shouldHaveReceived('warning')->once()->with('A stopped saved-search e-mail could not be recorded.', \Mockery::on(fn ($c) => array_keys($c) === ['error']));
    }

    private function searchFile(string $month = '2026-12'): string
    {
        return $this->folder().'/searches-'.$month.'.txt';
    }

    private function pressFile(string $month = '2026-12'): string
    {
        return $this->folder().'/press-'.$month.'.txt';
    }

    public function test_search_entries_read_both_shapes_in_record_order(): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->searchFile('2026-12'), "1797160000 search 7 1797000000 emails-off\n1797160100 member 3 1797000500 emails-off\n");
        File::put($this->searchFile('2026-11'), "1795000000 member 9 1794000000 emails-off\n");

        $this->assertSame([
            ['time' => 1795000000, 'kind' => 'member', 'id' => 9, 'created' => 1794000000],
            ['time' => 1797160000, 'kind' => 'search', 'id' => 7, 'created' => 1797000000],
            ['time' => 1797160100, 'kind' => 'member', 'id' => 3, 'created' => 1797000500],
        ], (new WithdrawalRecord)->searchEntries());
    }

    public function test_press_entries_are_read(): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->pressFile('2026-12'), "1797160000 press 7 1797000000 hidden\n1797160100 press 3 1797000500 hidden\n");
        File::put($this->pressFile('2026-11'), "1795000000 press 9 1794000000 hidden\n");

        $this->assertSame([
            ['time' => 1795000000, 'id' => 9, 'found' => 1794000000],
            ['time' => 1797160000, 'id' => 7, 'found' => 1797000000],
            ['time' => 1797160100, 'id' => 3, 'found' => 1797000500],
        ], (new WithdrawalRecord)->pressEntries());
    }

    /** @return array<string, array{string, string}> kind of file, the cut-off start */
    public static function cutOffNewLines(): array
    {
        $out = [];
        foreach (['1797160', '1797160100 ', '1797160100 sea', '1797160100 member 4', '1797160100 search 4 17970', '1797160100 member 4 1797000500 emails'] as $cut) {
            $out['searches: '.$cut] = ['search', $cut];
        }
        foreach (['1797160', '1797160100 pre', '1797160100 press 4', '1797160100 press 4 17970', '1797160100 press 4 1797000500 hid'] as $cut) {
            $out['press: '.$cut] = ['press', $cut];
        }
        foreach (['1797160', '1797160100 resea', '1797160100 researcher 4', '1797160100 researcher 4 17970', '1797160100 researcher 4 1797000500 obj', '1797160100 researcher 4 1797000500 sh'] as $cut) {
            $out['researchers: '.$cut] = ['researcher', $cut];
        }

        return $out;
    }

    private function newFile(string $kind): string
    {
        return match ($kind) {
            'press' => $this->pressFile(), 'researcher' => $this->folder().'/researchers-2026-12.txt', default => $this->searchFile()
        };
    }

    private function newLine(string $kind, int $id): string
    {
        return match ($kind) {
            'press' => '1797160000 press '.$id.' 1797000000 hidden', 'researcher' => '1797160000 researcher '.$id.' 1797000000 objected',
            default => '1797160000 search '.$id.' 1797000000 emails-off'
        };
    }

    private function newEntries(string $kind): array
    {
        return match ($kind) {
            'press' => (new WithdrawalRecord)->pressEntries(), 'researcher' => (new WithdrawalRecord)->researcherEntries(),
            default => (new WithdrawalRecord)->searchEntries()
        };
    }

    #[DataProvider('cutOffNewLines')]
    public function test_a_cut_off_last_line_of_the_new_files_is_skipped(string $kind, string $cut): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->newFile($kind), $this->newLine($kind, 7)."\n".$cut);

        $this->assertCount(1, $this->newEntries($kind));
    }

    #[DataProvider('cutOffNewLines')]
    public function test_a_cut_off_line_ended_by_a_later_write_is_skipped(string $kind, string $cut): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->newFile($kind), $this->newLine($kind, 7)."\n".$cut."\n".$this->newLine($kind, 8)."\n");

        $this->assertSame([7, 8], array_column($this->newEntries($kind), 'id'));
    }

    /** @return array<string, array{string, string}> */
    public static function foreignNewLines(): array
    {
        return [
            'a press line in the searches file' => ['search', '1797160000 press 7 1797000000 hidden'],
            'a search line in the press file' => ['press', '1797160000 search 7 1797000000 emails-off'],
            'a submission line in the searches file' => ['search', '1797160000 submission 7 1797000000 deleted'],
            'another word in the searches file' => ['search', '1797160000 search 7 1797000000 hidden'],
            'a name in a press line' => ['press', '1797160000 press 7 1797000000 hidden Invented Person'],
            'text in the searches file' => ['search', 'this is not a record'],
            'a press line in the researchers file' => ['researcher', '1797160000 press 7 1797000000 hidden'],
            'another word in the researchers file' => ['researcher', '1797160000 researcher 7 1797000000 deleted'],
            'a name in the researchers file' => ['researcher', '1797160000 researcher 7 1797000000 objected Alex Example'],
            'text in the press file' => ['press', 'this is not a record'],
        ];
    }

    #[DataProvider('foreignNewLines')]
    public function test_a_foreign_or_unknown_line_in_the_new_files_is_damaged(string $kind, string $line): void
    {
        File::ensureDirectoryExists($this->folder());
        File::put($this->newFile($kind), $this->newLine($kind, 6)."\n".$line."\n");

        $this->expectException(WithdrawalRecordException::class);
        $this->expectExceptionMessage('is damaged. Nothing was changed.');

        $this->newEntries($kind);
    }

    public function test_researcher_lines_are_written_and_read_in_record_order(): void
    {
        (new WithdrawalRecord)->appendResearcher([[7, 1767000000, 'objected'], [8, 1767000001, 'shown']]);
        $time = now()->getTimestamp();
        $this->assertSame($time." researcher 7 1767000000 objected\n".$time." researcher 8 1767000001 shown\n", file_get_contents($this->newFile('researcher')));
        File::put($this->folder().'/researchers-2026-11.txt', "1795000000 researcher 9 1794000000 shown\n");
        $this->assertSame([
            ['time' => 1795000000, 'id' => 9, 'created' => 1794000000, 'word' => 'shown'],
            ['time' => $time, 'id' => 7, 'created' => 1767000000, 'word' => 'objected'],
            ['time' => $time, 'id' => 8, 'created' => 1767000001, 'word' => 'shown'],
        ], (new WithdrawalRecord)->researcherEntries());
        $this->assertSame([], (new WithdrawalRecord)->pressEntries());
    }

    public function test_a_researcher_line_of_the_wrong_shape_is_refused_and_nothing_is_written(): void
    {
        foreach ([[7, 1767000000, 'deleted'], [7, 1767000000, "objected\nAlex"], [-7, 1767000000, 'shown']] as $item) {
            try {
                (new WithdrawalRecord)->appendResearcher([$item]);
                $this->fail('The line must be refused.');
            } catch (WithdrawalRecordException $e) {
                $this->assertSame('The record of objections to the atlas could not be written.', $e->getMessage());
            }
        }
        $this->assertFileDoesNotExist($this->newFile('researcher'));
    }

    public function test_prune_deletes_old_researcher_files(): void
    {
        File::ensureDirectoryExists($this->folder());
        foreach (['2026-08', '2026-12'] as $month) {
            File::put($this->folder().'/researchers-'.$month.'.txt', $this->newLine('researcher', 1)."\n");
        }
        (new WithdrawalRecord)->prune();
        $this->assertFileDoesNotExist($this->folder().'/researchers-2026-08.txt');
        $this->assertFileExists($this->folder().'/researchers-2026-12.txt');
    }

    public function test_missing_folder_and_empty_files_give_no_entries(): void
    {
        $this->assertSame([], (new WithdrawalRecord)->searchEntries());
        $this->assertSame([], (new WithdrawalRecord)->pressEntries());

        File::ensureDirectoryExists($this->folder());
        File::put($this->searchFile(), '');
        File::put($this->pressFile(), '');

        $this->assertSame([], (new WithdrawalRecord)->searchEntries());
        $this->assertSame([], (new WithdrawalRecord)->pressEntries());
    }
}
