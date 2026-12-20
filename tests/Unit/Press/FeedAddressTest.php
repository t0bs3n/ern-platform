<?php

namespace Tests\Unit\Press;

use App\Press\FeedAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R6-02: the rules for a press address. Pure string checks; the class makes no lookup and no request. */
class FeedAddressTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://esportsresearch.net']);
    }

    /** @return array<string, array{string, string}> the address and the exact sentence */
    public static function refused(): array
    {
        $long = 'https://press-one.example.org/'.str_repeat('a', 2019);

        return [
            'http' => ['http://press-one.example.org/feed', FeedAddress::NOT_HTTPS],
            'ftp' => ['ftp://press-one.example.org/feed', FeedAddress::NOT_HTTPS],
            'no scheme' => ['press-one.example.org/feed', FeedAddress::NOT_HTTPS],
            'one slash' => ['https:/x.org', FeedAddress::NOT_HTTPS],
            'user' => ['https://user@press-one.example.org/feed', FeedAddress::USER],
            'user and password' => ['https://user:pw@press-one.example.org/', FeedAddress::USER],
            'backslash' => ['https://a.org\\@b.org', FeedAddress::NOT_PLAIN],
            'port 8443' => ['https://press-one.example.org:8443/', FeedAddress::PORT],
            'port 80' => ['https://press-one.example.org:80/feed', FeedAddress::PORT],
            'port 0443' => ['https://press-one.example.org:0443/', FeedAddress::PORT],
            'empty port' => ['https://press-one.example.org:/', FeedAddress::PORT],
            'loopback' => ['https://127.0.0.1/', FeedAddress::IP],
            'short loopback' => ['https://127.1/', FeedAddress::IP],
            'decimal' => ['https://2130706433/', FeedAddress::IP],
            'hex' => ['https://0x7f000001/', FeedAddress::IP],
            'dotted hex' => ['https://0x7f.0.0.1/', FeedAddress::IP],
            'octal' => ['https://017700000001/', FeedAddress::IP],
            'v6 loopback' => ['https://[::1]/', FeedAddress::IP],
            'v6 private' => ['https://[fd00::1]/', FeedAddress::IP],
            'metadata address' => ['https://169.254.169.254/latest', FeedAddress::IP],
            'localhost' => ['https://localhost/', FeedAddress::LOCAL],
            'localhost with a dot' => ['https://LOCALHOST./', FeedAddress::LOCAL],
            '.local' => ['https://printer.local/', FeedAddress::LOCAL],
            '.localhost' => ['https://x.localhost/', FeedAddress::LOCAL],
            '.internal' => ['https://x.internal/', FeedAddress::LOCAL],
            '.lan' => ['https://x.lan/', FeedAddress::LOCAL],
            '.home.arpa' => ['https://router.home.arpa/', FeedAddress::LOCAL],
            '.test' => ['https://x.test/', FeedAddress::LOCAL],
            '.example' => ['https://x.example/', FeedAddress::LOCAL],
            '.invalid' => ['https://x.invalid/', FeedAddress::LOCAL],
            '.internal with a dot' => ['https://x.internal./', FeedAddress::NOT_HOST],
            'no dot' => ['https://intranet/feed', FeedAddress::NOT_HOST],
            'no host' => ['https:///feed', FeedAddress::NOT_HOST],
            'punycode' => ['https://xn--e1afmkfd.org/', FeedAddress::NOT_HOST],
            'number as last label' => ['https://press.org1/', FeedAddress::NOT_HOST],
            'non-ASCII' => ['https://presse-ü.example.org/', FeedAddress::NOT_PLAIN],
            'space' => ['https://press-one.example.org/a feed', FeedAddress::NOT_PLAIN],
            'tab' => ["https://press-one.example.org/\tfeed", FeedAddress::NOT_PLAIN],
            'empty' => ['', FeedAddress::NOT_PLAIN],
            'own host' => ['https://esportsresearch.net/feed', FeedAddress::OWN],
            'own host with www in capitals' => ['https://WWW.esportsresearch.net/', FeedAddress::OWN],
            'a host of the same server' => ['https://next.esportsresearch.net/feed.xml', FeedAddress::OWN],
            'too long' => [$long.'a', FeedAddress::TOO_LONG],
        ];
    }

    #[DataProvider('refused')]
    public function test_each_refused_form_answers_with_its_own_sentence(string $url, string $sentence): void
    {
        $this->assertSame($sentence, FeedAddress::check($url));
    }

    public function test_the_longest_allowed_address_passes_and_one_more_character_does_not(): void
    {
        $url = 'https://press-one.example.org/'.str_repeat('a', 2018);

        $this->assertSame(2048, strlen($url));
        $this->assertNull(FeedAddress::check($url));
        $this->assertSame(FeedAddress::TOO_LONG, FeedAddress::check($url.'a'));
    }

    /** @return array<string, array{string}> */
    public static function accepted(): array
    {
        return [
            'plain' => ['https://press-one.example.org/feed'],
            'capitals and the usual port' => ['https://Press-One.EXAMPLE.org:443/feed?x=1#top'],
            'www' => ['https://www.press-two.example.org'],
            'a name that only ends like ours' => ['https://notesportsresearch.net/feed'],
            'a longer name that holds ours' => ['https://esportsresearch.net.example.org/feed'],
            'a path with at-sign' => ['https://press-one.example.org/@feed'],
            'an at-sign in the query is not a user part' => ['https://press-one.example.org?to=@evil.org'],
        ];
    }

    #[DataProvider('accepted')]
    public function test_a_public_https_address_passes(string $url): void
    {
        $this->assertNull(FeedAddress::check($url));
    }

    public function test_normalizing_makes_the_same_feed_one_address(): void
    {
        $this->assertSame('https://press-one.example.org/feed?x=1', FeedAddress::normalize('https://Press-One.EXAMPLE.org:443/feed?x=1#top'));
        $this->assertSame(FeedAddress::normalize('https://press-one.example.org/feed'), FeedAddress::normalize('HTTPS://PRESS-ONE.example.org:443/feed#x'));
        $this->assertSame('https://press-one.example.org/', FeedAddress::normalize('https://press-one.example.org#top'));
        $this->assertSame('https://press-one.example.org/', FeedAddress::normalize('https://press-one.example.org'));
        $this->assertSame('https://press-one.example.org/?x=1', FeedAddress::normalize('https://Press-One.example.org:443?x=1'));
        $this->assertSame(FeedAddress::normalize('https://a.example.org'), FeedAddress::normalize('https://A.example.org/'));
        $this->assertSame('https://press-one.example.org/Feed?A=b', FeedAddress::normalize('https://press-one.example.org/Feed?A=b'));
    }

    public function test_the_host_is_lower_case_without_the_port(): void
    {
        $this->assertSame('press-one.example.org', FeedAddress::host('https://Press-One.example.org:443/feed'));
        $this->assertSame('www.press-two.example.org', FeedAddress::host('https://www.press-two.example.org'));
        $this->assertSame('', FeedAddress::host('not an address'));
    }

    public function test_without_a_host_in_the_platform_address_the_own_host_rule_is_skipped(): void
    {
        config(['app.url' => '']);

        $this->assertNull(FeedAddress::check('https://esportsresearch.net/feed'));
    }

    public function test_the_class_makes_no_name_lookup_and_no_request(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3).'/app/Press/FeedAddress.php');

        foreach (['gethostbyname', 'dns_get_record', 'checkdnsrr', 'getmxrr', 'fsockopen', 'curl_', 'file_get_contents', 'Http::', 'Facades\\Http'] as $word) {
            $this->assertStringNotContainsString($word, $source);
        }
    }
}
