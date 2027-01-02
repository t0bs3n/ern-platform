<?php

namespace App\Backup;

use App\Console\Commands\BackupDatabase;
use App\Models\SystemValue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The encrypted copy of a backup (R1-34, SEC-05). After the nightly backup, the dump and the two lists that live outside
 * the database (ended memberships, withdrawn permissions) are put into one zip, sealed to the public key in
 * ERN_BACKUP_PUBLIC_KEY (App\Backup\SealedCopy) and kept beside the backups as ern-backup-<stamp>.sealed. The server can
 * never open it again. The weekly transfer is App\Console\Commands\SendBackupCopy.
 *
 * Nothing here ever fails the plain backup, and nothing secret is ever written out: problems are fixed words, the
 * sentences for them are below.
 */
class BackupCopy
{
    /** A sealed copy: the time in the name is the time of the plain backup it was made from (UTC). */
    public const NAME = '/^ern-backup-(\d{4}-\d{2}-\d{2}-\d{6})\.sealed\z/';

    /** Leftovers of a run that was killed: the unsealed zip (also the zip extension's temporary name with 6 random characters) and the half-written sealed file. */
    private const LEFTOVER = '/^ern-backup-(\d{4}-\d{2}-\d{2}-\d{6})\.(zip(\.[A-Za-z0-9]{6})?|sealed\.part)\z/';

    /** The newest local copy must be younger than this to be sent, so a stale one never hides a broken nightly seal. */
    public const FRESH_HOURS = 48;

    /** Other local copies are deleted after this many days. The plain backups are the local restore source. */
    public const KEEP_LOCAL_DAYS = 2;

    /** Copies at the storage are deleted after this many days, like the backups. */
    public const KEEP_REMOTE_DAYS = 30;

    /** The System page and Attention warn when nothing reached the storage for more than this. */
    public const WARN_AFTER_DAYS = 8;

    /** @var array<string, string> */
    public const SEAL_PROBLEMS = [
        'no-sodium' => "The server's PHP has no sodium encryption.",
        'key' => 'ERN_BACKUP_PUBLIC_KEY is not a backup public key. No encrypted copy was written.',
        'private-key' => 'ERN_BACKUP_PUBLIC_KEY holds a private key. Remove it from the server now and make a new key pair.',
        'write' => 'The encrypted copy could not be written.',
    ];

    /** @var array<string, string> */
    public const SEND_PROBLEMS = [
        'not-set-up' => 'The off-site storage is only partly set up in .env.',
        'url' => 'ERN_BACKUP_DAV_URL must be an https address without a name or password in it.',
        'no-copy' => 'There is no encrypted copy from the last two days.',
        'sign-in' => 'The storage refused the sign-in. Check the user and the app password.',
        'folder' => 'The storage did not find the folder.',
        'full' => 'The storage is full.',
        'network' => 'The storage could not be reached.',
        'incomplete' => 'The copy did not arrive complete.',
        'answer' => 'The storage answered with an error.',
    ];

    public static function publicKeySetting(): string
    {
        return trim((string) config('ern.backup_copy.public_key'));
    }

    /** True when any of the four settings has a value. */
    public static function anySetting(): bool
    {
        foreach (['public_key', 'dav_url', 'dav_user', 'dav_password'] as $key) {
            if (trim((string) config('ern.backup_copy.'.$key)) !== '') {
                return true;
            }
        }

        return false;
    }

    /** Live must have the copy; elsewhere only when somebody set something up. */
    public static function expected(): bool
    {
        return app()->environment('production') || self::anySetting();
    }

    /**
     * Seals the backup $plainName (db-<stamp>.sql.gz) with the lists. Never throws: a problem is recorded as a fixed word.
     */
    public static function makeQuietly(string $plainName): void
    {
        try {
            (new self)->make($plainName);
        } catch (\Throwable $e) {
            Log::warning('The encrypted backup copy could not be made.', ['error' => $e::class]);
            self::recordSealProblem('write');
        }
    }

    private function make(string $plainName): void
    {
        $this->removeOpenZips();
        $setting = self::publicKeySetting();
        if ($setting === '') {
            // Not set up: no copy, and the plain backup works as before.
            SystemValue::forget(SystemValue::BACKUP_COPY_SEAL_PROBLEM, SystemValue::BACKUP_COPY_SEAL_PROBLEM_AT);

            return;
        }
        if (! SealedCopy::available()) {
            self::recordSealProblem('no-sodium');

            return;
        }
        try {
            $publicKey = SealedCopy::publicKey($setting);
        } catch (SealedCopyException) {
            self::recordSealProblem(str_starts_with($setting, 'ern-backup-private') ? 'private-key' : 'key');

            return;
        }
        if (! preg_match(BackupDatabase::FILE_PATTERN, $plainName, $m)) {
            throw new \RuntimeException('Not a backup file name.');
        }
        $stamp = $m[1];

        $disk = Storage::disk('backups');
        $zipPath = $disk->path('ern-backup-'.$stamp.'.zip');
        $sealedPath = $disk->path('ern-backup-'.$stamp.'.sealed');
        $umask = umask(0077);
        try {
            $this->makeZip($zipPath, $disk->path($plainName), $stamp);
            SealedCopy::seal($zipPath, $sealedPath, $publicKey);
            // Only the owner may read it from its first byte on.
            @chmod($sealedPath, 0600);
        } finally {
            // The plain zip holds personal data: it never stays, success or failure.
            if (is_file($zipPath)) {
                unlink($zipPath);
            }
            umask($umask);
            sodium_memzero($publicKey);
        }

        SystemValue::forget(SystemValue::BACKUP_COPY_SEAL_PROBLEM, SystemValue::BACKUP_COPY_SEAL_PROBLEM_AT);
        $this->tidy();
    }

    /**
     * The dump (stored, it is compressed already) and the lists. The dump was made first and the lists only grow, so
     * they always cover it.
     */
    private function makeZip(string $zipPath, string $dumpPath, string $stamp): void
    {
        $zip = new \ZipArchive;
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The zip could not be opened.');
        }
        $name = 'db-'.$stamp.'.sql.gz';
        $zip->addFile($dumpPath, $name);
        $zip->setCompressionName($name, \ZipArchive::CM_STORE);

        $lists = [];
        $ended = (string) config('ern.erasure_list');
        if ($ended !== '' && is_file($ended)) {
            $lists['erasures/ended-memberships.txt'] = $ended;
        }
        $folder = (string) config('ern.withdrawal_folder');
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $file) {
            if (preg_match('/^(withdrawals|abstracts|submissions|searches|press|researchers)-\d{4}-\d{2}\.txt$/', $file) && is_file($folder.'/'.$file)) {
                $lists['erasures/'.$file] = $folder.'/'.$file;
            }
        }
        foreach ($lists as $entry => $path) {
            $zip->addFromString($entry, $this->readLocked($path));
        }
        if (! $zip->close()) {
            throw new \RuntimeException('The zip could not be finished.');
        }

        // Read it back once: only a complete zip is sealed.
        $check = new \ZipArchive;
        if ($check->open($zipPath, \ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('The zip is damaged.');
        }
        $check->close();
    }

    /** A list as one consistent read: a writer holds the exclusive lock while it appends. */
    private function readLocked(string $path): string
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('A list could not be read.');
        }
        try {
            if (! flock($handle, LOCK_SH)) {
                throw new \RuntimeException('A list could not be locked.');
            }
            $content = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
        if ($content === false) {
            throw new \RuntimeException('A list could not be read.');
        }

        return $content;
    }

    /** A run that was killed while sealing leaves the zip, which anybody with the file could read. It goes in every case, also without a key (R1-86). */
    private function removeOpenZips(): void
    {
        $disk = Storage::disk('backups');
        foreach ($disk->files() as $file) {
            // Not one that another run is making right now. The zip extension adds an ending of its own while it writes.
            if (preg_match('/^ern-backup-(\d{4}-\d{2}-\d{2}-\d{6})\.zip(?:\..+)?\z/', $file, $m) === 1 && self::time($m[1])?->lessThan(now()->utc()->subHour())) {
                $disk->delete($file);
            }
        }
    }

    /** Old local copies and leftovers go. The newest copy always stays. */
    private function tidy(): void
    {
        $disk = Storage::disk('backups');
        $newest = self::newest();
        $copyLimit = now()->utc()->subDays(self::KEEP_LOCAL_DAYS);
        $leftoverLimit = now()->utc()->subDay();
        try {
            foreach ($disk->files() as $file) {
                if (preg_match(self::NAME, $file, $m) && $file !== $newest?->name && self::time($m[1])?->lessThan($copyLimit)) {
                    $disk->delete($file);
                } elseif (preg_match(self::LEFTOVER, $file, $m) && self::time($m[1])?->lessThan($leftoverLimit)) {
                    $disk->delete($file);
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Old encrypted backup copies could not be cleaned up.', ['error' => $e::class]);
        }
    }

    /**
     * The newest local copy.
     *
     * @return ?object{name: string, at: CarbonImmutable}
     */
    public static function newest(): ?object
    {
        $newest = null;
        foreach (Storage::disk('backups')->files() as $file) {
            if (preg_match(self::NAME, $file, $m) && ($time = self::time($m[1])) !== null && ($newest === null || $time->greaterThan($newest->at))) {
                $newest = (object) ['name' => $file, 'at' => $time];
            }
        }

        return $newest;
    }

    /** The time in a file name, or null when it is not a real time. */
    public static function time(string $stamp): ?CarbonImmutable
    {
        $time = CarbonImmutable::createFromFormat('Y-m-d-His', $stamp, 'UTC');

        return $time !== false && $time->format('Y-m-d-His') === $stamp ? $time : null;
    }

    public static function recordSealProblem(string $word): void
    {
        try {
            SystemValue::put(SystemValue::BACKUP_COPY_SEAL_PROBLEM, $word);
            SystemValue::put(SystemValue::BACKUP_COPY_SEAL_PROBLEM_AT, now()->utc()->toIso8601String());
        } catch (\Throwable $e) {
            Log::warning('The encrypted backup copy problem could not be recorded.', ['error' => $e::class]);
        }
    }

    public static function recordSendProblem(string $word): void
    {
        SystemValue::put(SystemValue::BACKUP_COPY_SEND_PROBLEM, $word);
        SystemValue::put(SystemValue::BACKUP_COPY_SEND_PROBLEM_AT, now()->utc()->toIso8601String());
    }

    /** The fixed sentence for a stored problem word, such as `sign-in` or `answer-502`. Unknown words give no sentence. */
    public static function sentence(string $word, bool $sending): string
    {
        $code = null;
        if (preg_match('/^answer-(\d{3})$/', $word, $m)) {
            [$word, $code] = ['answer', $m[1]];
        }
        $sentence = ($sending ? self::SEND_PROBLEMS : self::SEAL_PROBLEMS)[$word] ?? '';

        return $code === null ? $sentence : rtrim($sentence, '.').' (code '.$code.').';
    }

    /** The sentence for the warning when no copy has reached the storage in time, or null when none is due. */
    public static function overdueSentence(): ?string
    {
        if (! self::expected()) {
            return null;
        }
        $sent = SystemValue::time(SystemValue::BACKUP_COPY_SENT_AT);
        if ($sent === null) {
            return 'No encrypted backup copy has reached the off-site storage yet';
        }

        // Exactly 8 days is still fine.
        return $sent->lessThan(now()->subDays(self::WARN_AFTER_DAYS))
            ? 'No encrypted backup copy has reached the off-site storage for more than '.self::WARN_AFTER_DAYS.' days'
            : null;
    }

    /**
     * Everything the System page shows about the copy. No address, user or password.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $setting = self::publicKeySetting();
        $fingerprint = null;
        if ($setting !== '' && SealedCopy::available()) {
            try {
                $fingerprint = SealedCopy::fingerprint(SealedCopy::publicKey($setting));
            } catch (SealedCopyException) {
            }
        }
        $word = fn (string $key) => (string) SystemValue::query()->find($key)?->value;
        $sealProblem = $word(SystemValue::BACKUP_COPY_SEAL_PROBLEM);
        $sendProblem = $word(SystemValue::BACKUP_COPY_SEND_PROBLEM);

        return [
            'keySet' => $setting !== '',
            'storageSet' => self::anySetting() && trim((string) config('ern.backup_copy.dav_url')) !== '',
            'fingerprint' => $fingerprint,
            'sealedAt' => self::newest()?->at,
            'sentAt' => SystemValue::time(SystemValue::BACKUP_COPY_SENT_AT),
            'sealProblem' => $sealProblem === '' ? null : self::sentence($sealProblem, false),
            'sealProblemAt' => SystemValue::time(SystemValue::BACKUP_COPY_SEAL_PROBLEM_AT),
            'sendProblem' => $sendProblem === '' ? null : self::sentence($sendProblem, true),
            'sendProblemAt' => SystemValue::time(SystemValue::BACKUP_COPY_SEND_PROBLEM_AT),
            'cleanupProblemAt' => SystemValue::time(SystemValue::BACKUP_COPY_CLEANUP_PROBLEM_AT),
            'overdue' => self::overdueSentence(),
        ];
    }
}
