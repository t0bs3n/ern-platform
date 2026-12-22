<?php

namespace App\Support;

/** Text without markup. */
final class PlainText
{
    /** Names of HTML and MathML elements with more than one letter. After "<" they are markup, whatever follows up to ">". */
    private const ELEMENTS = 'abbr|acronym|address|applet|area|article|aside|audio|base|bdi|bdo|big|blockquote|body|br|button|canvas|caption|center|cite|code|col|colgroup|'
        .'data|datalist|dd|del|details|dfn|dialog|dir|div|dl|dt|em|embed|fieldset|figcaption|figure|font|footer|form|frame|frameset|h[1-6]|head|header|hgroup|hr|html|'
        .'iframe|img|input|ins|kbd|label|legend|li|link|main|map|mark|marquee|math|menu|meta|meter|nav|noscript|object|ol|optgroup|option|output|picture|pre|progress|'
        .'rp|rt|ruby|samp|script|section|select|slot|small|source|span|strike|strong|style|sub|summary|sup|svg|table|tbody|td|template|textarea|tfoot|th|thead|time|title|'
        .'tr|track|tt|ul|var|video|wbr';

    /**
     * Takes real tags and comments out and leaves every other "<" alone. PHP's own strip_tags() takes "<0.05" for the start of
     * a tag and drops the rest of the text. The result is plain text, not safe HTML: it is still escaped where it is shown.
     */
    public static function withoutTags(string $text): string
    {
        // Known elements go with everything up to ">". Any other name, and the names of one letter, only when it is really written
        // as a tag: alone or with attributes. "n<N we found M=3.2. And r>0.5" is a sentence.
        $known = '</?(?:'.self::ELEMENTS.')(?=[\s/>])[^<>]*>';
        $letter = '</?[abipqsu](?:/[^<>]*|(?:\s+[a-z][\w:.-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'<>`]+))*\s*/?)>';
        $other = '</?[a-z][a-z0-9:-]*(?:\s+[a-z_:][\w:.-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'))*\s*/?>';

        return preg_replace('#<!--.*?-->|'.$known.'|'.$letter.'|'.$other.'#sui', '', $text) ?? strip_tags($text);
    }
}
