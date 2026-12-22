<?php

namespace Tests\Unit\Press;

use App\Press\FeedItem;
use App\Press\FeedParser;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/** R6-03: reading RSS 2.0 and Atom 1.0 from outside, and refusing everything else. */
class FeedParserTest extends TestCase
{
    private const HOST = 'press-a.example.org';

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2027-01-20 06:00:00 UTC');
    }

    private function fixture(string $name): string
    {
        return str_replace('{HOST}', self::HOST, (string) file_get_contents(__DIR__.'/../../fixtures/press/'.$name));
    }

    private function parse(string $body, ?array $hosts = null)
    {
        return (new FeedParser)->parse($body, $hosts ?? [self::HOST, 'www.'.self::HOST], $this->now);
    }

    public function test_rss_gives_title_link_date_and_first_category(): void
    {
        $result = $this->parse($this->fixture('rss.xml'));

        $this->assertNull($result->problem);
        $this->assertCount(3, $result->items);
        $first = $result->items[0];
        $this->assertSame('Invented league announces a new season', $first->title);
        $this->assertSame('https://press-a.example.org/news/new-season', $first->url);
        $this->assertSame('2027-01-19 10:00:00', $first->publishedAt->format('Y-m-d H:i:s'));
        $this->assertSame('Leagues', $first->category);
        $this->assertSame(hash('sha256', 'invented-guid-1'), $first->guidHash);
        $this->assertSame(hash('sha256', $first->url), $first->urlHash);
        $this->assertNull($result->items[1]->category);
        $this->assertSame('https://www.press-a.example.org/news/training-study', $result->items[1]->url);
    }

    public function test_atom_gives_the_alternate_link_and_term(): void
    {
        $result = $this->parse($this->fixture('atom.xml'));

        $this->assertNull($result->problem);
        $this->assertCount(2, $result->items);
        $this->assertSame('https://press-a.example.org/news/tournament-draw', $result->items[0]->url);
        $this->assertSame('Tournaments', $result->items[0]->category);
        $this->assertSame('2027-01-19 09:00:00', $result->items[0]->publishedAt->format('Y-m-d H:i:s'));
        $this->assertSame(hash('sha256', 'urn:invented:entry-1'), $result->items[0]->guidHash);
        // No "published": the "updated" time. A link without "rel" is the alternate link. The title is decoded once.
        $this->assertSame('2027-01-18 12:00:00', $result->items[1]->publishedAt->format('Y-m-d H:i:s'));
        $this->assertSame('https://press-a.example.org/news/rule-change', $result->items[1]->url);
        $this->assertSame('Invented rule change & its reasons', $result->items[1]->title);
    }

    public function test_billion_laughs_is_refused_before_libxml(): void
    {
        $before = memory_get_peak_usage(true);
        $started = microtime(true);

        $result = $this->parse($this->fixture('doctype-entities.xml'));

        $this->assertSame('not-a-feed', $result->problem);
        $this->assertSame([], $result->items);
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertLessThan(32 * 1024 * 1024, memory_get_peak_usage(true) - $before);
    }

    public function test_external_entity_is_refused_and_nothing_is_loaded(): void
    {
        $result = $this->parse($this->fixture('external-entity.xml'));

        $this->assertSame('not-a-feed', $result->problem);
        $this->assertSame([], $result->items);
    }

    /** The loader itself, without the text check in front of it: the document node check and the null entity loader are each a guard. */
    public function test_the_libxml_step_alone_refuses_a_doctype_and_loads_nothing(): void
    {
        $load = new \ReflectionMethod(FeedParser::class, 'load');
        $parser = new FeedParser;

        foreach (['external-entity.xml', 'doctype-entities.xml'] as $name) {
            $this->assertNull($load->invoke($parser, $this->fixture($name, 'press-a.example.org')), $name);
        }

        // An entity that points at a file never brings the file's text in, whatever the document check says.
        $secret = tempnam(sys_get_temp_dir(), 'ern-xxe');
        file_put_contents($secret, 'root:SECRET-FILE-TEXT');
        try {
            $feed = '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY e SYSTEM "file://'.$secret.'">]><rss version="2.0"><channel><item><title>&e;</title></item></channel></rss>';
            $xml = $load->invoke($parser, $feed);
            $this->assertNull($xml);
            $this->assertStringNotContainsString('SECRET-FILE-TEXT', (string) json_encode($xml));
        } finally {
            unlink($secret);
        }
        $this->assertSame([], libxml_get_errors());
    }

    public function test_a_lower_case_or_split_doctype_is_refused_too(): void
    {
        $feed = $this->fixture('rss.xml');
        foreach (['<!doctype rss>', '<!DocType rss>', '<!ENTITY x "y">', '<!ENTITY % p "q">'] as $tag) {
            $this->assertSame('not-a-feed', $this->parse(str_replace('<rss ', $tag."\n<rss ", $feed))->problem, $tag);
        }
    }

    public function test_utf16_and_utf7_doctype_tricks_are_refused(): void
    {
        $xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE rss [<!ENTITY a "b">]><rss version="2.0"><channel><item><title>x</title></item></channel></rss>';
        $this->assertSame('not-a-feed', $this->parse("\xFF\xFE".mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'))->problem);
        $this->assertSame('not-a-feed', $this->parse("\xFE\xFF".mb_convert_encoding($xml, 'UTF-16BE', 'UTF-8'))->problem);
        $this->assertSame('not-a-feed', $this->parse(mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'))->problem);
        $this->assertSame('not-a-feed', $this->parse(mb_convert_encoding($xml, 'UTF-32LE', 'UTF-8'))->problem);
        // Even a harmless UTF-16 or UTF-32 feed without a mark and without a declaration is refused (the NUL bytes are the sign).
        $plain = '<rss version="2.0"><channel><item><title>x</title><link>https://press-a.example.org/a</link></item></channel></rss>';
        $this->assertNull($this->parse($plain)->problem);
        $this->assertSame('not-a-feed', $this->parse(mb_convert_encoding($plain, 'UTF-16LE', 'UTF-8'))->problem);
        $this->assertSame('not-a-feed', $this->parse(mb_convert_encoding($plain, 'UTF-16BE', 'UTF-8'))->problem);
        $this->assertSame('not-a-feed', $this->parse($this->fixture('utf7.xml'))->problem);
        $this->assertSame('not-a-feed', $this->parse(str_replace('UTF-8', 'EBCDIC-US', $this->fixture('rss.xml')))->problem);
        // A byte that is not "<" in front of the document (EBCDIC and other tricks).
        $this->assertSame('not-a-feed', $this->parse("\x4C\x6F".$this->fixture('rss.xml'))->problem);
    }

    public function test_the_plain_encodings_are_accepted(): void
    {
        foreach (['ISO-8859-1', 'iso-8859-15', 'windows-1252', 'US-ASCII', 'utf-8'] as $encoding) {
            $body = str_replace('encoding="UTF-8"', "encoding='$encoding'", $this->fixture('rss.xml'));
            $this->assertNull($this->parse($body)->problem, $encoding);
        }
        // With a byte order mark in front.
        $this->assertNull($this->parse("\xEF\xBB\xBF".$this->fixture('rss.xml'))->problem);
    }

    public function test_rss_1_0_and_html_are_not_a_feed(): void
    {
        $this->assertSame('not-a-feed', $this->parse($this->fixture('rss-1.0.rdf'))->problem);
        $this->assertSame('not-a-feed', $this->parse('<html><body><p>Hello</p></body></html>')->problem);
        $this->assertSame('not-a-feed', $this->parse('Hello, not even XML')->problem);
        $this->assertSame('not-a-feed', $this->parse('')->problem);
        $this->assertSame('not-a-feed', $this->parse('<rss version="2.0"><channel><item></channel>')->problem);
        $this->assertSame('not-a-feed', $this->parse(str_replace('version="2.0"', 'version="0.91"', $this->fixture('rss.xml')))->problem);
        $this->assertSame('not-a-feed', $this->parse(str_replace('http://www.w3.org/2005/Atom', 'http://example.org/other', $this->fixture('atom.xml')))->problem);
    }

    public function test_http_javascript_data_relative_and_other_host_links_are_skipped(): void
    {
        $result = $this->parse($this->fixture('rss-hostile.xml'));

        $urls = array_map(fn (FeedItem $i) => $i->url, $result->items);
        $this->assertSame([
            'https://press-a.example.org/news/script-title',
            'https://press-a.example.org/news/double-encoded',
            'https://press-a.example.org/news/good',
        ], $urls);
        $this->assertSame(6, $result->skipped['link']);
    }

    public function test_www_variants_of_both_hosts_are_allowed(): void
    {
        $feed = str_replace('https://press-a.example.org/news/good', 'https://www.press-a.example.org/news/good', $this->fixture('rss-hostile.xml'));
        $result = $this->parse($feed, ['press-a.example.org', 'www.press-a.example.org']);
        $this->assertContains('https://www.press-a.example.org/news/good', array_map(fn (FeedItem $i) => $i->url, $result->items));

        // The same feed with only the other host listed: the www link is not allowed.
        $result = $this->parse($feed, ['press-a.example.org']);
        $this->assertNotContains('https://www.press-a.example.org/news/good', array_map(fn (FeedItem $i) => $i->url, $result->items));
    }

    public function test_script_title_is_stored_as_plain_text(): void
    {
        $result = $this->parse($this->fixture('rss-hostile.xml'));

        $this->assertSame('alert(1)Final', $result->items[0]->title);
        // Decoded once only: the second layer stays as the text it is.
        $this->assertSame('<b>Bold', $result->items[1]->title);
    }

    public function test_control_and_bidi_characters_are_removed_and_lengths_cut(): void
    {
        $title = "Tab\there \u{202E}reversed\u{202C}\u{2066}iso\u{2069} nul\u{0085}y   spaced\n\nout\u{00A0}end";
        $feed = '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0"><channel><item><title>'.htmlspecialchars($title, ENT_XML1).'</title>'
            .'<link>https://press-a.example.org/a</link><guid>c-1</guid><category>'.str_repeat('é', 60).'</category></item>'
            .'<item><title>'.str_repeat('Ü', 400).'</title><link>https://press-a.example.org/b</link><guid>c-2</guid></item></channel></rss>';

        $result = $this->parse($feed);

        $this->assertSame('Tab here reversediso nul y spaced out end', $result->items[0]->title);
        $this->assertSame(40, mb_strlen((string) $result->items[0]->category));
        $this->assertSame(300, mb_strlen($result->items[1]->title));
        // Zero-width and direction marks, the Arabic letter mark and the byte order mark inside a text are removed too.
        $this->assertSame('abcdefgh', FeedParser::plainText("a\u{061C}b\u{200B}c\u{200C}d\u{200D}e\u{200E}f\u{200F}g\u{FEFF}h", 300));
        // Other control characters (not allowed in XML, so tested on the cleaning step itself).
        $this->assertSame('ab c', FeedParser::plainText("a\x01b\x7F \x00c", 300));
        // Invalid UTF-8 is replaced and never breaks the string.
        $this->assertTrue(mb_check_encoding(FeedParser::plainText("bad \xC3\x28 bytes", 300), 'UTF-8'));
    }

    public function test_description_content_media_enclosure_and_author_are_never_read(): void
    {
        $result = $this->parse($this->fixture('rss.xml'));
        $atom = $this->parse($this->fixture('atom.xml'));

        // The result holds only these six properties (five values and the hash of the id).
        $this->assertSame(['title', 'url', 'publishedAt', 'category', 'guidHash', 'urlHash'], array_keys(get_object_vars($result->items[0])));
        $dump = json_encode([$result->items, $atom->items]);
        foreach (['MARKER-DESCRIPTION', 'MARKER-CONTENT', 'marker-media', 'marker-enclosure', 'marker-author', 'MARKER-CREATOR', 'MARKER-SUMMARY', 'MARKER-ATOM-AUTHOR', 'Marker label', 'Second category'] as $marker) {
            $this->assertStringNotContainsString($marker, (string) $dump);
        }
    }

    public function test_future_and_unreadable_dates_take_the_fetch_time(): void
    {
        $result = $this->parse($this->fixture('rss-old-and-future.xml'));

        $byTitle = [];
        foreach ($result->items as $item) {
            $byTitle[$item->title] = $item->publishedAt->format('Y-m-d H:i:s');
        }
        // The fixture's "far in the future" date is the 1st of January: the clock of this test is 20 January, so the item is old (19 days).
        $this->assertArrayNotHasKey('Far in the future', $byTitle);
        $this->assertSame('2027-01-20 06:00:00', $byTitle['Unreadable date']);
        $this->assertSame('2027-01-20 06:00:00', $byTitle['No date']);

        $future = '<rss version="2.0"><channel><item><title>Ahead</title><link>https://press-a.example.org/ahead</link><pubDate>Sat, 30 Jan 2027 10:00:00 +0000</pubDate></item>'
            .'<item><title>Tomorrow ok</title><link>https://press-a.example.org/ok</link><pubDate>Wed, 20 Jan 2027 20:00:00 +0000</pubDate></item></channel></rss>';
        $result = $this->parse($future);
        $this->assertSame('2027-01-20 06:00:00', $result->items[0]->publishedAt->format('Y-m-d H:i:s'));
        // Less than one day ahead is kept as it is.
        $this->assertSame('2027-01-20 20:00:00', $result->items[1]->publishedAt->format('Y-m-d H:i:s'));
    }

    public function test_older_than_14_days_is_skipped(): void
    {
        $result = $this->parse($this->fixture('rss-old-and-future.xml'));

        $titles = array_map(fn (FeedItem $i) => $i->title, $result->items);
        $this->assertContains('Thirteen days old', $titles);
        $this->assertNotContains('Fifteen days old', $titles);
        $this->assertSame(2, $result->skipped['old']);
        $this->assertNull($result->problem);
    }

    public function test_a_feed_with_only_old_items_is_a_success_with_nothing_new(): void
    {
        $old = '<rss version="2.0"><channel><item><title>Old</title><link>https://press-a.example.org/old</link><pubDate>Tue, 05 Jan 2027 10:00:00 +0000</pubDate></item></channel></rss>';

        $result = $this->parse($old);

        $this->assertNull($result->problem);
        $this->assertSame([], $result->items);
        $this->assertSame(1, $result->skippedCount());
    }

    public function test_all_links_refused_is_links_refused(): void
    {
        $feed = '<rss version="2.0"><channel><item><title>One</title><link>https://elsewhere.example.net/a</link></item><item><title>Two</title><link>http://press-a.example.org/b</link></item></channel></rss>';

        $this->assertSame('links-refused', $this->parse($feed)->problem);
    }

    public function test_an_empty_channel_is_no_items(): void
    {
        $this->assertSame('no-items', $this->parse($this->fixture('empty-channel.xml'))->problem);
        // Items without a title and nothing refused for a link: also no items.
        $untitled = '<rss version="2.0"><channel><item><title>  </title><link>https://press-a.example.org/a</link></item></channel></rss>';
        $this->assertSame('no-items', $this->parse($untitled)->problem);
    }

    public function test_at_most_200_items_are_looked_at(): void
    {
        $items = '';
        for ($i = 1; $i <= 260; $i++) {
            $items .= "<item><title>Item $i</title><link>https://press-a.example.org/n/$i</link><guid>g$i</guid></item>";
        }

        $result = $this->parse('<rss version="2.0"><channel>'.$items.'</channel></rss>');

        $this->assertCount(200, $result->items);
        $this->assertSame('Item 200', $result->items[199]->title);
    }

    public function test_the_loader_and_error_settings_are_put_back(): void
    {
        libxml_use_internal_errors(false);
        $this->parse($this->fixture('rss.xml'));
        $this->assertFalse(libxml_use_internal_errors());
        // A broken feed leaves no libxml error behind that a later parse could read.
        $this->parse('<rss><channel>');
        $this->assertSame([], libxml_get_errors());
    }

    public function test_a_less_than_sign_does_not_cut_a_headline(): void
    {
        $this->assertSame('Growth <5% in esports', FeedParser::plainText('Growth <5% in <b class=x>esports</b>', 300));
        $this->assertSame('Growth alert(1)', FeedParser::plainText('Growth <img src=x onerror=alert(1)><script>alert(1)</script>', 300));
    }
}
