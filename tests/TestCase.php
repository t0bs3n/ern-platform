<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    private ?string $erasureFolder = null;

    /** Passwords the faked leak service reports as leaked (R1-36). */
    protected array $leakedPasswords = [];

    /** 'connection' or '503': the faked leak service fails that way. */
    protected ?string $leakCheckFailure = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The list of ended memberships (R1-32) goes to a temporary folder, never into the checkout's storage/.
        $this->erasureFolder = sys_get_temp_dir().'/ern-erasures-'.bin2hex(random_bytes(6));
        config(['ern.erasure_list' => $this->erasureFolder.'/ended-memberships.txt', 'ern.withdrawal_folder' => $this->erasureFolder]);
        // The mark of an unfinished restore (R1-62) and the switches (R1-63) too.
        config(['ern.restore_mark' => $this->erasureFolder.'-restore-unfinished.txt', 'ern.restore_lock' => $this->erasureFolder.'-restore.lock', 'ern.restore_switches' => $this->erasureFolder.'-restore-switches.txt', 'ern.restore_before' => $this->erasureFolder.'-restore-before.txt']);

        // No test reaches the network. The leaked-password check (R1-36) is answered here; a test sets
        // $leakedPasswords or $leakCheckFailure. Any other outside request fails the test.
        Http::preventStrayRequests();
        Http::fake([
            'api.pwnedpasswords.com/*' => function (Request $request) {
                if ($this->leakCheckFailure === 'connection') {
                    return Http::failedConnection();
                }
                if ($this->leakCheckFailure === '503') {
                    return Http::response('', 503);
                }
                $prefix = substr($request->url(), -5);
                $lines = ['0018A45C4D1DEF81644B54AB7F969B88D65:0', '00D4F6E8FA6EECAD2A3AA415EEC418D38EC:0'];
                foreach ($this->leakedPasswords as $password) {
                    $hash = strtoupper(sha1($password));
                    if (str_starts_with($hash, $prefix)) {
                        $lines[] = substr($hash, 5).':3';
                    }
                }

                return Http::response(implode("\r\n", $lines));
            },
        ]);
    }

    protected function tearDown(): void
    {
        // A test that runs as "production" makes the site set trusted hosts, and they last for the whole run (static). Clear them
        // after every test, so that the result does not depend on the order in which the files are found (R4-19).
        \Illuminate\Http\Request::setTrustedHosts([]);
        if ($this->erasureFolder !== null && is_dir($this->erasureFolder)) {
            File::deleteDirectory($this->erasureFolder);
        }
        if ($this->erasureFolder !== null) {
            File::delete([$this->erasureFolder.'-restore.lock', $this->erasureFolder.'-restore-before.txt', $this->erasureFolder.'-restore-unfinished.txt', $this->erasureFolder.'-restore-switches.txt', $this->erasureFolder.'-restore-switches-kept.txt']);
        }
        parent::tearDown();
    }
}
