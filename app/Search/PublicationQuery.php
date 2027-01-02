<?php

namespace App\Search;

use App\Atlas\Topics;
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

    /** Year bands of the mockup (js/30-db.js, YEARS): key => [from, to, label]. The newest one is open, so its label names no last year. */
    public const YEARS = [
        'recent' => [2024, 9999, 'since 2024'],
        'y20' => [2020, 2023, '2020 to 2023'],
        'y10' => [2010, 2019, '2010 to 2019'],
        'early' => [0, 2009, 'before 2010'],
    ];

    /** The type chips of the mockup: chip => [types, label]. */
    public const TYPE_GROUPS = [
        'article' => [['article'], 'Journal articles'],
        'book' => [['book', 'chapter'], 'Books and chapters'],
        'other' => [['report', 'proceedings', 'working_paper', 'preprint', 'abstract', 'other'], 'Reports and papers'],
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
        public readonly ?string $theme,
        public readonly bool $reviewed,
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

        $topic = $pick('topic', [...Topics::keys(), ...array_keys(Topics::EARLIER)]);
        $theme = $pick('theme', Topics::themeKeys());

        return new self(
            q: $text('q', self::MAX_WORDS_LENGTH),
            type: $pick('type', array_keys(self::TYPE_GROUPS)) ?? 'all',
            topic: $topic,
            years: $pick('years', array_keys(self::YEARS)),
            openAccess: $flag('oa'),
            new: $member && $flag('new'),
            author: $text('author', self::MAX_AUTHOR_LENGTH),
            language: $pick('lang', array_keys(Publication::LANGUAGES)),
            sort: $pick('sort', ['new', 'old']) ?? 'new',
            theme: $theme !== null && self::themeFits($topic, $theme) ? $theme : null,
            reviewed: $flag('reviewed'),
        );
    }

    /**
     * A theme that stands under another topic than the chosen one is dropped, so a changed topic is not left with nothing
     * to find. A fixed rule from the lists, never from the data: the hash of a saved search depends on it. For the same
     * reason a theme must not be moved to another topic later.
     */
    private static function themeFits(?string $topic, string $theme): bool
    {
        $of = Topics::topicOfTheme($theme);

        return $topic === null || $of === null || in_array($of, self::topicKeys($topic), true);
    }

    /** @return list<string> The topics a name in an address stands for: itself, or the group of one of the six earlier names. */
    public static function topicKeys(string $topic): array
    {
        return Topics::EARLIER[$topic] ?? [$topic];
    }

    /** One of the six names from before release 9, in an old address or an old saved search. */
    public function earlierTopic(): bool
    {
        return $this->topic !== null && isset(Topics::EARLIER[$this->topic]);
    }

    public function topicLabel(): string
    {
        return match (true) {
            $this->topic === null => '',
            $this->earlierTopic() => $this->topic.' (earlier topic)',
            default => (string) Topics::label($this->topic),
        };
    }

    /**
     * The search as address parameters, in a fixed order and without sorting or paging,
     * so the same search always gives the same parameters (saved searches, feeds). New parameters stand last and are left
     * out when empty, and an earlier topic keeps its name: searches saved before release 9 keep their hash.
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
            'theme' => (string) $this->theme,
            'reviewed' => $this->reviewed ? '1' : '',
        ], fn ($v) => $v !== '');
    }

    public function isEmpty(): bool
    {
        return $this->toParams() === [];
    }

    /** The number of filters behind "More filters" that are switched on. */
    public function filterCount(): int
    {
        return count(array_filter([$this->topic, $this->years, $this->openAccess, $this->new, $this->author, $this->language, $this->theme, $this->reviewed]));
    }

    /** "“esports” · Journal articles · Psychology · 2020 to 2023 · open access · by Scholz", or "Everything". */
    public function label(): string
    {
        $parts = array_filter([
            $this->q !== '' ? '“'.$this->q.'”' : '',
            self::TYPE_GROUPS[$this->type][1] ?? '',
            $this->topicLabel(),
            $this->theme !== null ? (string) Topics::themeLabel($this->theme) : '',
            $this->years ? self::YEARS[$this->years][2] : '',
            $this->openAccess ? 'open access' : '',
            $this->reviewed ? 'reviewed works only' : '',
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
