<?php

namespace Tests\Feature;

use App\Backup\SealedCopy;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/** R1-34: the key holders' tool runs as its own process with no framework, as it does on their computer. */
class BackupKeyToolTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/ern-keytool-'.bin2hex(random_bytes(6));
        mkdir($this->folder, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->folder.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->folder);
        parent::tearDown();
    }

    /** @return array{0: int, 1: string, 2: string} exit code, output, error output */
    private function tool(string ...$arguments): array
    {
        // A clean environment: nothing of the test run (such as the application's settings) reaches the tool.
        $process = new Process([PHP_BINARY, base_path('tools/backup-key.php'), ...$arguments], $this->folder, ['PATH' => (string) getenv('PATH')]);
        $process->run();

        return [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()];
    }

    private function privateFile(): string
    {
        return $this->folder.'/ern-backup-private-key.txt';
    }

    public function test_make_writes_an_owner_only_private_file_and_prints_only_the_public_line(): void
    {
        [$code, $out, $err] = $this->tool('make');

        $this->assertSame(0, $code, $err);
        $this->assertSame(0600, fileperms($this->privateFile()) & 0777);
        $private = trim((string) file_get_contents($this->privateFile()));
        $this->assertMatchesRegularExpression('/^ern-backup-private-v1:[A-Za-z0-9+\/]{86}==$/', $private);
        $pair = SealedCopy::keyPair($private);
        $public = 'ern-backup-public-v1:'.base64_encode(sodium_crypto_box_publickey($pair));
        $this->assertStringContainsString($public, $out);
        $this->assertStringContainsString(SealedCopy::fingerprint(sodium_crypto_box_publickey($pair)), $out);
        // Not the private key, not a part of it.
        $body = substr($private, strlen('ern-backup-private-v1:'));
        $this->assertStringNotContainsString($body, $out.$err);
        $this->assertStringNotContainsString(substr($body, 0, 30), $out.$err);
        $this->assertStringNotContainsString('ern-backup-private-v1:', $out.$err);
    }

    public function test_make_refuses_to_overwrite(): void
    {
        $this->tool('make');
        $before = (string) file_get_contents($this->privateFile());

        [$code, $out, $err] = $this->tool('make');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('exists here already', $err);
        $this->assertStringNotContainsString('ern-backup-public-v1:', $out);
        $this->assertSame($before, file_get_contents($this->privateFile()));
    }

    /** A sealed copy made as the server makes it, from the key pair the tool wrote. */
    private function serverCopy(string $content): string
    {
        $pair = SealedCopy::keyPair(trim((string) file_get_contents($this->privateFile())));
        file_put_contents($this->folder.'/plain.bin', $content);
        SealedCopy::seal($this->folder.'/plain.bin', $this->folder.'/ern-backup-2026-12-09-030000.sealed', sodium_crypto_box_publickey($pair));
        unlink($this->folder.'/plain.bin');

        return $this->folder.'/ern-backup-2026-12-09-030000.sealed';
    }

    public function test_open_turns_a_server_copy_into_the_zip(): void
    {
        $this->tool('make');
        $content = random_bytes(2 * SealedCopy::CHUNK + 7);
        $copy = $this->serverCopy($content);

        [$code, $out, $err] = $this->tool('open', $copy, $this->privateFile());

        $this->assertSame(0, $code, $err);
        $zip = $this->folder.'/ern-backup-2026-12-09-030000.zip';
        $this->assertSame($content, file_get_contents($zip));
        $this->assertSame(0600, fileperms($zip) & 0777);
        $this->assertStringContainsString('Opened.', $out);
        // It will not overwrite.
        [$again, , $error] = $this->tool('open', $copy, $this->privateFile());
        $this->assertSame(1, $again);
        $this->assertStringContainsString('exists here already', $error);
    }

    public function test_open_with_the_wrong_key_says_so_and_leaves_no_file(): void
    {
        $this->tool('make');
        $copy = $this->serverCopy('invented dump');
        rename($this->privateFile(), $this->folder.'/first-key.txt');
        $this->tool('make');

        [$code, $out, $err] = $this->tool('open', $copy, $this->privateFile());

        $this->assertSame(1, $code);
        $this->assertStringContainsString('This copy does not open with this key.', $err);
        $this->assertSame('', $out);
        $this->assertFileDoesNotExist($this->folder.'/ern-backup-2026-12-09-030000.zip');
        $this->assertFileDoesNotExist($this->folder.'/ern-backup-2026-12-09-030000.zip.part');
    }

    public function test_check_prints_the_fingerprint(): void
    {
        [, $out] = $this->tool('make');
        preg_match('/Fingerprint[^:]*: ([0-9a-f ]{19})/', $out, $made);

        [$code, $checked, $err] = $this->tool('check', $this->privateFile());

        $this->assertSame(0, $code, $err);
        $this->assertStringContainsString($made[1], $checked);
        $this->assertStringNotContainsString('ern-backup-private', $checked);

        file_put_contents($this->folder.'/not-a-key.txt', "ern-backup-public-v1:AAAA\n");
        [$bad, , $error] = $this->tool('check', $this->folder.'/not-a-key.txt');
        $this->assertSame(1, $bad);
        $this->assertStringContainsString('This is not an ERN backup private key file.', $error);
    }

    public function test_an_unknown_mode_prints_the_usage(): void
    {
        [$code, , $err] = $this->tool('something');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('php tools/backup-key.php make', $err);
    }

    public function test_the_tool_loads_only_the_two_backup_crypto_files(): void
    {
        $source = (string) file_get_contents(base_path('tools/backup-key.php'));

        preg_match_all('/^require\s+(.+);$/m', $source, $matches);
        $this->assertSame(["__DIR__.'/../app/Backup/SealedCopyException.php'", "__DIR__.'/../app/Backup/SealedCopy.php'"], $matches[1]);
        $this->assertStringNotContainsString('vendor/autoload', $source);
    }

    public function test_no_private_key_is_in_the_repository(): void
    {
        $files = [];
        exec('git -C '.escapeshellarg(base_path()).' ls-files -co --exclude-standard', $files);
        $this->assertNotEmpty($files);
        $pattern = '/ern-backup-private-v1:[A-Za-z0-9+\/]{86}==/';

        foreach ($files as $file) {
            $path = base_path($file);
            if (is_file($path) && filesize($path) < 5_000_000) {
                $this->assertSame(0, preg_match($pattern, (string) file_get_contents($path)), "$file holds something that looks like a backup private key.");
            }
        }
    }
}
