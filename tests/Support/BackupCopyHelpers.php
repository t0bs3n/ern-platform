<?php

namespace Tests\Support;

use App\Backup\SealedCopy;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Helpers for the tests of the encrypted backup copy (R1-34). Every key is invented in the test, the storage is a fake
 * WebDAV server answered by Http::fake, and nothing reaches the network. The address, user and password are sentinels:
 * a test can search every output for them.
 */
trait BackupCopyHelpers
{
    protected const DAV_HOST = 'dav-sentinel.example.test';

    protected const DAV_URL = 'https://dav-sentinel.example.test/dav/Koofr/ern-backups';

    protected const DAV_USER = 'sentinel-user@example.test';

    protected const DAV_PASSWORD = 'sentinel-app-password-7a31';

    /** The private key line of the invented pair made by useKeys(). */
    protected string $privateLine = '';

    /** The public key line of the invented pair. */
    protected string $publicLine = '';

    /** @var array<string, string> the fake storage's files: name => bytes */
    protected array $remote = [];

    /** @var list<array{href: string, collection: bool, size: ?int}> other entries the fake storage lists */
    protected array $remoteExtra = [];

    /** @var list<int|string> answers to the next uploads: a status, or 'connection'. Empty: 201. */
    protected array $putAnswers = [];

    /** Called at the start of every upload, before it is answered (a test can move the clock here). */
    protected ?\Closure $onPut = null;

    protected int $propfindStatus = 207;

    protected bool $hideUploadFromListing = false;

    /** Added to the size the fake storage lists for an uploaded file. */
    protected int $listedSizeDelta = 0;

    protected ?int $deleteStatus = null;

    /** @var list<string> the paths the fake storage was asked to delete */
    protected array $deleted = [];

    protected function useKeys(): void
    {
        [$this->publicLine, $this->privateLine] = SealedCopy::makeKeyPair();
        config(['ern.backup_copy.public_key' => $this->publicLine]);
    }

    protected function useStorage(): void
    {
        config([
            'ern.backup_copy.dav_url' => self::DAV_URL,
            'ern.backup_copy.dav_user' => self::DAV_USER,
            'ern.backup_copy.dav_password' => self::DAV_PASSWORD,
        ]);
        $this->fakeStorage();
    }

    protected function fakeStorage(): void
    {
        Http::fake([self::DAV_HOST.'/*' => fn (Request $request) => $this->answer($request)]);
    }

    /** A sealed copy of the day, as the nightly backup leaves it. The bytes are random: the transfer only moves them. */
    protected function localCopy(string $stamp, int $size = 3000): string
    {
        $name = 'ern-backup-'.$stamp.'.sealed';
        Storage::disk('backups')->put($name, random_bytes($size));

        return $name;
    }

    protected function remoteHref(string $name): string
    {
        return '/dav/Koofr/ern-backups/'.rawurlencode($name);
    }

    private function answer(Request $request)
    {
        $path = rawurldecode((string) parse_url($request->url(), PHP_URL_PATH));
        $name = basename($path);
        switch ($request->method()) {
            case 'PUT':
                if ($this->onPut !== null) {
                    ($this->onPut)();
                }
                $answer = array_shift($this->putAnswers) ?? 201;
                if ($answer === 'connection') {
                    return (Http::failedConnection())($request);
                }
                if ($answer < 300) {
                    $this->remote[$name] = $request->body();
                }

                return Http::response('', $answer);
            case 'PROPFIND':
                if ($this->propfindStatus !== 207) {
                    return Http::response('', $this->propfindStatus);
                }

                return Http::response($this->multistatus(), 207, ['Content-Type' => 'application/xml']);
            case 'DELETE':
                $this->deleted[] = $path;
                if ($this->deleteStatus !== null) {
                    return Http::response('', $this->deleteStatus);
                }
                unset($this->remote[$name]);

                return Http::response('', 204);
        }

        return Http::response('', 405);
    }

    private function multistatus(): string
    {
        $entry = fn (string $href, bool $collection, ?int $size) => '<d:response><d:href>'.htmlspecialchars($href).'</d:href><d:propstat><d:prop>'
            .($collection ? '<d:resourcetype><d:collection/></d:resourcetype>' : '<d:resourcetype/>')
            .($size !== null ? '<d:getcontentlength>'.$size.'</d:getcontentlength>' : '')
            .'</d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>';

        $xml = $entry('/dav/Koofr/ern-backups/', true, null);
        foreach ($this->remote as $name => $bytes) {
            if ($this->hideUploadFromListing && str_contains($name, '2026-12-09')) {
                continue;
            }
            $xml .= $entry($this->remoteHref($name), false, strlen($bytes) + $this->listedSizeDelta);
        }
        foreach ($this->remoteExtra as $extra) {
            $xml .= $entry($extra['href'], $extra['collection'], $extra['size']);
        }

        return '<?xml version="1.0" encoding="utf-8"?><d:multistatus xmlns:d="DAV:">'.$xml.'</d:multistatus>';
    }

    /** @return list<Request> the requests the fake storage got, in order */
    protected function davRequests(?string $method = null): array
    {
        $requests = [];
        foreach (Http::recorded() as [$request]) {
            if (str_contains($request->url(), self::DAV_HOST) && ($method === null || $request->method() === $method)) {
                $requests[] = $request;
            }
        }

        return $requests;
    }
}
