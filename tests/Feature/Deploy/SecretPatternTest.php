<?php

namespace Tests\Feature\Deploy;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * R1-41 (SEC-21): a secret that is about to be committed is noticed without anyone looking.
 * Fails when a tracked file holds a private key, a real-looking application key or a mail
 * password, or when a settings file or a database copy is tracked.
 */
class SecretPatternTest extends TestCase
{
    /** Content that looks like a secret. Each pattern also has to be fooled by nothing in the repository. */
    private const PATTERNS = [
        'a private key' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
        // 32 random bytes in base64 are 44 characters ending in "=". Placeholders like "base64:existing" do not match.
        'an application key' => '/base64:[A-Za-z0-9+\/]{43}=/',
        'a mail password' => '/^[ \t]*MAIL_PASSWORD[ \t]*=[ \t]*(?!(?:null|""|\'\')?[ \t\r]*(?:#.*)?$)\S/mi',
    ];

    /** File names that must never be tracked: settings with secrets and copies of a database. */
    private const FORBIDDEN_NAMES = '/(^|\/)\.env(\.[^\/]*)?$|\.sql$|\.sql\.gz$|\.sqlite3?$/i';

    /** The templates are meant to be tracked. They hold no values. */
    private const ALLOWED_NAMES = '/(^|\/)\.env\.[^\/]*example$/';

    /** @return list<string> paths relative to the root, as tracked by git */
    private function tracked(): array
    {
        $out = [];
        exec('git -C '.escapeshellarg(base_path()).' ls-files -z 2>/dev/null', $out, $code);
        if ($code !== 0) {
            if (getenv('CI')) {
                $this->fail('git could not list the tracked files.');
            }
            $this->markTestSkipped('git is needed to list the tracked files.');
        }

        return array_values(array_filter(explode("\0", implode("\n", $out))));
    }

    /** @param list<string> $paths @return list<string> problems, one line each */
    private function problems(string $root, array $paths): array
    {
        $found = [];
        foreach ($paths as $path) {
            if (preg_match(self::FORBIDDEN_NAMES, $path) && ! preg_match(self::ALLOWED_NAMES, $path)) {
                $found[] = "$path: a file of this kind must not be tracked";
            }
            $file = $root.'/'.$path;
            if (! is_file($file) || is_link($file) || filesize($file) > 2_000_000) {
                continue;
            }
            $text = File::get($file);
            if (str_contains($text, "\0")) {
                continue;
            }
            foreach (self::PATTERNS as $what => $pattern) {
                if (preg_match($pattern, $text)) {
                    $found[] = "$path: looks like $what";
                }
            }
        }

        return $found;
    }

    public function test_no_tracked_file_holds_a_secret_or_is_a_settings_file_or_database_copy(): void
    {
        $paths = $this->tracked();
        $this->assertGreaterThan(100, count($paths));

        $this->assertSame([], $this->problems(base_path(), $paths), 'Remove it and change the secret, it is in the history once pushed.');
    }

    public function test_the_templates_are_tracked(): void
    {
        $paths = $this->tracked();
        foreach (['.env.example', '.env.staging.example'] as $template) {
            $this->assertContains($template, $paths);
        }
    }

    public function test_the_check_finds_planted_examples_in_a_temporary_folder(): void
    {
        $dir = sys_get_temp_dir().'/ern-secrets-'.bin2hex(random_bytes(4));
        File::makeDirectory($dir.'/sub', 0755, true);

        // The examples are put together here, so this file itself holds none of them.
        $plant = [
            'key.pem' => '-----BEGIN '.'OPENSSH PRIVATE KEY-----'."\nabc\n",
            'sub/notes.txt' => 'APP_KEY=base64:'.base64_encode(random_bytes(32))."\n",
            'phpunit.xml' => '<env name="APP_KEY" value="base64:'.base64_encode(random_bytes(32)).'"/>'."\n",
            'mail.txt' => "MAIL_HOST=smtp.example.test\nMAIL_PASSWORD=hunter2-real-password\n",
            'quoted.txt' => "MAIL_PASSWORD=\"hunter2\"\n",
            '.env' => "APP_ENV=local\n",
            'sub/.env.production' => "APP_ENV=production\n",
            'dump.sql' => "-- empty\n",
            'dump.sql.gz' => 'x',
            'data.sqlite' => 'x',
        ];
        $clean = [
            'ok.txt' => "APP_KEY=\nMAIL_PASSWORD=\nMAIL_PASSWORD=null\nMAIL_PASSWORD=\"\"\nAPP_KEY=base64:existing\nAPP_KEY=base64:stub\n",
            'crlf.txt' => "MAIL_PASSWORD=\r\nMAIL_PASSWORD=null\r\n",
            '.env.example' => "APP_KEY=\n",
            '.env.staging.example' => "MAIL_PASSWORD=\n",
        ];

        try {
            foreach ($plant + $clean as $path => $content) {
                File::put($dir.'/'.$path, $content);
            }

            $problems = $this->problems($dir, array_keys($plant + $clean));

            foreach (array_keys($plant) as $path) {
                $this->assertNotEmpty(array_filter($problems, fn ($p) => str_starts_with($p, $path.':')), "$path was not found");
            }
            foreach (array_keys($clean) as $path) {
                $this->assertEmpty(array_filter($problems, fn ($p) => str_starts_with($p, $path.':')), "$path was wrongly flagged");
            }
            $this->assertStringContainsString('looks like a private key', implode("\n", $problems));
            $this->assertStringContainsString('looks like an application key', implode("\n", $problems));
            $this->assertStringContainsString('looks like a mail password', implode("\n", $problems));
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
