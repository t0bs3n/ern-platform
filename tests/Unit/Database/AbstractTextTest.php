<?php

namespace Tests\Unit\Database;

use App\Database\Sources\AbstractText;
use App\Database\Sources\FoundWork;
use App\Support\PlainText;
use PHPUnit\Framework\TestCase;

/** R2-15: abstracts as plain text. */
class AbstractTextTest extends TestCase
{
    public function test_strips_jats_tags_and_the_abstract_heading(): void
    {
        $this->assertSame('Players reported stress & sleep. We followed them.', AbstractText::abstractFromJats('<jats:title>Abstract</jats:title><jats:p>Players reported stress &amp; sleep.</jats:p><jats:p>We followed them.</jats:p>'));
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

    public function test_a_less_than_sign_does_not_cut_the_text(): void
    {
        $this->assertSame('Players were faster (p<0.05). Training helps.', AbstractText::fromJats('<jats:p>Players were faster (p&lt;0.05). Training helps.</jats:p>'));
        $this->assertSame('It held ( p <.001) for all.', AbstractText::fromJats('<jats:p>It held (<jats:italic> p</jats:italic>&lt;.001) for all.</jats:p>'));
        $this->assertSame('Players (n<30) were fast', AbstractText::fromInvertedIndex(['Players' => [0], '(n<30)' => [1], 'were' => [2], 'fast' => [3]]));
        $this->assertSame('For n<N we found M=3.2 and SD=1.1. And r>0.5 held.', AbstractText::fromJats('<jats:p>For n&lt;N we found M=3.2 and SD=1.1. And r&gt;0.5 held.</jats:p>'));
        $this->assertSame('Line break', AbstractText::fromJats('<jats:p>Line <br/><a href="https://example.org">break</a></jats:p>'));
        $this->assertSame('Before after', AbstractText::fromJats('<jats:p>Before <!-- a > b -->after</jats:p>'));
        $this->assertSame('No alert(1) here', AbstractText::fromJats('<jats:p>No &lt;script src="x"&gt;alert(1)&lt;/script&gt; here</jats:p>'));
    }

    public function test_every_way_to_write_a_tag_is_taken_out_and_no_sentence(): void
    {
        foreach (['<video controls>', '<script async src="x">', '<svg/onload=alert(1)>', '<img src="x"onerror=alert(1)>', '<a href=http://e.example/?a=b>', '<IMG SRC=x>', '</p>', '<br/>', '<h2 class=a>',
            '<jats:sec sec-type="intro">', '<mml:mi>', '<b/onclick=alert(1)>'] as $tag) {
            $this->assertSame('one two', PlainText::withoutTags('one '.$tag.'two'), $tag);
        }
        foreach (['n<N p=.05 >x', 'a<5% and b>3', 'for n<N we saw M=3 and r>0.5', 'x < y > z', 'p<.001', 'i<j'] as $sentence) {
            $this->assertSame($sentence, PlainText::withoutTags($sentence));
        }
    }

    /** R1-95: the heading "Abstract" in every form goes, a sentence or a title that begins with the word stays. */
    public function test_the_heading_goes_in_every_form(): void
    {
        foreach ([
            '<jats:title xml:lang="en">Abstract</jats:title><jats:p>Players slept less.</jats:p>', '<title>Abstract</title><p>Players slept less.</p>',
            '<jats:sec><jats:title>ABSTRACT:</jats:title><jats:p>Players slept less.</jats:p></jats:sec>',
            '<jats:p>ABSTRACT: Players slept less.</jats:p>', '<jats:p>Abstract. Players slept less.</jats:p>', '<jats:p>Abstract – Players slept less.</jats:p>', '<jats:p>Abstract - Players slept less.</jats:p>',
        ] as $jats) {
            $this->assertSame('Players slept less.', AbstractText::abstractFromJats($jats), $jats);
        }
        $this->assertSame('esports are work.', AbstractText::abstractFromJats('<jats:title>Abstract</jats:title><jats:p>esports are work.</jats:p>'));
        $this->assertSame('Esports matter.', AbstractText::fromInvertedIndex(['Abstract' => [0], 'Esports' => [1], 'matter.' => [2]]));
        $this->assertNull(AbstractText::abstractFromJats('<jats:title>Abstract</jats:title>'));
        $this->assertNull(AbstractText::abstractFromJats(null));

        foreach (['Abstract This paper asks.' => 'This paper asks.', 'AbstractThis paper asks.' => 'This paper asks.', 'ABSTRACT THE PAPER ASKS.' => 'THE PAPER ASKS.', "Abstract\u{2014}We ask." => 'We ask.',
            'Abstract Esports are work.' => 'Esports are work.', 'Abstract eSports are work.' => 'eSports are work.', 'Abstract Background: We ask.' => 'Background: We ask.'] as $with => $without) {
            $this->assertSame($without, AbstractText::abstractFromJats('<jats:p>'.$with.'</jats:p>'));
        }

        // In doubt the word stays. After a marked heading the text begins with any word.
        $this->assertSame('Abstract Games are played.', AbstractText::abstractFromJats('<jats:title>Abstract</jats:title><jats:p>Abstract Games are played.</jats:p>'));
        foreach (['Abstract Reasoning in esports players was measured.', "Abstract\u{2013}concrete thinking differs.", 'ABSTRACT GAMES ARE PLAYED.', 'Abstract 3D games help.', 'Abstract the idea is.', 'Abstract games are played by many.', 'Abstraction helps. Players slept.', 'Abstract-based reviews are rare.'] as $sentence) {
            $this->assertSame($sentence, AbstractText::abstractFromJats('<jats:p>'.$sentence.'</jats:p>'));
        }
        // Titles go through fromJats().
        $this->assertSame('Abstract Strategy Games and Esports', AbstractText::fromJats('Abstract Strategy Games and Esports'));
    }

    public function test_codes_that_were_written_twice_are_decoded_and_bring_no_tag_back(): void
    {
        $this->assertSame('Rules & play', AbstractText::fromJats('<jats:p>Rules &amp;amp; play</jats:p>'));
        $this->assertSame('Faster (p<0.05) than', AbstractText::fromJats('<jats:p>Faster (p&amp;lt;0.05) than</jats:p>'));
        $this->assertSame('No alert(1) here', AbstractText::fromJats('<jats:p>No &amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt; here</jats:p>'));
    }
}
