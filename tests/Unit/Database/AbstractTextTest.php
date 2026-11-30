<?php

namespace Tests\Unit\Database;

use App\Database\Sources\AbstractText;
use App\Database\Sources\FoundWork;
use PHPUnit\Framework\TestCase;

/** R2-15: abstracts as plain text. */
class AbstractTextTest extends TestCase
{
    public function test_strips_jats_tags_and_the_abstract_heading(): void
    {
        $this->assertSame('Players reported stress & sleep. We followed them.', AbstractText::fromJats('<jats:title>Abstract</jats:title><jats:p>Players reported stress &amp; sleep.</jats:p><jats:p>We followed them.</jats:p>'));
        $this->assertNull(AbstractText::fromJats('  '));
        $this->assertNull(AbstractText::fromJats(null));
        $this->assertSame('Escaped bold stays text', AbstractText::fromJats('<jats:p>Escaped &lt;b&gt;bold&lt;/b&gt; stays text</jats:p>'));
    }

    public function test_rebuilds_openalex_inverted_index_in_order(): void
    {
        $this->assertSame('Esports is play and esports is work', AbstractText::fromInvertedIndex(['is' => [1, 5], 'Esports' => [0], 'play' => [2], 'and' => [3], 'esports' => [4], 'work' => [6]]));
        $this->assertNull(AbstractText::fromInvertedIndex(null));
        $this->assertSame('ok', AbstractText::fromInvertedIndex(['ok' => [0], 'bad' => ['x', -1]]));
        $this->assertSame('Esports matter. &', AbstractText::fromInvertedIndex(['<p>Esports' => [0], 'matter.</p>' => [1], '&amp;' => [2]]));
    }

    public function test_joins_labelled_pubmed_sections(): void
    {
        $xml = simplexml_load_string('<Abstract><AbstractText Label="BACKGROUND">Hands for <b>hours</b>.</AbstractText><AbstractText>Pain was common.</AbstractText></Abstract>');

        $this->assertSame('BACKGROUND: Hands for hours. Pain was common.', AbstractText::fromPubMed($xml));
        $this->assertNull(AbstractText::fromPubMed(null));
    }

    public function test_caps_length(): void
    {
        $this->assertSame(FoundWork::ABSTRACT_MAX, mb_strlen((string) AbstractText::fromJats('<p>'.str_repeat('é', 12000).'</p>')));
    }
}
