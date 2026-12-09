<?php

/**
 * The key holders' tool for the encrypted backup copy (R1-34, docs/DEPLOY.md, "Encrypted copy off-site").
 *
 * Run it on your OWN computer, never on the server and never through Claude: its output would land in the chat.
 * It needs PHP with the sodium extension and nothing else (no Composer, no framework). The folder `tools` is never
 * uploaded to the server, so `make` can never run there.
 *
 *   php tools/backup-key.php make                                  makes a key pair
 *   php tools/backup-key.php check <private-key-file>              prints the fingerprint of the key
 *   php tools/backup-key.php open <copy.sealed> <private-key-file> opens a copy into a .zip next to it
 */

use App\Backup\SealedCopy;
use App\Backup\SealedCopyException;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__.'/../app/Backup/SealedCopyException.php';
require __DIR__.'/../app/Backup/SealedCopy.php';

const PRIVATE_FILE = 'ern-backup-private-key.txt';

function fail(string $message): never
{
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
}

/** The key pair from a private key file. The file's content is never printed. */
function readPrivateKey(string $file): string
{
    if (! is_file($file) || ! is_readable($file)) {
        fail('The private key file could not be read.');
    }
    $content = file_get_contents($file);

    return SealedCopy::keyPair(strtok((string) $content, "\r\n") ?: '');
}

if (! SealedCopy::available()) {
    fail('This PHP has no sodium encryption. On Windows, switch on extension=sodium in php.ini. On a Mac, install PHP with Homebrew: brew install php');
}

$mode = $argv[1] ?? '';

try {
    switch ($mode) {
        case 'make':
            $target = getcwd().DIRECTORY_SEPARATOR.PRIVATE_FILE;
            if (file_exists($target)) {
                fail(PRIVATE_FILE.' exists here already. It was not touched. Move it away first if you really want a new key pair.');
            }
            [$public, $private] = SealedCopy::makeKeyPair();
            // Only the owner may read the file, from its first byte on. 'x' refuses to overwrite.
            $umask = umask(0077);
            $handle = @fopen($target, 'xb');
            umask($umask);
            if ($handle === false || fwrite($handle, $private.PHP_EOL) === false || ! fclose($handle)) {
                // Only a file this run created may be removed: when 'xb' failed, the file is not ours.
                if ($handle !== false) {
                    @unlink($target);
                }
                fail('The private key file could not be written here.');
            }
            @chmod($target, 0600);
            sodium_memzero($private);

            echo 'Wrote '.PRIVATE_FILE.' in this folder. It is the PRIVATE key: it opens every backup copy.'.PHP_EOL;
            echo 'Keep it offline (two USB sticks kept apart), then delete it from this computer.'.PHP_EOL.PHP_EOL;
            echo 'Public key line, for ERN_BACKUP_PUBLIC_KEY in the live .env:'.PHP_EOL.$public.PHP_EOL.PHP_EOL;
            echo 'Fingerprint (the System page shows the same right after the upload): '.SealedCopy::fingerprint(SealedCopy::publicKey($public)).PHP_EOL;
            break;

        case 'check':
            $file = $argv[2] ?? '';
            if ($file === '') {
                fail('Usage: php tools/backup-key.php check <private-key-file>');
            }
            $pair = readPrivateKey($file);
            echo 'This private key file is in order. Fingerprint: '.SealedCopy::fingerprint(sodium_crypto_box_publickey($pair)).PHP_EOL;
            sodium_memzero($pair);
            break;

        case 'open':
            [$copy, $file] = [$argv[2] ?? '', $argv[3] ?? ''];
            if ($copy === '' || $file === '') {
                fail('Usage: php tools/backup-key.php open <copy.sealed> <private-key-file>');
            }
            if (! is_file($copy)) {
                fail('The copy could not be read.');
            }
            $output = preg_replace('/\.sealed$/', '', $copy).'.zip';
            if (file_exists($output)) {
                fail(basename($output).' exists here already. It was not touched.');
            }
            $pair = readPrivateKey($file);
            // The opened file holds personal data: owner only.
            $umask = umask(0077);
            try {
                SealedCopy::open($copy, $output, $pair);
            } finally {
                umask($umask);
                sodium_memzero($pair);
            }
            echo 'Opened. Wrote '.$output.PHP_EOL;
            echo 'It holds personal data. Delete it from this computer when you are done, and never send it by e-mail.'.PHP_EOL;
            break;

        default:
            fail("Usage:\n  php tools/backup-key.php make\n  php tools/backup-key.php check <private-key-file>\n  php tools/backup-key.php open <copy.sealed> <private-key-file>");
    }
} catch (SealedCopyException $e) {
    fail($e->getMessage());
}
