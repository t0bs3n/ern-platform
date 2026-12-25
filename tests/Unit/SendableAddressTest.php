<?php

namespace Tests\Unit;

use App\Rules\SendableAddress;
use PHPUnit\Framework\TestCase;

/** R1-83: which addresses an e-mail can really go to. */
class SendableAddressTest extends TestCase
{
    public function test_ordinary_addresses_and_domains_with_an_umlaut_are_accepted(): void
    {
        foreach (['a@example.org', 'ok+x@example.org', "o'neil@sub.example.co.uk", 'A.B-c_d@xn--mnchen-3ya.de', 'a@münchen.de', '1@1a.example'] as $address) {
            $this->assertTrue(SendableAddress::accepts($address), $address);
        }
    }

    public function test_addresses_that_exist_on_paper_only_are_refused(): void
    {
        foreach (['jörg@example.org', 'jorg@gmail', '"a b"@example.org', 'a@[127.0.0.1]', 'a@example.', 'a@.org', 'a@-x.org', 'a@b@example.org', "a@example.org\r\nBcc: b@example.org", '', "\xff@example.org"] as $address) {
            $this->assertFalse(SendableAddress::accepts($address), $address);
        }
    }
}
