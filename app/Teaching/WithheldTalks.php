<?php

namespace App\Teaching;

use Illuminate\Support\Str;
use Normalizer;

/**
 * The two ERNC26 talks that never get a teaching unit, a recording or a transcript.
 *
 * docs/DECISIONS.md, section 3: "Two ERNC26 talks must never show a recording, a transcript or a
 * teaching unit, because the presenters asked not to be uploaded: "Being an Esports Fan Across
 * Borders" and "Equality Work in Esports". Their abstracts stay, as in the published Book of
 * Abstracts. This is final."
 *
 * A title is withheld when, after folding, it starts with either phrase (so the full titles with
 * subtitles, other case, quotes, dashes and trademark signs are all caught). This is a title
 * check only: a unit about one of these talks under a neutral title is not caught, and neither are
 * look-alike digits. It prevents mistakes; it is not proof against someone acting on purpose.
 * No presenter is named here, and none may be named anywhere in code, tests or docs.
 */
final class WithheldTalks
{
    public const TITLES = ['Being an Esports Fan Across Borders', 'Equality Work in Esports'];

    public const MESSAGE = 'This talk must never get a teaching unit: its presenters asked not to be uploaded.';

    /** For an abstract (R4-03): the abstract stays, but no recording, transcript, "in preparation" or agreement. */
    public const RECORDING_MESSAGE = 'This talk must never show a recording or a transcript: its presenters asked not to be uploaded.';

    public static function isWithheld(?string $title): bool
    {
        if ($title === null) {
            return false;
        }
        $folded = self::fold($title);
        if ($folded === '') {
            return false;
        }
        foreach (self::TITLES as $phrase) {
            $phrase = self::fold($phrase);
            if ($folded === $phrase || str_starts_with($folded, $phrase.' ')) {
                return true;
            }
        }

        return false;
    }

    /** Lower-case ASCII words separated by single spaces; "e sports" is read as "esports". */
    public static function fold(string $text): string
    {
        // Symbols and no-letter numbers (a trademark sign, superscript digits) must not glue onto a word.
        $text = preg_replace('/[\p{S}\p{No}]+/u', ' ', $text) ?? $text;
        $normalized = Normalizer::normalize($text, Normalizer::FORM_KC);
        if ($normalized !== false) {
            $text = $normalized;
        }
        $text = preg_replace('/\p{Cf}+/u', '', $text) ?? $text;
        $text = strtolower(Str::ascii($text));
        $text = trim(preg_replace('/[^a-z0-9]+/', ' ', $text) ?? $text);

        return preg_replace('/\be sports\b/', 'esports', $text) ?? $text;
    }
}
