<?php

namespace App\Database\Sources;

use Carbon\CarbonImmutable;
use Generator;
use SimpleXMLElement;

/**
 * PubMed through NCBI's E-utilities (R2-15): one search for the ids, then the records in batches
 * of 100. NCBI allows 3 requests a second, 10 with a key; tool and email go along every time.
 */
class PubMed extends Source
{
    public const SEARCH = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/esearch.fcgi';

    public const FETCH = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils/efetch.fcgi';

    /** Records of these kinds are not research to list. */
    private const SKIP_KINDS = ['Preprint', 'Published Erratum', 'Retraction Notice', 'Retraction of Publication', 'Expression of Concern'];

    /** PubMed's three-letter languages and the database's two-letter ones. */
    private const LANGUAGES = [
        'eng' => 'en', 'ger' => 'de', 'fre' => 'fr', 'spa' => 'es', 'ita' => 'it', 'por' => 'pt', 'dut' => 'nl',
        'swe' => 'sv', 'nor' => 'no', 'dan' => 'da', 'fin' => 'fi', 'pol' => 'pl', 'tur' => 'tr', 'rus' => 'ru',
        'chi' => 'zh', 'jpn' => 'ja', 'kor' => 'ko', 'ind' => 'id', 'gre' => 'el', 'hrv' => 'hr', 'scr' => 'hr',
        'ara' => 'ar', 'aze' => 'az', 'bul' => 'bg', 'ben' => 'bn', 'bos' => 'bs', 'cat' => 'ca',
        'cze' => 'cs', 'est' => 'et', 'baq' => 'eu', 'per' => 'fa', 'glg' => 'gl', 'heb' => 'he', 'hin' => 'hi',
        'hun' => 'hu', 'ice' => 'is', 'geo' => 'ka', 'kaz' => 'kk', 'lit' => 'lt', 'lav' => 'lv',
        'mac' => 'mk', 'mon' => 'mn', 'may' => 'ms', 'rum' => 'ro', 'slo' => 'sk', 'slv' => 'sl', 'alb' => 'sq',
        'srp' => 'sr', 'scc' => 'sr', 'tha' => 'th', 'ukr' => 'uk', 'uzb' => 'uz', 'urd' => 'ur', 'tam' => 'ta', 'vie' => 'vi',
    ];

    public function name(): string
    {
        return 'PubMed';
    }

    protected function paceMs(): int
    {
        return $this->key() === null ? 350 : 110;
    }

    private function key(): ?string
    {
        $key = config('services.sources.ncbi_key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /** @return array<string, string> */
    private function identity(): array
    {
        return array_filter(['tool' => 'ern-platform', 'email' => $this->contact(), 'api_key' => $this->key()], fn ($value) => $value !== null);
    }

    /** @return Generator<int, FoundWork> */
    public function findSince(CarbonImmutable $from, array $terms): Generator
    {
        $this->ensureConfigured();
        $terms = $this->cleanTerms($terms);
        if ($terms === []) {
            return;
        }

        $term = '('.implode(' OR ', array_map(fn ($t) => (str_contains($t, ' ') ? '"'.$t.'"' : $t).'[tiab]', $terms)).')';
        $data = $this->json($this->get(self::SEARCH, [
            'db' => 'pubmed',
            'term' => $term,
            'datetype' => 'edat',
            'mindate' => $from->format('Y/m/d'),
            'maxdate' => CarbonImmutable::now()->format('Y/m/d'),
            'retmax' => self::MAX_PAGES * self::PAGE_SIZE,
            'retmode' => 'json',
        ] + $this->identity()));

        $ids = $data['esearchresult']['idlist'] ?? null;
        if (! is_array($ids)) {
            throw SourceError::unreadable($this->name());
        }
        $ids = array_values(array_filter(array_map(fn ($id) => self::str($id), $ids), 'ctype_digit'));

        foreach (array_slice(array_chunk($ids, self::PAGE_SIZE), 0, self::MAX_PAGES) as $batch) {
            $xml = $this->xml($this->get(self::FETCH, ['db' => 'pubmed', 'id' => implode(',', $batch), 'retmode' => 'xml'] + $this->identity())->body());
            foreach ($xml->PubmedArticle as $article) {
                if ($work = $this->map($article)) {
                    yield $work;
                }
            }
        }
    }

    /** @throws SourceError */
    private function xml(string $body): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: never load anything from the network. External entities stay off (PHP 8).
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false || $xml->getName() !== 'PubmedArticleSet') {
            throw SourceError::unreadable($this->name());
        }

        return $xml;
    }

    private function map(SimpleXMLElement $record): ?FoundWork
    {
        $citation = $record->MedlineCitation;
        $article = $citation->Article;
        if (! $article->count()) {
            return null;
        }

        foreach ($article->PublicationTypeList->PublicationType ?? [] as $kind) {
            if (in_array(trim((string) $kind), self::SKIP_KINDS, true)) {
                return null;
            }
        }

        $pmid = trim((string) $citation->PMID);
        $title = AbstractText::text($article->ArticleTitle);
        // A translated title stands in brackets: "[Esports and health]."
        $title = (string) preg_replace(['/^\[(.*)\]\.?$/u', '/\.$/u'], ['$1', ''], $title);

        $people = [];
        foreach ($article->AuthorList->Author ?? [] as $author) {
            $collective = AbstractText::text($author->CollectiveName);
            if ($collective !== '') {
                $people[] = [$collective, null];
            } elseif (($family = trim((string) $author->LastName)) !== '') {
                $initials = trim((string) $author->Initials);
                $people[] = [$family, $initials !== '' ? $initials : trim((string) $author->ForeName)];
            }
        }
        $authors = AuthorLine::format($people);

        $issue = $article->Journal->JournalIssue;
        $year = (int) $issue->PubDate->Year;
        if ($year === 0 && preg_match('/\b(19|20)\d{2}\b/', (string) $issue->PubDate->MedlineDate, $match)) {
            $year = (int) $match[0];
        }

        if (! ctype_digit($pmid) || $title === '' || $year < 1900 || $authors === '') {
            return null;
        }

        $doi = null;
        $openAccess = false;
        foreach ($record->PubmedData->ArticleIdList->ArticleId ?? [] as $id) {
            $kind = (string) $id['IdType'];
            if ($kind === 'doi') {
                $doi = trim((string) $id);
            } elseif ($kind === 'pmc') {
                $openAccess = true;
            }
        }

        $volume = trim((string) $issue->Volume);
        $number = trim((string) $issue->Issue);
        // An article number, never a DOI (ELocationID can be either; the DOI is kept on its own).
        $location = $article->xpath('ELocationID[@EIdType="pii"]')[0] ?? null;
        $pages = trim((string) $article->Pagination->MedlinePgn) ?: trim((string) $location);
        $parts = [AbstractText::text($article->Journal->Title)];
        if ($volume !== '') {
            $parts[] = $volume.($number !== '' ? '('.$number.')' : '');
        }
        $parts[] = $pages;

        return new FoundWork(
            source: 'pubmed',
            sourceId: $pmid,
            doi: $doi,
            type: 'article',
            title: $title,
            authors: $authors,
            year: $year,
            venue: implode(', ', array_filter($parts, fn ($part) => $part !== '')),
            language: self::LANGUAGES[trim((string) $article->Language)] ?? null,
            openAccess: $openAccess,
            url: 'https://pubmed.ncbi.nlm.nih.gov/'.$pmid.'/',
            abstract: AbstractText::fromPubMed($article->Abstract->count() ? $article->Abstract : null),
        );
    }
}
