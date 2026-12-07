<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;

abstract class TestCase extends BaseTestCase
{
    private ?string $erasureFolder = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The list of ended memberships (R1-32) goes to a temporary folder, never into the checkout's storage/.
        $this->erasureFolder = sys_get_temp_dir().'/ern-erasures-'.bin2hex(random_bytes(6));
        config(['ern.erasure_list' => $this->erasureFolder.'/ended-memberships.txt']);
    }

    protected function tearDown(): void
    {
        if ($this->erasureFolder !== null && is_dir($this->erasureFolder)) {
            File::deleteDirectory($this->erasureFolder);
        }
        parent::tearDown();
    }
}
