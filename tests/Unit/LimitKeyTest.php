<?php

namespace Tests\Unit;

use App\Support\LimitKey;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The one way to build a limit key (R1-37). */
class LimitKeyTest extends TestCase
{
    public function test_a_key_is_the_purpose_and_a_keyed_hash(): void
    {
        $key = LimitKey::for('join-ip', '203.0.113.7');

        $this->assertMatchesRegularExpression('/^join-ip\|[0-9a-f]{64}$/', $key);
        $this->assertSame($key, LimitKey::for('join-ip', '203.0.113.7'));
        $this->assertNotSame($key, LimitKey::for('join-ip', '203.0.113.8'));
        $this->assertNotSame($key, LimitKey::for('reset-ip', '203.0.113.7'));
    }

    public function test_hash_is_64_hex_and_depends_on_purpose_parts_and_key(): void
    {
        $hash = LimitKey::hash('team-sign-in', '203.0.113.7');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
        $this->assertSame($hash, LimitKey::hash('team-sign-in', '203.0.113.7'));
        $this->assertNotSame($hash, LimitKey::hash('team-sign-in', '203.0.113.8'));
        $this->assertNotSame($hash, LimitKey::hash('other-purpose', '203.0.113.7'));
        // The stored value never equals the hash part of a limit key.
        $this->assertNotSame($hash, substr(LimitKey::for('team-sign-in', '203.0.113.7'), strlen('team-sign-in|')));

        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);
        $this->assertNotSame($hash, LimitKey::hash('team-sign-in', '203.0.113.7'));
    }

    public function test_limit_keys_depend_on_the_app_key(): void
    {
        $before = LimitKey::for('join-ip', '203.0.113.7');
        config(['app.key' => 'base64:'.base64_encode(str_repeat('b', 32))]);

        $this->assertNotSame($before, LimitKey::for('join-ip', '203.0.113.7'));
    }

    public function test_parts_cannot_be_shifted_into_each_other(): void
    {
        $this->assertNotSame(LimitKey::for('x', 'ab', 'c'), LimitKey::for('x', 'a', 'bc'));
    }

    /** @return array<string, array{string, string}> */
    public static function networks(): array
    {
        return [
            'IPv4' => ['203.0.113.7', '203.0.113.7'],
            'IPv4 written as IPv6' => ['::ffff:203.0.113.7', '203.0.113.7'],
            'IPv6 /64' => ['2001:db8:1:2::7', '20010db800010002::/64'],
            'same IPv6 /64' => ['2001:db8:1:2:aaaa:bbbb:cccc:dddd', '20010db800010002::/64'],
        ];
    }

    #[DataProvider('networks')]
    public function test_the_network_is_the_address_or_the_ipv6_block(string $address, string $expected): void
    {
        $request = Request::create('/', 'GET', server: ['REMOTE_ADDR' => $address]);

        $this->assertSame($expected, LimitKey::network($request));
        $this->assertSame($address, LimitKey::address($request));
    }

    public function test_an_e_mail_address_has_one_spelling(): void
    {
        $this->assertSame('nora.test@example.test', LimitKey::email('  Nora.Test@Example.TEST '));
        $this->assertSame('', LimitKey::email(['forged']));
    }
}
