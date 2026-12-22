<?php

namespace App\Press;

use App\Support\PlainText;
use Carbon\CarbonImmutable;
use SimpleXMLElement;
use Throwable;

/**
 * Reads RSS 2.0 and Atom 1.0 with PHP's own SimpleXML (R6-03). A feed comes from outside, so the rules are strict:
 *  - Before libxml sees the body: no NUL byte (UTF-16 and UTF-32), a start that is not "<" (after an optional UTF-8 mark and white
 *    space), only a few plain encodings (UTF-7 can hide a DOCTYPE), and no `<!DOCTYPE` or `<!ENTITY` anywhere. So no entity is ever expanded.
 *  - libxml: no network (LIBXML_NONET), never NOENT, DTDLOAD, DTDATTR or HUGE, no external entity loader, errors kept inside and never read.
 *    After the load the document must have no doctype node (a second guard).
 *  - Per item only five values are read (title, link, id, date, first category). Description, content, media, enclosure and author are never touched.
 *  - Text is plain text. A link must pass FeedAddress::check and be on one of the source's own hosts.
 */
class FeedParser
{
    public const MAX_ITEMS_LOOKED_AT = 200;

    public const OLDEST_DAYS = 14;

    public const TITLE_LENGTH = 300;

    public const CATEGORY_LENGTH = 40;

    private const ATOM = 'http://www.w3.org/2005/Atom';

    private const ENCODINGS = ['utf-8', 'us-ascii', 'iso-8859-1', 'iso-8859-15', 'windows-1252'];

    /** @param list<string> $allowedHosts the hosts a headline may link to (lower case) */
    public function parse(string $body, array $allowedHosts, CarbonImmutable $now): ParseResult
    {
        if (! $this->looksLikePlainXml($body)) {
            return ParseResult::problem('not-a-feed');
        }

        $xml = $this->load($body);
        if ($xml === null) {
            return ParseResult::problem('not-a-feed');
        }

        $nodes = $this->itemNodes($xml);
        if ($nodes === null) {
            return ParseResult::problem('not-a-feed');
        }
        if ($nodes === []) {
            return ParseResult::problem('no-items');
        }

        $items = [];
        $skipped = ['untitled' => 0, 'link' => 0, 'old' => 0];
        $atom = $xml->getName() === 'feed';
        foreach (array_slice($nodes, 0, self::MAX_ITEMS_LOOKED_AT) as $node) {
            $values = $atom ? $this->atomValues($node) : $this->rssValues($node);

            $title = self::plainText($values['title'], self::TITLE_LENGTH);
            if ($title === '') {
                $skipped['untitled']++;

                continue;
            }
            $link = $this->acceptedLink($values['link'], $allowedHosts);
            if ($link === null) {
                $skipped['link']++;

                continue;
            }
            $published = $this->date($values['date'], $now);
            if ($published < $now->subDays(self::OLDEST_DAYS)) {
                $skipped['old']++;

                continue;
            }
            $category = self::plainText($values['category'], self::CATEGORY_LENGTH);
            $id = trim($values['id']) !== '' ? trim($values['id']) : $link;

            $items[] = new FeedItem($title, $link, $published, $category === '' ? null : $category, hash('sha256', $id), hash('sha256', $link));
        }

        $skipped = array_filter($skipped);
        if ($items === [] && ($skipped['old'] ?? 0) === 0) {
            return ParseResult::problem(($skipped['link'] ?? 0) > 0 ? 'links-refused' : 'no-items');
        }

        return new ParseResult($items, $skipped, null);
    }

    /** Plain text: tags removed, entities decoded once, bad UTF-8 and control characters removed, white space folded, cut. */
    public static function plainText(string $text, int $length): string
    {
        $text = PlainText::withoutTags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = mb_scrub($text, 'UTF-8');
        $text = preg_replace('/[\t\n\r\f\v]+/u', ' ', $text) ?? '';
        $text = preg_replace('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{061C}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $length, 'UTF-8');
    }

    private function looksLikePlainXml(string $body): bool
    {
        if (str_contains($body, "\0")) {
            return false;
        }
        if (preg_match('/\A(?:\xEF\xBB\xBF)?\s*</', $body) !== 1) {
            return false;
        }
        if (preg_match('/\A(?:\xEF\xBB\xBF)?\s*<\?xml\b(.*?)\?>/s', $body, $declaration) === 1
            && preg_match('/encoding\s*=\s*(["\'])(.*?)\1/is', $declaration[1], $encoding) === 1
            && ! in_array(strtolower(trim($encoding[2])), self::ENCODINGS, true)) {
            return false;
        }

        return stripos($body, '<!doctype') === false && stripos($body, '<!entity') === false;
    }

    private function load(string $body): ?SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        libxml_set_external_entity_loader(static fn () => null);
        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                return null;
            }
            $dom = dom_import_simplexml($xml);
            if ($dom === null || $dom->ownerDocument === null || $dom->ownerDocument->doctype !== null) {
                return null;
            }

            return $xml;
        } catch (Throwable) {
            return null;
        } finally {
            libxml_clear_errors();
            libxml_set_external_entity_loader(null);
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<SimpleXMLElement>|null null when the root is not RSS 2.0 or Atom 1.0 */
    private function itemNodes(SimpleXMLElement $xml): ?array
    {
        $dom = dom_import_simplexml($xml);
        $nodes = [];
        if ($xml->getName() === 'rss' && (string) $xml['version'] === '2.0' && ($dom->namespaceURI ?? '') === '') {
            foreach ($xml->channel as $channel) {
                foreach ($channel->item as $item) {
                    $nodes[] = $item;
                }
            }

            return $nodes;
        }
        if ($xml->getName() === 'feed' && $dom->namespaceURI === self::ATOM) {
            foreach ($xml->children(self::ATOM)->entry as $entry) {
                $nodes[] = $entry;
            }

            return $nodes;
        }

        return null;
    }

    /** @return array{title: string, link: string, id: string, date: string, category: string} */
    private function rssValues(SimpleXMLElement $item): array
    {
        $date = trim((string) $item->pubDate);

        return [
            'title' => (string) $item->title,
            'link' => trim((string) $item->link),
            'id' => (string) $item->guid,
            'date' => $date,
            'category' => (string) $item->category[0],
        ];
    }

    /** @return array{title: string, link: string, id: string, date: string, category: string} */
    private function atomValues(SimpleXMLElement $entry): array
    {
        $e = $entry->children(self::ATOM);
        $link = '';
        foreach ($e->link as $candidate) {
            $rel = trim(self::attribute($candidate, 'rel'));
            if ($rel === '' || $rel === 'alternate') {
                $link = trim(self::attribute($candidate, 'href'));
                break;
            }
        }
        $date = trim((string) $e->published);
        if ($date === '') {
            $date = trim((string) $e->updated);
        }
        $category = '';
        foreach ($e->category as $candidate) {
            $category = self::attribute($candidate, 'term');
            break;
        }

        return ['title' => (string) $e->title, 'link' => $link, 'id' => (string) $e->id, 'date' => $date, 'category' => $category];
    }

    /** An attribute without a namespace. (After children($namespace), SimpleXML's own ['name'] looks in that namespace and finds nothing.) */
    private static function attribute(SimpleXMLElement $element, string $name): string
    {
        $dom = dom_import_simplexml($element);

        return $dom === null ? '' : $dom->getAttribute($name);
    }

    /** @param list<string> $allowedHosts */
    private function acceptedLink(string $link, array $allowedHosts): ?string
    {
        $link = trim($link);
        if ($link === '' || FeedAddress::check($link) !== null) {
            return null;
        }
        if (! in_array(FeedAddress::host($link), $allowedHosts, true)) {
            return null;
        }

        return FeedAddress::normalize($link);
    }

    /** The item's own time, or the fetch time when it is missing, unreadable or more than a day ahead. */
    private function date(string $text, CarbonImmutable $now): CarbonImmutable
    {
        if ($text === '' || strlen($text) > 64) {
            return $now;
        }
        try {
            $date = CarbonImmutable::parse($text, 'UTC')->utc();
        } catch (Throwable) {
            return $now;
        }

        return $date > $now->addDay() ? $now : $date;
    }
}
