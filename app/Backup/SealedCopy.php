<?php

namespace App\Backup;

/**
 * The encrypted backup copy (R1-34, SEC-05): the crypto and the key format, nothing else.
 *
 * Plain PHP with no framework call (no config(), Log, now()), so the key holders' tool tools/backup-key.php
 * can require this one file on their own computer. Only ext-sodium is needed.
 *
 * Format: a random stream key is sealed to the public key (sodium_crypto_box_seal), and the file is encrypted
 * with libsodium's secretstream in chunks of 1 MiB. Only the private key opens it. No size limit, constant memory.
 *   ERNSEAL1 (8 bytes) | sealed stream key (80) | secretstream header (24) | chunks (1 MiB + 17 each, the last one with the end tag)
 * The first 88 bytes are the associated data of every chunk.
 *
 * Keys: the public line is `ern-backup-public-v1:` and base64 of 32 bytes. The private line is
 * `ern-backup-private-v1:` and base64 of the 64-byte key pair. The prefixes keep the private half from being pasted
 * into the server's .env unnoticed.
 */
final class SealedCopy
{
    public const MAGIC = 'ERNSEAL1';

    public const CHUNK = 1048576;

    private const PUBLIC_PREFIX = 'ern-backup-public-v1:';

    private const PRIVATE_PREFIX = 'ern-backup-private-v1:';

    private const SEALED_LENGTH = 80;

    private const HEADER_LENGTH = 24;

    private const CHUNK_OVERHEAD = 17;

    /** True when PHP has the sodium functions this class needs. */
    public static function available(): bool
    {
        return self::$availableOverride ?? (function_exists('sodium_crypto_box_seal') && function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push'));
    }

    /** Test seam: true or false pretends sodium is there or not; null (the default) asks PHP. */
    public static function pretendAvailable(?bool $available): void
    {
        self::$availableOverride = $available;
    }

    private static ?bool $availableOverride = null;

    /**
     * The raw bytes of the public key from the setting's line.
     *
     * @throws SealedCopyException
     */
    public static function publicKey(string $line): string
    {
        $line = trim($line);
        if (str_starts_with($line, 'ern-backup-private')) {
            throw new SealedCopyException('ERN_BACKUP_PUBLIC_KEY holds a private key. Remove it from the server now and make a new key pair.');
        }
        $bad = new SealedCopyException('ERN_BACKUP_PUBLIC_KEY is not a backup public key. No encrypted copy was written.');
        if (preg_match('/^ern-backup-public-v1:([A-Za-z0-9+\/]{43}=)$/', $line, $m) !== 1) {
            throw $bad;
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || strlen($bytes) !== 32 || $bytes === str_repeat("\0", 32)) {
            throw $bad;
        }

        return $bytes;
    }

    /**
     * The 64 raw bytes of the key pair from a private key line.
     *
     * @throws SealedCopyException
     */
    public static function keyPair(string $line): string
    {
        $bad = new SealedCopyException('This is not an ERN backup private key file.');
        if (preg_match('/^ern-backup-private-v1:([A-Za-z0-9+\/]{86}==)$/', trim($line), $m) !== 1) {
            throw $bad;
        }
        $bytes = base64_decode($m[1], true);
        if ($bytes === false || strlen($bytes) !== 64) {
            throw $bad;
        }
        // The two halves must belong together.
        if (! hash_equals(sodium_crypto_box_publickey_from_secretkey(sodium_crypto_box_secretkey($bytes)), sodium_crypto_box_publickey($bytes))) {
            throw $bad;
        }

        return $bytes;
    }

    /** The first 16 hex characters of the public key's SHA-256, in groups of 4. The public key is not secret. */
    public static function fingerprint(string $publicKey): string
    {
        return implode(' ', str_split(substr(hash('sha256', $publicKey), 0, 16), 4));
    }

    /** @return array{0: string, 1: string} the public line and the private line */
    public static function makeKeyPair(): array
    {
        $pair = sodium_crypto_box_keypair();
        $public = self::PUBLIC_PREFIX.base64_encode(sodium_crypto_box_publickey($pair));
        $private = self::PRIVATE_PREFIX.base64_encode($pair);
        sodium_memzero($pair);

        return [$public, $private];
    }

    /**
     * Encrypts the file $from into $to. The output is written to $to.part and renamed only when complete.
     *
     * @throws SealedCopyException
     */
    public static function seal(string $from, string $to, string $publicKey): void
    {
        $failed = new SealedCopyException('The encrypted copy could not be written.');
        $in = @fopen($from, 'rb');
        $out = @fopen($to.'.part', 'wb');
        if ($in === false || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            throw $failed;
        }
        $streamKey = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $done = false;
        try {
            $sealed = sodium_crypto_box_seal($streamKey, $publicKey);
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($streamKey);
            $ad = self::MAGIC.$sealed;
            self::write($out, $ad.$header);

            $total = 0;
            $current = self::fill($in, self::CHUNK);
            do {
                $next = self::fill($in, self::CHUNK);
                $total += strlen($current);
                $tag = $next === '' ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                self::write($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, $current, $ad, $tag));
                $current = $next;
            } while ($tag !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);

            // A read error must never pass as the end of the file: the copy would be silently short.
            // feof() alone is not enough (PHP reports end of file after some read errors), so the size must match too.
            clearstatcache(true, $from);
            if (! feof($in) || $total !== @filesize($from)) {
                throw $failed;
            }

            $flushed = fflush($out);
            $closed = fclose($out);
            $out = null;
            if (! $flushed || ! $closed) {
                throw $failed;
            }
            if (! rename($to.'.part', $to)) {
                throw $failed;
            }
            $done = true;
        } catch (\Throwable $e) {
            throw $e instanceof SealedCopyException ? $e : $failed;
        } finally {
            sodium_memzero($streamKey);
            fclose($in);
            if (is_resource($out)) {
                fclose($out);
            }
            if (! $done && is_file($to.'.part')) {
                unlink($to.'.part');
            }
        }
    }

    /**
     * Decrypts the sealed file $from into $to with the 64-byte key pair. The output is written to $to.part and
     * renamed only after the end tag checked out. A failure deletes the .part file.
     *
     * @throws SealedCopyException
     */
    public static function open(string $from, string $to, string $keyPair): void
    {
        $in = @fopen($from, 'rb');
        if ($in === false) {
            throw new SealedCopyException('The copy could not be read.');
        }
        $out = null;
        $done = false;
        $streamKey = null;
        try {
            $head = self::fill($in, 8 + self::SEALED_LENGTH + self::HEADER_LENGTH);
            if (strlen($head) < 8 || ! hash_equals(self::MAGIC, substr($head, 0, 8))) {
                throw new SealedCopyException('This file is not an ERN backup copy.');
            }
            if (strlen($head) !== 8 + self::SEALED_LENGTH + self::HEADER_LENGTH) {
                throw new SealedCopyException('This copy is damaged or cut off.');
            }
            $ad = substr($head, 0, 8 + self::SEALED_LENGTH);
            $streamKey = sodium_crypto_box_seal_open(substr($head, 8, self::SEALED_LENGTH), $keyPair);
            if ($streamKey === false) {
                $streamKey = null;
                throw new SealedCopyException('This copy does not open with this key.');
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull(substr($head, 8 + self::SEALED_LENGTH), $streamKey);
            $damaged = new SealedCopyException('This copy is damaged or cut off.');

            $out = @fopen($to.'.part', 'wb');
            if ($out === false) {
                $out = null;
                throw new SealedCopyException('The opened file could not be written.');
            }

            $size = self::CHUNK + self::CHUNK_OVERHEAD;
            $current = self::fill($in, $size);
            $final = false;
            do {
                $next = self::fill($in, $size);
                $result = strlen($current) < self::CHUNK_OVERHEAD ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($state, $current, $ad);
                if ($result === false) {
                    throw $damaged;
                }
                [$plain, $tag] = $result;
                $final = $tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                // The end tag must sit on the last chunk, and only there.
                if ($final !== ($next === '')) {
                    throw $damaged;
                }
                self::write($out, $plain);
                $current = $next;
            } while (! $final);

            $flushed = fflush($out);
            $closed = fclose($out);
            $out = null;
            if (! $flushed || ! $closed) {
                throw new SealedCopyException('The opened file could not be written.');
            }
            if (! rename($to.'.part', $to)) {
                throw new SealedCopyException('The opened file could not be written.');
            }
            $done = true;
        } finally {
            if ($streamKey !== null) {
                sodium_memzero($streamKey);
            }
            fclose($in);
            if (is_resource($out)) {
                fclose($out);
            }
            if (! $done && is_file($to.'.part')) {
                unlink($to.'.part');
            }
        }
    }

    /** Reads up to $length bytes, looping over short reads. An empty string means the end of the file. */
    private static function fill($handle, int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $piece = @fread($handle, $length - strlen($data));
            if ($piece === false || $piece === '') {
                // End of file or a read error: the caller checks feof() to tell them apart.
                break;
            }
            $data .= $piece;
        }

        return $data;
    }

    private static function write($handle, string $data): void
    {
        $length = strlen($data);
        for ($written = 0; $written < $length;) {
            $n = fwrite($handle, substr($data, $written));
            if ($n === false || $n === 0) {
                throw new SealedCopyException('The encrypted copy could not be written.');
            }
            $written += $n;
        }
    }
}
