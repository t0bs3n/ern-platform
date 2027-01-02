<?php

namespace App\Console\Commands;

use App\Atlas\BuildStatus;
use App\Backup\UnfinishedRestore;
use App\Enums\Role;
use App\ExampleData\ExampleData;
use App\Models\Page;
use App\Models\SystemValue;
use App\Models\User;
use App\Support\OwnAddresses;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\NullHandler;
use Throwable;

/**
 * Says whether the platform may go live. The live upload (scripts/server.sh) runs it before anything
 * on the site changes and stops if it fails. It lists every point that is not ready, each in one fixed
 * sentence that names the setting. It never prints a value: no sentence is built from a setting.
 * One of the points is that every admin has confirmed two-factor sign-in (R1-29), except on the very first upload.
 * While a restore has not finished (R1-62), the database is half filled: then only the settings, the folders and the files count, so that a
 * repair of the restore can be uploaded. That upload ends on the maintenance page.
 */
#[Signature('ern:check-launch {--shared= : The folder with .env and .htaccess (default: ../../shared next to the release)}')]
#[Description('Refuse to go live while the privacy policy or the live settings are not ready')]
class CheckLaunch extends Command
{
    /** The staging address (docs/DECISIONS.md, .env.staging.example). */
    public const STAGING_HOST = 'next.esportsresearch.net';

    /** Reserved example domains: invented test accounts live there, never on the live site. */
    private const EXAMPLE_DOMAINS = ['example.test', 'example.com', 'example.org', 'example.net'];

    private string $shared = '';

    public function handle(): int
    {
        $option = $this->option('shared');
        $this->shared = rtrim(is_string($option) && $option !== '' ? $option : base_path('../../shared'), '/');

        $first = $this->isFirstUpload();

        $unfinished = app(UnfinishedRestore::class)->exists();

        $problems = [
            ...($unfinished ? $this->connectionProblems() : $this->privacyProblems($first)),
            ...$this->settingProblems(),
            ...($unfinished ? [] : $this->accountProblems()),
            ...($unfinished ? [] : $this->twoFactorProblems($first)),
            ...$this->folderProblems(),
            ...$this->fileProblems(),
        ];
        $problems = array_values(array_unique($problems));

        if ($problems !== []) {
            $this->error('Not ready to go live. Fix each point below, then start the upload again.');
            foreach ($problems as $problem) {
                $this->error('- '.$problem);
            }
            $this->printAtlas();
            $this->printNotes($first);

            return self::FAILURE;
        }

        if ($unfinished) {
            $this->warn('A restore has not finished, so the database was not checked. The site stays on the maintenance page.');

            return self::SUCCESS;
        }

        $this->info('Ready to go live: the privacy policy and the live settings are in place.');
        $this->printAtlas();
        $this->printNotes($first);

        return self::SUCCESS;
    }

    /** The first upload to live: the server has not loaded the site content there yet (server.sh makes the marker). */
    private function isFirstUpload(): bool
    {
        return ! file_exists($this->shared.'/.content-seeded');
    }

    /** @return list<string> */
    private function connectionProblems(): array
    {
        try {
            Schema::hasTable('pages');
        } catch (Throwable) {
            return ['The database cannot be reached with the settings in shared/.env.'];
        }

        return [];
    }

    /** @return list<string> */
    private function privacyProblems(bool $first): array
    {
        $body = null;

        try {
            if (Schema::hasTable('pages')) {
                $body = Page::where('slug', 'privacy')->value('body');
            }
        } catch (Throwable) {
            return ['The database cannot be reached with the settings in shared/.env.'];
        }

        // On the first upload the page does not exist yet: check the text the upload is about to load.
        if ($body === null && $first) {
            $file = database_path('seeders/content/privacy.md');
            // An unreadable file counts as missing; no path or system message may reach the output.
            $body = is_file($file) && is_readable($file) ? (string) @file_get_contents($file) : null;
        }

        if ($body === null || trim($body) === '') {
            return ['The privacy policy page is missing.'];
        }

        if (str_contains($body, Page::PRIVACY_PLACEHOLDER) || str_contains($body, 'esportsresearch.net/imprint')) {
            return ['The privacy policy is still the placeholder. The board has to deliver the text (docs/HUMAN_TODO.md, R1-05).'];
        }
        // A note to the board such as "[confirm]" is no link: a link has its address in round brackets directly behind it.
        if (preg_match('/\[[^\]\n]*\](?!\()/', $body) === 1) {
            return ['The privacy policy still has notes in square brackets, like "[confirm]". Finish the text first (docs/HUMAN_TODO.md, R1-05).'];
        }

        return [];
    }

    /** @return list<string> */
    private function settingProblems(): array
    {
        $problems = [];

        if (! app()->environment('production')) {
            $problems[] = 'APP_ENV in shared/.env is not production.';
        }
        if (config('app.debug')) {
            $problems[] = 'APP_DEBUG in shared/.env is on. Set it to false.';
        }
        if (blank(config('app.key'))) {
            $problems[] = 'APP_KEY in shared/.env is empty.';
        }

        $url = strtolower((string) config('app.url'));
        if (! str_starts_with($url, 'https://')) {
            $problems[] = 'APP_URL in shared/.env does not start with https://.';
        }
        if (strtolower((string) parse_url($url, PHP_URL_HOST)) === self::STAGING_HOST) {
            $problems[] = 'APP_URL in shared/.env is still the staging address.';
        }
        if (! OwnAddresses::temporaryIsFine()) {
            $problems[] = 'ERN_TEMPORARY_HOST in shared/.env is not an address below the one in APP_URL. Write it without https://, like live.esportsresearch.net, or remove the line.';
        }
        if (config('session.secure') !== true) {
            $problems[] = 'SESSION_SECURE_COOKIE in shared/.env is not true.';
        }
        if (config('mail.default') !== 'smtp') {
            $problems[] = 'MAIL_MAILER in shared/.env is not smtp. Another mailer could write private links into a file or lose e-mails.';
        }
        if (config('mail.default') === 'smtp') {
            foreach (['host' => 'MAIL_HOST', 'username' => 'MAIL_USERNAME', 'password' => 'MAIL_PASSWORD'] as $key => $line) {
                if (trim((string) config('mail.mailers.smtp.'.$key)) === '') {
                    $problems[] = $line.' in shared/.env is empty. No e-mail can be sent.';
                }
            }
        }
        if (filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'MAIL_FROM_ADDRESS in shared/.env is empty or not an e-mail address.';
        }

        if (filter_var(config('ern.concern.address'), FILTER_VALIDATE_EMAIL) === false) {
            $problems[] = 'ERN_CONCERN_ADDRESS in shared/.env is empty or not an e-mail address. The concern form cannot send reports.';
        }

        $token = (string) config('ern.schedule_token');
        if ($token !== '' && strlen($token) < 64) {
            $problems[] = 'ERN_SCHEDULE_TOKEN in shared/.env is shorter than 64 characters. Make it 64 characters long or leave it empty.';
        }
        if ($this->logLevelIsDebug()) {
            $problems[] = 'LOG_LEVEL in shared/.env is debug. Set it to warning.';
        }
        if (filled(config('ern.seed_password'))) {
            $problems[] = 'SEED_PASSWORD is set in shared/.env. Remove that line: it belongs on developers\' computers only.';
        }

        return $problems;
    }

    /** True if any level reachable from the default log channel is debug (a missing level counts as debug). */
    private function logLevelIsDebug(): bool
    {
        $names = [(string) config('logging.default')];
        $seen = [];

        while ($names !== []) {
            $name = array_shift($names);
            if (isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;

            $channel = config('logging.channels.'.$name);
            if (! is_array($channel)) {
                continue;
            }
            if (($channel['handler'] ?? null) === NullHandler::class) {
                continue; // the stock "null" channel writes nothing
            }
            if (($channel['driver'] ?? null) === 'stack') {
                array_push($names, ...array_map('trim', (array) ($channel['channels'] ?? [])));

                continue;
            }
            if (strtolower((string) ($channel['level'] ?? 'debug')) === 'debug') {
                return true;
            }
        }

        return false;
    }

    /** What the button on staging made, and what "remove" left because a tester had used it. Before the first upload a table can be missing. */
    private function hasExampleData(): bool
    {
        if (Schema::hasTable('system_values') && SystemValue::query()->whereLike('key', 'example.%')->exists()) {
            return true;
        }
        $tables = [SystemValue::EXAMPLE_CONFERENCE => 'conferences', SystemValue::EXAMPLE_UNITS => 'teaching_units', SystemValue::EXAMPLE_EVENTS => 'events', SystemValue::EXAMPLE_MEMBERS => 'users'];
        foreach ($tables as $group => $table) {
            if (Schema::hasTable($table) && app(ExampleData::class)->isTaken($group)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function accountProblems(): array
    {
        try {
            if (! Schema::hasTable('users')) {
                return [];
            }

            if ($this->hasExampleData()) {
                return ['The example data of the staging site is in this database. Invented content must never be on the live site (docs/DEPLOY.md, "Example data").'];
            }

            $query = User::query();
            $query->where(function ($where) {
                foreach (self::EXAMPLE_DOMAINS as $domain) {
                    $where->orWhereRaw('LOWER(email) LIKE ?', ['%@'.$domain])
                        ->orWhereRaw('LOWER(email) LIKE ?', ['%.'.$domain]);
                }
            });

            if ($query->exists()) {
                return ['Some accounts use an address at an example domain ('.$this->exampleList().'). Invented test accounts must never be on the live site.'];
            }
        } catch (Throwable) {
            return ['The database cannot be reached with the settings in shared/.env.'];
        }

        return [];
    }

    /**
     * Every admin has confirmed two-factor sign-in (R1-29). Not on the first upload: no admin can have
     * signed in yet. The sentence names no person and no count.
     *
     * @return list<string>
     */
    private function twoFactorProblems(bool $first): array
    {
        if ($first) {
            return [];
        }

        try {
            // The upload that brings two-factor runs this check before its migration: the columns do not
            // exist yet, so no admin can have it. Refusing then would make the feature impossible to upload.
            if (! Schema::hasTable('users') || ! Schema::hasTable('user_roles') || ! Schema::hasColumn('users', 'two_factor_confirmed_at')) {
                return [];
            }

            $missing = User::query()->whereNotNull('approved_at')
                ->whereHas('roles', fn ($roles) => $roles->where('role', Role::Admin->value))
                ->where(fn ($q) => $q->whereNull('two_factor_secret')->orWhereNull('two_factor_confirmed_at'))
                ->exists();
        } catch (Throwable) {
            return ['The database cannot be reached with the settings in shared/.env.'];
        }

        return $missing ? ['An admin has not set up two-factor sign-in. Each admin signs in once and sets it up, or the admin role is removed first.'] : [];
    }

    private function exampleList(): string
    {
        return implode(', ', array_slice(self::EXAMPLE_DOMAINS, 0, -1)).', '.self::EXAMPLE_DOMAINS[count(self::EXAMPLE_DOMAINS) - 1];
    }

    /** @return list<string> */
    private function folderProblems(): array
    {
        // Read the configured path: opening the disk would create a missing folder.
        $dir = (string) config('filesystems.disks.backups.root');

        if ($dir === '' || ! is_dir($dir) || ! is_writable($dir)) {
            return ['The backup folder (shared/storage/app/backups) is missing or cannot be written to.'];
        }

        return [];
    }

    /** @return list<string> */
    private function fileProblems(): array
    {
        $problems = [];
        $env = $this->shared.'/.env';

        if (! is_file($env)) {
            $problems[] = 'shared/.env was not found.';
        } elseif ((fileperms($env) & 0077) !== 0) {
            $problems[] = 'shared/.env can be read or changed by others than its owner. Set its permissions to 600 (owner only).';
        }

        $htaccess = $this->shared.'/.htaccess';
        $text = is_file($htaccess) && is_readable($htaccess) ? (string) @file_get_contents($htaccess) : '';
        if (! preg_match('/^\s*Require\s+all\s+denied\s*$/mi', $text)) {
            $problems[] = 'shared/.htaccess does not contain the line Require all denied.';
        }

        return $problems;
    }

    /** Information only (R9-15): the atlas never stops an upload. */
    private function printAtlas(): void
    {
        try {
            $this->line('Atlas: '.BuildStatus::sentence().'.');
        } catch (Throwable) {
            // Before the first upload there is no table yet.
        }
    }

    /** The two notes of the first upload. They never fail the check. */
    private function printNotes(bool $first): void
    {
        if (! $first) {
            return;
        }

        $notes = [];

        try {
            if ($this->noAdmin()) {
                $notes[] = '- There is no admin yet. Create the first admin after this upload (docs/DEPLOY.md, "Creating the first admin").';
            }
            $notes[] = '- Every admin sets up two-factor sign-in at the first sign-in. The next upload to live is refused until each admin has done so.';
            if (! Schema::hasTable('system_values') || SystemValue::time(SystemValue::LAST_SCHEDULED_RUN) === null) {
                $notes[] = '- The scheduled jobs have not run yet. Set up the cron job after this upload (docs/DEPLOY.md, "Scheduled jobs (cron)"). Until then there are no nightly backups.';
            }
        } catch (Throwable) {
            // The database sentence is already in the list of points; the notes stay quiet.
        }

        if ($notes === []) {
            return;
        }

        $this->newLine();
        $this->warn('Notes for the first upload (they do not stop it):');
        foreach ($notes as $note) {
            $this->warn($note);
        }
    }

    private function noAdmin(): bool
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('user_roles')) {
            return true;
        }

        return ! User::query()
            ->whereNotNull('approved_at')
            ->whereHas('roles', fn ($roles) => $roles->where('role', Role::Admin->value))
            ->exists();
    }
}
