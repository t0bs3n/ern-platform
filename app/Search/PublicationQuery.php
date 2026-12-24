<?php

namespace App\Search;

use App\Models\Publication;
use Illuminate\Http\Request;

/**
 * One search of the database (R2-02): the words and filters of the search page, cleaned up.
 * Anything unknown is dropped, never an error page. Built from the address of the search page,
 * from a saved search or from a feed address.
 */
final class PublicationQuery
{
    /** Every word is one more condition on every entry, so a visitor cannot ask for a hundred of them (R1-72). */
    public const MAX_WORDS = 10;

    /** Year bands of the mockup (js/30-db.js, YEARS): key => [from, to, label]. */
    public const YEARS = [
        'recent' => [2024, 9999, '2024 to 2026'],
        'y20' => [2020, 2023, '2020 to 2023'],
        'y10' => [2010, 2019, '2010 to 2019'],
        'early' => [0, 2009, 'before 2010'],
    ];

    /** The type chips of the mockup: chip => [types, label]. */
    public const TYPE_GROUPS = [
        'article' => [['article'], 'Journal articles'],
        'book' => [['book', 'chapter'], 'Books and chapters'],
        'other' => [['report', 'proceedings', 'working_paper'], 'Reports and papers'],
        'thesis' => [['thesis'], 'Theses'],
    ];

    /** "New" means added within this many days. */
    public const NEW_DAYS = 60;

    public const MAX_WORDS_LENGTH = 200;

    public const MAX_AUTHOR_LENGTH = 80;

    private function __construct(
        public readonly string $q,
        public readonly string $type,
        public readonly ?string $topic,
        public readonly ?string $years,
        public readonly bool $openAccess,
        public readonly bool $new,
        public readonly string $author,
        public readonly ?string $language,
        public readonly string $sort,
    ) {}

    /**
     * The "New" filter is for members only. It is off unless $member says the person is one,
     * so a page or feed that forgets to ask can never show it to visitors.
     */
    public static function fromRequest(Request $request, bool $member = false): self
    {
        return self::fromArray($request->query(), $member);
    }

    /** @param array<string, mixed> $input */
    public static function fromArray(array $input, bool $member = false): self
    {
        $text = fn (string $key, int $max) => is_string($input[$key] ?? null) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', $input[$key])), 0, $max) : '';
        $pick = fn (string $key, array $allowed) => is_string($input[$key] ?? null) && in_array($input[$key], $allowed, true) ? $input[$key] : null;
        $flag = fn (string $key) => in_array($input[$key] ?? null, ['1', 1, true, 'true', 'on'], true);

        return new self(
            q: $text('q', self::MAX_WORDS_LENGTH),
            type: $pick('type', array_keys(self::TYPE_GROUPS)) ?? 'all',
            topic: $pick('topic', Publication::TOPICS),
            years: $pick('years', array_keys(self::YEARS)),
            openAccess: $flag('oa'),
            new: $member && $flag('new'),
            author: $text('author', self::MAX_AUTHOR_LENGTH),
            language: $pick('lang', array_keys(Publication::LANGUAGES)),
            sort: $pick('sort', ['new', 'old']) ?? 'new',
        );
    }

    /**
     * The search as address parameters, in a fixed order and without sorting or paging,
     * so the same search always gives the same parameters (saved searches, feeds).
     *
     * @return array<string, string>
     */
    public function toParams(): array
    {
        return array_filter([
            'q' => $this->q,
            'type' => $this->type === 'all' ? '' : $this->type,
            'topic' => (string) $this->topic,
            'years' => (string) $this->years,
            'oa' => $this->openAccess ? '1' : '',
            'new' => $this->new ? '1' : '',
            'author' => $this->author,
            'lang' => (string) $this->language,
        ], fn ($v) => $v !== '');
    }

    public function isEmpty(): bool
    {
        return $this->toParams() === [];
    }

    /** The number of filters behind "More filters" that are switched on. */
    public function filterCount(): int
    {
        return count(array_filter([$this->topic, $this->years, $this->openAccess, $this->new, $this->author, $this->language]));
    }

    /** "“esports” · Journal articles · Psychology · 2020 to 2023 · open access · by Scholz", or "Everything". */
    public function label(): string
    {
        $parts = array_filter([
            $this->q !== '' ? '“'.$this->q.'”' : '',
            self::TYPE_GROUPS[$this->type][1] ?? '',
            (string) $this->topic,
            $this->years ? self::YEARS[$this->years][2] : '',
            $this->openAccess ? 'open access' : '',
            $this->author !== '' ? 'by '.$this->author : '',
            $this->language !== null ? 'in '.(Publication::LANGUAGES[$this->language] ?? $this->language) : '',
        ]);

        return $parts ? implode(' · ', $parts) : 'Everything';
    }

    /**
     * The search words: small letters, without accents, letters and digits only, the first ten.
     *
     * @return list<string>
     */
    public function words(): array
    {
        // Letters of any script count ("Киберспорт", "eスポーツ"), so such a search finds what it
        // asks for instead of everything. Still no operator can slip in: only letters and digits.
        // Folding takes accents apart; composing again keeps Korean and Japanese letters whole.
        // Accents come off Latin and Greek letters only: a Cyrillic й is a letter of its own, not an и with an accent (R2-29).
        $apart = (string) \Normalizer::normalize(mb_strtolower($this->q), \Normalizer::FORM_KD);
        $folded = str_replace('ß', 'ss', (string) \Normalizer::normalize((string) preg_replace('/([\p{Latin}\p{Greek}])[\x{0300}-\x{036f}]+/u', '$1', $apart), \Normalizer::FORM_KC));

        $words = array_values(array_unique(array_filter(preg_split('/[^\p{L}\p{M}\p{N}]+/u', $folded) ?: [], fn ($w) => $w !== '')));

        return array_slice($words, 0, self::MAX_WORDS);
    }
}
