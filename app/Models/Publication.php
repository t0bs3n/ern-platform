<?php

namespace App\Models;

use App\Atlas\BuildStatus;
use App\Atlas\Countries;
use App\Atlas\Topics;
use App\Atlas\Work;
use App\Search\PublicationQuery;
use Database\Factories\PublicationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * One entry of the research database (R2-01, docs/DATA_MODEL.md). Only published entries are
 * public. Entries are hidden or merged, never deleted, so shared links keep working.
 */
#[Fillable([
    'type', 'title', 'authors', 'year', 'venue', 'doi', 'url', 'language', 'open_access',
    'summary', 'abstract', 'keywords', 'source', 'source_id', 'legacy_id', 'added_at', 'checked_at',
])]
// The abstract of the publication is for signed-in members only (R2-06): it never leaves through toArray or JSON.
// Where it came from and when it was asked for (R2-27) stay inside with it.
// The same for the id in the literature database and for who reviewed the entry (R9-03), and for the people, held ones among them (R9-08).
#[Hidden(['abstract', 'abstract_source', 'abstract_loaded_at', 'literature_id', 'reviewed_by', 'researchers', 'review_before', 'people_by_hand'])]
class Publication extends Model
{
    /** @use HasFactory<PublicationFactory> */
    use HasFactory;

    use Work;

    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    public const MERGED = 'merged';

    /** Where an entry stands in the review (R9-03). Works of the literature database start as `open` or `unclear`. */
    public const REVIEWED = 'reviewed';

    public const OPEN = 'open';

    public const UNCLEAR = 'unclear';

    public const OUT = 'out';

    public const REVIEWS = [self::REVIEWED, self::OPEN, self::UNCLEAR, self::OUT];

    /** The kinds of publication, with the labels of the mockup (js/00-core.js, TYPE). */
    public const TYPES = [
        'article' => 'Journal article',
        'book' => 'Book',
        'chapter' => 'Book chapter',
        'report' => 'Report',
        'proceedings' => 'Conference paper',
        'thesis' => 'Thesis',
        'working_paper' => 'Working paper',
        'preprint' => 'Preprint',
        'abstract' => 'Conference abstract',
        'other' => 'Other',
    ];

    /** Languages the language filter offers (ISO 639-1). The import may add more. */
    public const LANGUAGES = [
        'en' => 'English', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish', 'it' => 'Italian',
        'pt' => 'Portuguese', 'nl' => 'Dutch', 'sv' => 'Swedish', 'no' => 'Norwegian', 'da' => 'Danish',
        'fi' => 'Finnish', 'pl' => 'Polish', 'tr' => 'Turkish', 'ru' => 'Russian', 'zh' => 'Chinese',
        'ja' => 'Japanese', 'ko' => 'Korean', 'id' => 'Indonesian', 'hr' => 'Croatian', 'el' => 'Greek',
        // R9-09: the literature database.
        'ar' => 'Arabic', 'az' => 'Azerbaijani', 'bg' => 'Bulgarian', 'bn' => 'Bengali',
        'bs' => 'Bosnian', 'ca' => 'Catalan', 'cs' => 'Czech', 'et' => 'Estonian', 'eu' => 'Basque',
        'fa' => 'Persian', 'gl' => 'Galician', 'he' => 'Hebrew', 'hi' => 'Hindi', 'hu' => 'Hungarian',
        'is' => 'Icelandic', 'ka' => 'Georgian', 'kk' => 'Kazakh', 'lt' => 'Lithuanian',
        'lv' => 'Latvian', 'mk' => 'Macedonian', 'mn' => 'Mongolian', 'ms' => 'Malay', 'ro' => 'Romanian',
        'sk' => 'Slovak', 'sl' => 'Slovenian', 'sq' => 'Albanian', 'sr' => 'Serbian', 'th' => 'Thai',
        'uk' => 'Ukrainian', 'ur' => 'Urdu', 'uz' => 'Uzbek', 'ta' => 'Tamil', 'vi' => 'Vietnamese',
    ];

    /** Where the abstract of an entry came from (R2-27): the import table, a source, or the team. */
    public const ABSTRACT_SOURCES = ['table', 'crossref', 'openalex', 'editor'];

    /** Where the details of an entry came from (shown in "About this entry"). */
    public const SOURCES = ['import', 'crossref', 'openalex', 'pubmed', 'manual', 'literature'];

    /** @var array<string, mixed> As in the table, so a new entry says so before it is read again. */
    protected $attributes = ['review' => self::OPEN];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'open_access' => 'boolean',
            'people_by_hand' => 'boolean',
            'added_at' => 'datetime',
            'checked_at' => 'datetime',
            'abstract_loaded_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'review_before' => 'array',
            'citations' => 'integer',
            'citations_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        // The address is made once and never changes, not even when the authors are corrected.
        static::creating(function (Publication $publication) {
            $publication->slug ??= self::uniqueSlug($publication->authors, $publication->year);
            $publication->status ??= self::PUBLISHED;
        });
        // Hidden, merged or judged: the files of the atlas are out of date (R9-15).
        static::updated(function (Publication $publication) {
            if ($publication->wasChanged(['status', 'review'])) {
                BuildStatus::stale();
            }
        });
    }

    /** A DOI is stored in small letters, without the https://doi.org/ in front. */
    public function setDoiAttribute(?string $value): void
    {
        $this->attributes['doi'] = self::normalizeDoi($value);
    }

    /** "https://doi.org/10.1/ABC" and "doi: 10.1/abc" both become "10.1/abc"; empty becomes null. */
    public static function normalizeDoi(?string $value): ?string
    {
        $doi = $value === null ? null : Str::lower(trim((string) preg_replace('#^\s*(https?://((dx|www)\.)?doi\.org/|doi:\s*)#i', '', $value)));

        return $doi === '' ? null : $doi;
    }

    /** Only https addresses are kept (docs/DATA_MODEL.md); anything else, like javascript:, is dropped. */
    public function setUrlAttribute(?string $value): void
    {
        $url = trim((string) $value);
        $this->attributes['url'] = preg_match('#^https://[^\s<>"]+$#i', $url) && filter_var($url, FILTER_VALIDATE_URL) ? $url : null;
    }

    /**
     * The keywords as a list ("a; b; c" becomes a, b, c). The text was normalized when it was saved.
     *
     * @return list<string>
     */
    public function keywordList(): array
    {
        return array_values(array_filter(array_map('trim', explode(';', (string) $this->keywords)), fn (string $word) => $word !== ''));
    }

    /**
     * The team changed the abstract (R2-27): written text counts as the team's own and is never loaded over;
     * an emptied abstract is not asked for again either. The caller saves.
     */
    public function markAbstractEdited(): void
    {
        // An abstract the team emptied keeps the source `editor`: neither the loader nor the import fills it again.
        $this->abstract_source = 'editor';
        $this->abstract_loaded_at = now();
    }

    /** Where "Open at the publisher" leads: the DOI, or else an https address, or nowhere. */
    public function publisherUrl(): ?string
    {
        if ($this->doi) {
            return 'https://doi.org/'.implode('/', array_map('rawurlencode', explode('/', $this->doi)));
        }

        return $this->url && str_starts_with(strtolower($this->url), 'https://') ? $this->url : null;
    }

    /**
     * @param  Builder<Publication>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), self::PUBLISHED);
    }

    /**
     * Entries with this topic. One of the six earlier names finds its group of new topics, and every entry that had the
     * name before, also when it got other topics since: an old saved search finds what it always found.
     * The brackets around "or" matter: without them a hidden entry could be found.
     *
     * @param  Builder<Publication>  $query
     */
    public function scopeAboutTopic(Builder $query, string $topic): void
    {
        $query->where(function (Builder $where) use ($topic): void {
            $where->whereHas('workTopics', fn (Builder $row) => $row->whereIn('topic', PublicationQuery::topicKeys($topic)));
            if (isset(Topics::EARLIER[$topic])) {
                $where->orWhere($where->qualifyColumn('topic'), $topic);
            }
        });
    }

    /** @param  Builder<Publication>  $query */
    public function scopeAboutTheme(Builder $query, string $theme): void
    {
        $query->whereHas('workThemes', fn (Builder $row) => $row->where('theme', $theme));
    }

    /** @return BelongsTo<Publication, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Publication::class, 'merged_into_id');
    }

    /** Who reviewed the entry: for the team only, never shown on a public page. @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** Found by machine and public, but no person has checked it: marked "Not reviewed yet" (R9-07). */
    public function awaitsReview(): bool
    {
        return $this->review === self::OPEN;
    }

    /** A person of the team has checked this entry (R9-03). The first review stays. The caller saves. */
    public function markReviewed(?int $userId): void
    {
        if ($this->review !== self::REVIEWED) {
            $this->forceFill(['review' => self::REVIEWED, 'reviewed_by' => $userId, 'reviewed_at' => now()]);
        }
    }

    /**
     * What stands in the tables beside the entry, for the mark of a form (SeenStamp): only a page that showed the
     * topics, themes and countries of now can save.
     *
     * @return array{list<string>, list<string>, list<string>}
     */
    public function atlasStamp(): array
    {
        return [$this->topicKeys(), $this->themeKeys(), $this->countryCodes()];
    }

    /**
     * Writes the topics, themes and countries that checked form data holds (R9-05). A kind that is not in the data stays as
     * it is. The entry is saved already and the caller holds its lock.
     *
     * @param  array<string, mixed>  $data
     */
    public function setAtlasRows(array $data): void
    {
        if (array_key_exists('topics', $data)) {
            $this->setTopics($data['topics'] ?? []);
        }
        if (array_key_exists('themes', $data)) {
            $this->setThemes($data['themes'] ?? []);
        }
        if (array_key_exists('countries', $data)) {
            $this->setCountries(Countries::parse((string) $data['countries'])['codes']);
        }
    }

    /** @return BelongsToMany<ReadingList, $this> */
    public function readingLists(): BelongsToMany
    {
        return $this->belongsToMany(ReadingList::class, 'reading_list_publication')->withPivot('added_at');
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? Str::headline($this->type);
    }

    /** The first author's surname as it stands in the author line ("Van Ruysevelt"). */
    public static function firstSurname(string $authors): string
    {
        return trim(explode(',', $authors)[0]);
    }

    /**
     * "thillier-2026", then "thillier-2026-b" up to "-z" for further entries, and after that
     * "-27", "-28" and so on (docs/DATA_MODEL.md).
     */
    public static function uniqueSlug(string $authors, int $year, bool $again = false): string
    {
        // After a clash the check must see what others saved since our transaction began: only a locking read does.
        $taken = fn (string $slug): bool => self::where('slug', $slug)->when($again, fn (Builder $query) => $query->sharedLock())->exists();

        return self::firstFree(self::slugBase($authors, $year), $taken);
    }

    public static function slugBase(string $authors, int $year): string
    {
        return (rtrim(Str::limit(Str::slug(Str::ascii(self::firstSurname($authors))), 100, ''), '-') ?: 'entry').'-'.$year;
    }

    /** @param  callable(string): bool  $taken */
    public static function firstFree(string $base, callable $taken): string
    {
        $candidates = array_merge([$base], array_map(fn ($l) => $base.'-'.$l, range('b', 'z')));
        foreach ($candidates as $slug) {
            if (! $taken($slug)) {
                return $slug;
            }
        }
        for ($n = 27; ; $n++) {
            if (! $taken($base.'-'.$n)) {
                return $base.'-'.$n;
            }
        }
    }

    /**
     * Creates an entry. If another entry took the same address at the same moment, the address
     * is made again, so a clash never ends in an error page.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $guarded  Fields that no form can set, for example the review.
     */
    public static function createWithUniqueSlug(array $attributes, array $guarded = []): self
    {
        for ($try = 1; ; $try++) {
            try {
                $publication = (new self)->fill($attributes)->forceFill($guarded);
                if ($try > 1) {
                    $publication->slug = self::uniqueSlug($publication->authors, $publication->year, again: true);
                }
                $publication->save();

                return $publication;
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3 || ! str_contains($e->getMessage(), 'slug')) {
                    throw $e;
                }
            }
        }
    }
}
