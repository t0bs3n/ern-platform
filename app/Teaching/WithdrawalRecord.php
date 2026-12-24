<?php

namespace App\Teaching;

use App\Console\Commands\BackupDatabase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The record of withdrawn permissions (R3-32). It lives in files outside the database, so a restore cannot remove it.
 * One file per UTC month, `withdrawals-YYYY-MM.txt`, one line per row and per permission taken away:
 *   <unix seconds> <unit|proposal> <id> <created_at of the row, unix seconds> <rec|share|adapt> <speaker|team>
 * The creation time guards against a database that started fresh (ids reused). Nothing else is in a line: no name,
 * address, title, text, token, file path or member id. With the database an id still points to a speaker, so the lines
 * count as pseudonymous data and are deleted with their month file (see prune()). Lines are only ever added, after the
 * withdrawal was committed, and never cut short.
 *
 * R4-37: the same folder also holds `abstracts-YYYY-MM.txt`, one line per take-down on an abstract of the conference:
 *   <unix seconds> abstract <id> <created_at of the row, unix seconds> <word>
 * with the word withdrawn, agreed, hidden, shown or deleted. They are their own files so that an older reader, which only
 * knows `withdrawals-*`, never meets a line it does not know. Same rules: no name, title or member id, append only.
 *
 * R5-13: `submissions-YYYY-MM.txt`, one line per submission an admin deleted on request:
 *   <unix seconds> submission <id> <created_at of the row, unix seconds> deleted
 * No name, title, address, reference or member id. This class writes them, reads them with submissionEntries() (R5-19, which applies
 * them after a restore) and prunes them with their month. R5-39 writes the same line for a draft that its author deleted. Never
 * written for the daily rule.
 *
 * R6-06: `searches-YYYY-MM.txt`, one line per saved search whose e-mails a member switched off (or removed while they were on):
 *   <unix seconds> search <id> <created_at of the row, unix seconds> emails-off
 * No search word, name, address or member id. This class writes them, reads them with searchEntries() (R6-10, which applies them after a restore) and prunes them (and R6-07 adds the
 * `member` line of the stop link to the same file).
 *
 * R6-07: the stop link (one click from the saved-search e-mail) writes to the same file one line per member whose e-mails it switched off:
 *   <unix seconds> member <user id> <created_at of the account, unix seconds> emails-off
 * Nothing else: no search, name or address. Pruned with the month; searchEntries() reads both shapes.
 *
 * R6-04: `press-YYYY-MM.txt`, one line per shown press headline an editor took down:
 *   <unix seconds> press <id> <found_at of the row, unix seconds> hidden
 * No title, link, source, name or editor id. This class writes them, reads them with pressEntries() and prunes them; R6-10 takes the headline
 * down again after a restore. Never written for "Leave out" (a headline nobody could see) or for the daily deletion.
 *
 * R9-14: `researchers-YYYY-MM.txt`, one line per decision about a person of the atlas:
 *   <unix seconds> researcher <id> <created_at of the row, unix seconds> <objected|shown>
 * No name, ORCID, id of the literature database or user id. This class writes them, reads them with researcherEntries() and
 * prunes them; App\Atlas\ReapplyObjections takes the people out again after a restore.
 */
class WithdrawalRecord
{
    /** The backups are kept 30 days. 15 more days cover the safety copies and the weekly off-site copy (R1-34). */
    public const KEEP_DAYS = BackupDatabase::KEEP_DAYS + 15;

    public const PERMISSIONS = ['rec', 'share', 'adapt'];

    /** The word in a line for each permission column of the unit. */
    public const WORDS = [
        'permission_recording' => 'rec',
        'permission_slides_share' => 'share',
        'permission_slides_adapt' => 'adapt',
    ];

    /** The words of an abstract line (R4-37). */
    public const ABSTRACT_WORDS = ['withdrawn', 'agreed', 'hidden', 'shown', 'deleted'];

    private const FILE = '/^withdrawals-(\d{4})-(\d{2})\.txt$/';

    private const RECORD = '/^(\d{1,12}) (unit|proposal) (\d{1,10}) (\d{1,12}) (rec|share|adapt) (speaker|team)$/';

    private const ABSTRACT_FILE = '/^abstracts-(\d{4})-(\d{2})\.txt$/';

    private const ABSTRACT_RECORD = '/^(\d{1,12}) abstract (\d{1,10}) (\d{1,12}) (withdrawn|agreed|hidden|shown|deleted)$/';

    private const SUBMISSION_FILE = '/^submissions-(\d{4})-(\d{2})\.txt$/';

    private const SUBMISSION_RECORD = '/^(\d{1,12}) submission (\d{1,10}) (\d{1,12}) deleted$/';

    private const SEARCH_FILE = '/^searches-(\d{4})-(\d{2})\.txt$/';

    private const SEARCH_RECORD = '/^(\d{1,12}) search (\d{1,10}) (\d{1,12}) emails-off$/';

    /** The searches file holds both shapes (R6-10 reads it as one). */
    private const SEARCH_READ = '/^(\d{1,12}) (search|member) (\d{1,10}) (\d{1,12}) emails-off$/';

    private const SEARCH_MEMBER_RECORD = '/^(\d{1,12}) member (\d{1,10}) (\d{1,12}) emails-off$/';

    private const PRESS_FILE = '/^press-(\d{4})-(\d{2})\.txt$/';

    private const PRESS_RECORD = '/^(\d{1,12}) press (\d{1,10}) (\d{1,12}) hidden$/';

    /** The words of a line about a person of the atlas (R9-14). */
    public const RESEARCHER_WORDS = ['objected', 'shown'];

    private const RESEARCHER_FILE = '/^researchers-(\d{4})-(\d{2})\.txt$/';

    private const RESEARCHER_RECORD = '/^(\d{1,12}) researcher (\d{1,10}) (\d{1,12}) (objected|shown)$/';

    public function folder(): string
    {
        return (string) config('ern.withdrawal_folder');
    }

    /**
     * Adds the lines after a committed withdrawal. A failure never blocks the withdrawal: it is reported with the
     * exception class only, and the caller goes on.
     *
     * @param  list<array{0: string, 1: int, 2: int, 3: string, 4: string}>  $items  kind, id, created_at (unix seconds), permission, by
     */
    public static function appendSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->append($items);
        } catch (\Throwable $e) {
            Log::warning('A withdrawn permission could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: string, 1: int, 2: int, 3: string, 4: string}>  $items
     *
     * @throws WithdrawalRecordException
     */
    public function append(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of withdrawn permissions could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$kind, $id, $created, $permission, $by]) {
            $line = $time->getTimestamp().' '.$kind.' '.$id.' '.$created.' '.$permission.' '.$by;
            if (preg_match(self::RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('withdrawals-', $time, $lines, $failed);
    }

    /**
     * Adds the lines of abstract take-downs after the change was committed (R4-37). A failure never blocks the
     * action: it is reported with the exception class only, and the caller goes on.
     *
     * @param  list<array{0: int, 1: int, 2: string}>  $items  id, created_at (unix seconds), word
     */
    public static function appendAbstractSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->appendAbstract($items);
        } catch (\Throwable $e) {
            Log::warning('A withdrawn permission could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}>  $items  id, created_at (unix seconds), word
     *
     * @throws WithdrawalRecordException
     */
    public function appendAbstract(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of withdrawn permissions could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$id, $created, $word]) {
            $line = $time->getTimestamp().' abstract '.$id.' '.$created.' '.$word;
            if (preg_match(self::ABSTRACT_RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('abstracts-', $time, $lines, $failed);
    }

    /**
     * Adds the lines of submissions an admin deleted, after the commit (R5-13). A failure never blocks the delete: it is
     * reported with the exception class only, and the caller goes on.
     *
     * @param  list<array{0: int, 1: int}>  $items  id, created_at (unix seconds)
     */
    public static function appendSubmissionSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->appendSubmission($items);
        } catch (\Throwable $e) {
            Log::warning('A deleted submission could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: int, 1: int}>  $items  id, created_at (unix seconds)
     *
     * @throws WithdrawalRecordException
     */
    public function appendSubmission(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of deleted submissions could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$id, $created]) {
            $line = $time->getTimestamp().' submission '.$id.' '.$created.' deleted';
            if (preg_match(self::SUBMISSION_RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('submissions-', $time, $lines, $failed);
    }

    /**
     * Adds the lines of saved searches whose e-mails were switched off, after the commit (R6-06). A failure never blocks the change: it
     * is reported with the exception class only, and the caller goes on.
     *
     * @param  list<array{0: int, 1: int}>  $items  id, created_at (unix seconds)
     */
    public static function appendSearchSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->appendSearch($items);
        } catch (\Throwable $e) {
            Log::warning('A stopped saved-search e-mail could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: int, 1: int}>  $items  id, created_at (unix seconds)
     *
     * @throws WithdrawalRecordException
     */
    public function appendSearch(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of stopped saved-search e-mails could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$id, $created]) {
            $line = $time->getTimestamp().' search '.$id.' '.$created.' emails-off';
            if (preg_match(self::SEARCH_RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('searches-', $time, $lines, $failed);
    }

    /**
     * Adds the line of a member whose saved-search e-mails the stop link switched off, after the commit (R6-07). A failure never blocks the
     * stop: it is reported with the exception class only, and the caller goes on.
     *
     * @param  list<array{0: int, 1: int}>  $items  user id, created_at of the account (unix seconds)
     */
    public static function appendSearchMemberSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->appendSearchMember($items);
        } catch (\Throwable $e) {
            Log::warning('A stopped saved-search e-mail could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: int, 1: int}>  $items  user id, created_at of the account (unix seconds)
     *
     * @throws WithdrawalRecordException
     */
    public function appendSearchMember(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of stopped saved-search e-mails could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$id, $created]) {
            $line = $time->getTimestamp().' member '.$id.' '.$created.' emails-off';
            if (preg_match(self::SEARCH_MEMBER_RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('searches-', $time, $lines, $failed);
    }

    /**
     * Adds the lines of press headlines an editor took down, after the commit (R6-04). A failure never blocks the take-down: it is
     * reported with the exception class only, and the caller goes on.
     *
     * @param  list<array{0: int, 1: int}>  $items  id, found_at (unix seconds)
     */
    public static function appendPressSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->appendPress($items);
        } catch (\Throwable $e) {
            Log::warning('A taken-down press headline could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: int, 1: int}>  $items  id, found_at (unix seconds)
     *
     * @throws WithdrawalRecordException
     */
    public function appendPress(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of taken-down press headlines could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$id, $found]) {
            $line = $time->getTimestamp().' press '.$id.' '.$found.' hidden';
            if (preg_match(self::PRESS_RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('press-', $time, $lines, $failed);
    }

    /**
     * Adds the line of a decision about a person of the atlas, after the commit (R9-14). A failure never blocks the objection, the
     * person would stay named: it is reported with the exception class only, and the caller goes on.
     *
     * @param  list<array{0: int, 1: int, 2: string}>  $items  id, created_at (unix seconds), word
     */
    public static function appendResearcherSafely(array $items): void
    {
        if ($items === []) {
            return;
        }
        try {
            (new self)->appendResearcher($items);
        } catch (\Throwable $e) {
            Log::warning('An objection to the atlas could not be recorded.', ['error' => $e::class]);
        }
    }

    /**
     * @param  list<array{0: int, 1: int, 2: string}>  $items  id, created_at (unix seconds), word
     *
     * @throws WithdrawalRecordException
     */
    public function appendResearcher(array $items): void
    {
        $failed = new WithdrawalRecordException('The record of objections to the atlas could not be written.');
        $time = CarbonImmutable::now('UTC');
        $lines = [];
        foreach ($items as [$id, $created, $word]) {
            $line = $time->getTimestamp().' researcher '.$id.' '.$created.' '.$word;
            if (preg_match(self::RESEARCHER_RECORD, $line) !== 1) {
                throw $failed;
            }
            $lines[] = $line;
        }
        $this->write('researchers-', $time, $lines, $failed);
    }

    /**
     * One write under a lock: only ever added at the end, never a mode that truncates.
     *
     * @param  list<string>  $lines
     */
    private function write(string $prefix, CarbonImmutable $time, array $lines, WithdrawalRecordException $failed): void
    {
        $out = implode("\n", $lines)."\n";
        $path = $this->folder().'/'.$prefix.$time->format('Y-m').'.txt';

        $old = umask(0077);
        try {
            $dir = $this->folder();
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw $failed;
            }
            // 'a+': reads, and every write goes to the end. Never a mode that truncates.
            $handle = @fopen($path, 'a+');
            if ($handle === false) {
                throw $failed;
            }
            try {
                if (! flock($handle, LOCK_EX)) {
                    throw $failed;
                }
                $size = fstat($handle)['size'] ?? null;
                if ($size === null) {
                    throw $failed;
                }
                if ($size > 0) {
                    // A write that failed part-way leaves a line without its line break: end it first.
                    fseek($handle, -1, SEEK_END);
                    $out = (fread($handle, 1) === "\n" ? '' : "\n").$out;
                }
                $written = fwrite($handle, $out);
                if ($written !== strlen($out) || ! fflush($handle)) {
                    throw $failed;
                }
                flock($handle, LOCK_UN);
            } finally {
                fclose($handle);
            }
        } finally {
            umask($old);
        }
    }

    /**
     * @return list<string> the full paths of the month files, oldest first
     *
     * @throws WithdrawalRecordException
     */
    private function files(string $pattern = self::FILE): array
    {
        $dir = $this->folder();
        if (! is_dir($dir)) {
            return [];
        }
        $files = [];
        // @: an unreadable folder must not raise an error whose text holds the server path.
        $names = @scandir($dir);
        if ($names === false) {
            throw $this->unreadable();
        }
        foreach ($names as $name) {
            if (preg_match($pattern, $name) === 1 && is_file($dir.'/'.$name)) {
                $files[] = $dir.'/'.$name;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * All lines of all month files. A missing folder or an empty file means none.
     *
     * @return list<array{time: int, kind: string, id: int, created: int, permission: string, by: string}>
     *
     * @throws WithdrawalRecordException
     */
    public function entries(): array
    {
        $entries = [];
        foreach ($this->lines(self::FILE, self::RECORD, 'withdrawal') as $m) {
            $entries[] = ['time' => (int) $m[1], 'kind' => $m[2], 'id' => (int) $m[3], 'created' => (int) $m[4], 'permission' => $m[5], 'by' => $m[6]];
        }

        return $entries;
    }

    /**
     * All lines of the abstract files (R4-37), in record order: month files oldest first, lines in file order.
     *
     * @return list<array{time: int, id: int, created: int, word: string}>
     *
     * @throws WithdrawalRecordException
     */
    public function abstractEntries(): array
    {
        $entries = [];
        foreach ($this->lines(self::ABSTRACT_FILE, self::ABSTRACT_RECORD, 'abstract') as $m) {
            $entries[] = ['time' => (int) $m[1], 'id' => (int) $m[2], 'created' => (int) $m[3], 'word' => $m[4]];
        }

        return $entries;
    }

    /**
     * All lines of the submission files (R5-19), in record order: month files oldest first, lines in file order. A draft that its
     * author deleted (R5-39) has the same line as a submission an admin deleted (R5-13).
     *
     * @return list<array{time: int, id: int, created: int}>
     *
     * @throws WithdrawalRecordException
     */
    public function submissionEntries(): array
    {
        $entries = [];
        foreach ($this->lines(self::SUBMISSION_FILE, self::SUBMISSION_RECORD, 'submission') as $m) {
            $entries[] = ['time' => (int) $m[1], 'id' => (int) $m[2], 'created' => (int) $m[3]];
        }

        return $entries;
    }

    /**
     * All lines of the saved-search files (R6-10), in record order: month files oldest first, lines in file order. One file holds the
     * `search` line (one search) and the `member` line (the stop link, every search of the member).
     *
     * @return list<array{time: int, kind: 'search'|'member', id: int, created: int}>
     *
     * @throws WithdrawalRecordException
     */
    public function searchEntries(): array
    {
        $entries = [];
        foreach ($this->lines(self::SEARCH_FILE, self::SEARCH_READ, 'search') as $m) {
            $entries[] = ['time' => (int) $m[1], 'kind' => $m[2] === 'member' ? 'member' : 'search', 'id' => (int) $m[3], 'created' => (int) $m[4]];
        }

        return $entries;
    }

    /**
     * All lines of the press files (R6-10), in record order. `created` is the `found_at` of the headline.
     *
     * @return list<array{time: int, id: int, found: int}>
     *
     * @throws WithdrawalRecordException
     */
    public function pressEntries(): array
    {
        $entries = [];
        foreach ($this->lines(self::PRESS_FILE, self::PRESS_RECORD, 'press') as $m) {
            $entries[] = ['time' => (int) $m[1], 'id' => (int) $m[2], 'found' => (int) $m[3]];
        }

        return $entries;
    }

    /**
     * All lines about people of the atlas (R9-14), in record order.
     *
     * @return list<array{time: int, id: int, created: int, word: string}>
     *
     * @throws WithdrawalRecordException
     */
    public function researcherEntries(): array
    {
        $entries = [];
        foreach ($this->lines(self::RESEARCHER_FILE, self::RESEARCHER_RECORD, 'researcher') as $m) {
            $entries[] = ['time' => (int) $m[1], 'id' => (int) $m[2], 'created' => (int) $m[3], 'word' => $m[4]];
        }

        return $entries;
    }

    /**
     * @param  'withdrawal'|'abstract'|'submission'|'search'|'press'|'researcher'  $shape
     * @return list<list<string>> the regex matches of every line
     *
     * @throws WithdrawalRecordException
     */
    private function lines(string $filePattern, string $record, string $shape): array
    {
        $out = [];
        foreach ($this->files($filePattern) as $path) {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw $this->unreadable();
            }
            if ($content === '') {
                continue;
            }
            $lines = explode("\n", $content);
            // A last line without a line break was cut off by a failed write. It is skipped (it never said all it
            // meant to say). The next write ends it with a line break.
            $last = array_pop($lines);
            if ($last !== '') {
                if (preg_match($record, $last) === 1) {
                    $lines[] = $last;
                } elseif (! $this->isCutOff($last, $shape)) {
                    throw $this->damaged();
                }
            }
            foreach ($lines as $line) {
                if (preg_match($record, $line, $m) !== 1) {
                    // A cut-off line that a later write ended with a line break.
                    if ($this->isCutOff($line, $shape)) {
                        continue;
                    }
                    throw $this->damaged();
                }
                $out[] = $m;
            }
        }

        return $out;
    }

    /** Whether the line is the beginning of a record, as a write that failed part-way leaves it. */
    private function isCutOff(string $line, string $shape = 'withdrawal'): bool
    {
        if ($shape === 'abstract') {
            $whole = ['/^\d{1,12}$/', ['abstract'], '/^\d{1,10}$/', '/^\d{1,12}$/', self::ABSTRACT_WORDS];
            $start = ['/^\d{0,12}$/', ['abstract'], '/^\d{0,10}$/', '/^\d{0,12}$/', self::ABSTRACT_WORDS];
        } elseif ($shape === 'search') {
            $whole = ['/^\d{1,12}$/', ['search', 'member'], '/^\d{1,10}$/', '/^\d{1,12}$/', ['emails-off']];
            $start = ['/^\d{0,12}$/', ['search', 'member'], '/^\d{0,10}$/', '/^\d{0,12}$/', ['emails-off']];
        } elseif ($shape === 'press') {
            $whole = ['/^\d{1,12}$/', ['press'], '/^\d{1,10}$/', '/^\d{1,12}$/', ['hidden']];
            $start = ['/^\d{0,12}$/', ['press'], '/^\d{0,10}$/', '/^\d{0,12}$/', ['hidden']];
        } elseif ($shape === 'researcher') {
            $whole = ['/^\d{1,12}$/', ['researcher'], '/^\d{1,10}$/', '/^\d{1,12}$/', self::RESEARCHER_WORDS];
            $start = ['/^\d{0,12}$/', ['researcher'], '/^\d{0,10}$/', '/^\d{0,12}$/', self::RESEARCHER_WORDS];
        } elseif ($shape === 'submission') {
            $whole = ['/^\d{1,12}$/', ['submission'], '/^\d{1,10}$/', '/^\d{1,12}$/', ['deleted']];
            $start = ['/^\d{0,12}$/', ['submission'], '/^\d{0,10}$/', '/^\d{0,12}$/', ['deleted']];
        } else {
            $whole = ['/^\d{1,12}$/', ['unit', 'proposal'], '/^\d{1,10}$/', '/^\d{1,12}$/', self::PERMISSIONS, ['speaker', 'team']];
            $start = ['/^\d{0,12}$/', ['unit', 'proposal'], '/^\d{0,10}$/', '/^\d{0,12}$/', self::PERMISSIONS, ['speaker', 'team']];
        }
        $parts = explode(' ', $line);
        if (count($parts) > count($whole)) {
            return false;
        }
        foreach ($parts as $i => $part) {
            $isLast = $i === count($parts) - 1;
            $shape = $isLast ? $start[$i] : $whole[$i];
            if (is_string($shape)) {
                if (preg_match($shape, $part) !== 1) {
                    return false;
                }
            } elseif ($isLast) {
                if (! collect($shape)->contains(fn (string $word) => str_starts_with($word, $part))) {
                    return false;
                }
            } elseif (! in_array($part, $shape, true)) {
                return false;
            }
        }

        return true;
    }

    private function unreadable(): WithdrawalRecordException
    {
        return new WithdrawalRecordException('The list of withdrawn permissions could not be read. Nothing was changed. Tell the person who maintains the platform.');
    }

    private function damaged(): WithdrawalRecordException
    {
        return new WithdrawalRecordException('The list of withdrawn permissions is damaged. Nothing was changed. Tell the person who maintains the platform.');
    }

    /**
     * Deletes the month files whose month ended more than KEEP_DAYS ago, and nothing else in the folder. A whole file
     * goes at once: nothing is ever rewritten.
     *
     * @return int the number of files deleted
     */
    public function prune(): int
    {
        $limit = CarbonImmutable::now('UTC')->subDays(self::KEEP_DAYS);
        $deleted = 0;
        foreach ([self::FILE, self::ABSTRACT_FILE, self::SUBMISSION_FILE, self::SEARCH_FILE, self::PRESS_FILE, self::RESEARCHER_FILE] as $pattern) {
            foreach ($this->files($pattern) as $path) {
                if (preg_match($pattern, basename($path), $m) !== 1) {
                    continue;
                }
                $monthEnd = CarbonImmutable::create((int) $m[1], (int) $m[2], 1, 0, 0, 0, 'UTC')->addMonth();
                if ($monthEnd->lessThan($limit) && @unlink($path)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }
}
