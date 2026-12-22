<?php

namespace Tests\Unit;

use App\Backup\SealedCopy;
use App\Backup\SealedCopyException;
use PHPUnit\Framework\TestCase;

/** R1-34: the sealed format. Keys are invented in each test, never real ones. */
class SealedCopyTest extends TestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->folder = sys_get_temp_dir().'/ern-sealed-'.bin2hex(random_bytes(6));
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

    /** @return array{0: string, 1: string} the public key bytes and the key pair bytes */
    private function keys(): array
    {
        [$public, $private] = SealedCopy::makeKeyPair();

        return [SealedCopy::publicKey($public), SealedCopy::keyPair($private)];
    }

    private function seal(string $content, string $publicKey): string
    {
        file_put_contents($this->folder.'/plain', $content);
        @unlink($this->folder.'/sealed');
        SealedCopy::seal($this->folder.'/plain', $this->folder.'/sealed', $publicKey);

        return $this->folder.'/sealed';
    }

    /** @return list<int> */
    private function sizes(): array
    {
        return [0, 1, SealedCopy::CHUNK - 1, SealedCopy::CHUNK, SealedCopy::CHUNK + 1, 3 * SealedCopy::CHUNK + 12345];
    }

    public function test_a_sealed_copy_opens_with_the_private_key_to_the_same_bytes(): void
    {
        [$public, $pair] = $this->keys();
        foreach ($this->sizes() as $size) {
            $content = $size === 0 ? '' : random_bytes($size);
            $sealed = $this->seal($content, $public);
            @unlink($this->folder.'/opened');

            SealedCopy::open($sealed, $this->folder.'/opened', $pair);

            $this->assertSame($content, file_get_contents($this->folder.'/opened'), "size $size");
            $this->assertFileDoesNotExist($this->folder.'/opened.part');
            $this->assertFileDoesNotExist($this->folder.'/sealed.part');
            // Only the key holder can read it: the plain bytes are nowhere in the sealed file (for a size that has any).
            if ($size >= 64) {
                $this->assertStringNotContainsString(substr($content, 0, 32), (string) file_get_contents($sealed));
            }
        }
    }

    public function test_a_copy_does_not_open_with_another_key(): void
    {
        [$public] = $this->keys();
        [, $other] = $this->keys();
        $sealed = $this->seal('invented dump', $public);

        $this->expectException(SealedCopyException::class);
        $this->expectExceptionMessage('This copy does not open with this key.');
        try {
            SealedCopy::open($sealed, $this->folder.'/opened', $other);
        } finally {
            $this->assertFileDoesNotExist($this->folder.'/opened');
            $this->assertFileDoesNotExist($this->folder.'/opened.part');
        }
    }

    public function test_a_cut_off_copy_is_refused(): void
    {
        [$public, $pair] = $this->keys();
        $content = random_bytes(2 * SealedCopy::CHUNK + 5);
        $sealed = $this->seal($content, $public);
        $whole = (string) file_get_contents($sealed);
        $chunk = SealedCopy::CHUNK + 17;
        $cuts = [
            'one byte missing' => strlen($whole) - 1,
            'last chunk missing' => 112 + 2 * $chunk,
            'only the first chunk' => 112 + $chunk,
            'only the head' => 112,
            'cut inside the head' => 60,
        ];
        foreach ($cuts as $label => $length) {
            file_put_contents($this->folder.'/cut', substr($whole, 0, $length));
            try {
                SealedCopy::open($this->folder.'/cut', $this->folder.'/opened', $pair);
                $this->fail("A copy cut off ($label) was accepted.");
            } catch (SealedCopyException $e) {
                $this->assertSame('This copy is damaged or cut off.', $e->getMessage(), $label);
            }
            $this->assertFileDoesNotExist($this->folder.'/opened');
            $this->assertFileDoesNotExist($this->folder.'/opened.part');
        }
    }

    public function test_a_dropped_or_swapped_chunk_is_refused(): void
    {
        [$public, $pair] = $this->keys();
        $sealed = $this->seal(random_bytes(2 * SealedCopy::CHUNK + 5), $public);
        $whole = (string) file_get_contents($sealed);
        $chunk = SealedCopy::CHUNK + 17;
        $head = substr($whole, 0, 112);
        $chunks = [substr($whole, 112, $chunk), substr($whole, 112 + $chunk, $chunk), substr($whole, 112 + 2 * $chunk)];
        $this->assertCount(3, $chunks);

        $variants = [
            'chunk 1 dropped' => $head.$chunks[1].$chunks[2],
            'middle chunk dropped' => $head.$chunks[0].$chunks[2],
            'two chunks swapped' => $head.$chunks[1].$chunks[0].$chunks[2],
        ];
        foreach ($variants as $label => $content) {
            file_put_contents($this->folder.'/changed', $content);
            try {
                SealedCopy::open($this->folder.'/changed', $this->folder.'/opened', $pair);
                $this->fail("A copy with $label was accepted.");
            } catch (SealedCopyException $e) {
                $this->assertSame('This copy is damaged or cut off.', $e->getMessage(), $label);
            }
            $this->assertFileDoesNotExist($this->folder.'/opened');
            $this->assertFileDoesNotExist($this->folder.'/opened.part');
        }
    }

    public function test_a_read_error_is_not_taken_for_the_end_of_the_file(): void
    {
        [$public] = $this->keys();
        // A directory opens for reading on Linux, but every read fails: that must not become an empty copy.
        mkdir($this->folder.'/dir');
        if (filesize($this->folder.'/dir') === 0) {
            rmdir($this->folder.'/dir');
            $this->markTestSkipped('This file system reports a size of 0 for a directory, so it cannot show a failing read.');
        }
        try {
            SealedCopy::seal($this->folder.'/dir', $this->folder.'/sealed', $public);
            $this->fail('A read error was accepted as an empty file.');
        } catch (SealedCopyException $e) {
            $this->assertSame('The encrypted copy could not be written.', $e->getMessage());
        } finally {
            rmdir($this->folder.'/dir');
        }
        $this->assertFileDoesNotExist($this->folder.'/sealed');
        $this->assertFileDoesNotExist($this->folder.'/sealed.part');
    }

    public function test_a_changed_byte_is_refused(): void
    {
        [$public, $pair] = $this->keys();
        $sealed = $this->seal(random_bytes(SealedCopy::CHUNK + 100), $public);
        $whole = (string) file_get_contents($sealed);

        // In the header, in the middle of the first chunk, and in the last byte (the tag's tail).
        foreach ([100, 112 + 500, strlen($whole) - 1] as $at) {
            $changed = $whole;
            $changed[$at] = chr(ord($changed[$at]) ^ 1);
            file_put_contents($this->folder.'/changed', $changed);
            $this->expectedFailure(fn () => SealedCopy::open($this->folder.'/changed', $this->folder.'/opened', $pair));
        }
    }

    public function test_bytes_after_the_end_are_refused(): void
    {
        [$public, $pair] = $this->keys();
        $sealed = $this->seal('invented dump', $public);
        file_put_contents($sealed, random_bytes(40), FILE_APPEND);

        $this->expectedFailure(fn () => SealedCopy::open($sealed, $this->folder.'/opened', $pair));
    }

    public function test_a_failed_open_leaves_no_output_file(): void
    {
        [$public, $pair] = $this->keys();
        $sealed = $this->seal(random_bytes(2 * SealedCopy::CHUNK), $public);
        $whole = (string) file_get_contents($sealed);
        // The damage is in the second chunk: the first one was already decrypted when it is found.
        $whole[112 + SealedCopy::CHUNK + 17 + 10] = chr(ord($whole[112 + SealedCopy::CHUNK + 17 + 10]) ^ 1);
        file_put_contents($sealed, $whole);

        $this->expectedFailure(fn () => SealedCopy::open($sealed, $this->folder.'/opened', $pair));
        $this->assertSame(['plain', 'sealed'], array_map('basename', glob($this->folder.'/*')));
    }

    public function test_a_file_that_is_not_a_copy_is_refused_by_its_first_bytes(): void
    {
        [, $pair] = $this->keys();
        file_put_contents($this->folder.'/other', 'PK'.random_bytes(300));

        $this->expectException(SealedCopyException::class);
        $this->expectExceptionMessage('This file is not an ERN backup copy.');
        SealedCopy::open($this->folder.'/other', $this->folder.'/opened', $pair);
    }

    private function expectedFailure(\Closure $open): void
    {
        try {
            $open();
            $this->fail('A damaged copy was accepted.');
        } catch (SealedCopyException $e) {
            $this->assertSame('This copy is damaged or cut off.', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->folder.'/opened');
        $this->assertFileDoesNotExist($this->folder.'/opened.part');
    }

    public function test_a_malformed_public_key_is_refused_with_a_plain_message(): void
    {
        $good = SealedCopy::makeKeyPair()[0];
        $b64 = fn (int $length) => base64_encode(random_bytes($length));
        $bad = [
            'empty' => '',
            'spaces only' => '   ',
            'wrong prefix' => 'ern-backup-public-v2:'.substr($good, 21),
            'no prefix' => substr($good, 21),
            '31 bytes' => 'ern-backup-public-v1:'.$b64(31),
            '33 bytes' => 'ern-backup-public-v1:'.$b64(33),
            'not base64' => 'ern-backup-public-v1:'.str_repeat('!', 44),
            'all zeros' => 'ern-backup-public-v1:'.base64_encode(str_repeat("\0", 32)),
            'extra text' => $good.' more',
            'two lines' => $good."\n".$good,
        ];
        foreach ($bad as $label => $line) {
            try {
                SealedCopy::publicKey($line);
                $this->fail("A malformed key was accepted: $label");
            } catch (SealedCopyException $e) {
                $this->assertSame('ERN_BACKUP_PUBLIC_KEY is not a backup public key. No encrypted copy was written.', $e->getMessage(), $label);
            }
        }

        // The good one passes, also with a trailing newline.
        $this->assertSame(32, strlen(SealedCopy::publicKey($good."\n")));
    }

    public function test_a_private_key_in_the_public_key_setting_is_refused(): void
    {
        $private = SealedCopy::makeKeyPair()[1];

        try {
            SealedCopy::publicKey($private);
            $this->fail('A private key was accepted as a public key.');
        } catch (SealedCopyException $e) {
            $this->assertSame('ERN_BACKUP_PUBLIC_KEY holds a private key. Remove it from the server now and make a new key pair.', $e->getMessage());
            // The message never repeats the key.
            $this->assertStringNotContainsString(substr($private, 24, 20), $e->getMessage());
        }
    }

    public function test_the_fingerprint_is_the_same_from_both_halves(): void
    {
        [$public, $private] = SealedCopy::makeKeyPair();
        $fromPublic = SealedCopy::fingerprint(SealedCopy::publicKey($public));
        $pair = SealedCopy::keyPair($private);

        $this->assertSame($fromPublic, SealedCopy::fingerprint(sodium_crypto_box_publickey($pair)));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{4}( [0-9a-f]{4}){3}$/', $fromPublic);
        $this->assertNotSame($fromPublic, SealedCopy::fingerprint(SealedCopy::publicKey(SealedCopy::makeKeyPair()[0])));
    }

    public function test_a_private_key_line_with_halves_that_do_not_belong_together_is_refused(): void
    {
        $a = sodium_crypto_box_keypair();
        $b = sodium_crypto_box_keypair();
        $mixed = 'ern-backup-private-v1:'.base64_encode(sodium_crypto_box_secretkey($a).sodium_crypto_box_publickey($b));

        $this->expectException(SealedCopyException::class);
        SealedCopy::keyPair($mixed);
    }

    public function test_the_library_file_needs_no_framework(): void
    {
        // The code without its comments: the comments may name what is not used.
        $source = '';
        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 2).'/app/Backup/SealedCopy.php')) as $token) {
            if (! is_array($token)) {
                $source .= $token;
            } elseif (! in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $source .= $token[1];
            }
        }

        foreach (['config(', 'Log::', 'now(', 'Illuminate', 'Storage::', 'app('] as $call) {
            $this->assertStringNotContainsString($call, $source);
        }
    }

    /** R1-69: when the last piece has the full size, bytes after it do not damage it, so the end mark alone must find them. */
    public function test_bytes_after_a_last_piece_of_full_size_are_refused(): void
    {
        [$public, $pair] = $this->keys();
        $sealed = $this->seal(random_bytes(SealedCopy::CHUNK), $public);
        file_put_contents($sealed, random_bytes(40), FILE_APPEND);

        $this->expectedFailure(fn () => SealedCopy::open($sealed, $this->folder.'/opened', $pair));
    }
}
