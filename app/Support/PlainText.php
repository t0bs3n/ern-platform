<?php

namespace App\Support;

/** Text without markup. */
final class PlainText
{
    /**
     * Takes real tags and comments out and leaves every other "<" alone. PHP's own strip_tags() takes "<0.05" for the start of
     * a tag and drops the rest of the text. The result is plain text, not safe HTML: it is still escaped where it is shown.
     */
    public static function withoutTags(string $text): string
    {
        // A tag is a name alone or a name with quoted attributes. "n<N we found M=3.2. And r>0.5" is a sentence.
        $tag = '</?[A-Za-z][A-Za-z0-9:-]*(?:\s+[A-Za-z_:][\w:.-]*\s*=\s*(?:"[^"]*"|\'[^\']*\'))*\s*/?>';

        return preg_replace('#<!--.*?-->|'.$tag.'#su', '', $text) ?? strip_tags($text);
    }
}
