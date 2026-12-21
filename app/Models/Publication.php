<?php

namespace App\Models;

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
    'type', 'title', 'authors', 'year', 'venue', 'doi', 'url', 'language', 'topic', 'open_access',
    'summary', 'abstract', 'keywords', 'source', 'source_id', 'legacy_id', 'added_at', 'checked_at',
])]
// The abstract of the publication is for signed-in members only (R2-06): it never leaves through toArray or JSON.
// Where it came from and when it was asked for (R2-27) stay inside with it.
#[Hidden(['abstract', 'abstract_source', 'abstract_loaded_at'])]
class Publication extends Model
{
    /** @use HasFactory<PublicationFactory> */
    use HasFactory;

    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    public const MERGED = 'merged';

    /** The kinds of publication, with the labels of the mockup (js/00-core.js, TYPE). */
    public const TYPES = [
        'article' => 'Journal article',
        'book' => 'Book',
        'chapter' => 'Book chapter',
        'report' => 'Report',
        'proceedings' => 'Conference paper',
        'thesis' => 'Thesis',
        'working_paper' => 'Working paper',
    ];

    /** The six topics of the mockup's database (data.json, pubs.field). */
    public const TOPICS = [
        'Business and management',
        'Health and performance',
        'Law and governance',
        'Media and culture',
        'Methods and foundations',
        'Psychology',
    ];

    /** Languages the language filter offers (ISO 639-1). The import may add more. */
    public const LANGUAGES = [
        'en' => 'English', 'de' => 'German', 'fr' => 'French', 'es' => 'Spanish', 'it' => 'Italian',
        'pt' => 'Portuguese', 'nl' => 'Dutch', 'sv' => 'Swedish', 'no' => 'Norwegian', 'da' => 'Danish',
        'fi' => 'Finnish', 'pl' => 'Polish', 'tr' => 'Turkish', 'ru' => 'Russian', 'zh' => 'Chinese',
        'ja' => 'Japanese', 'ko' => 'Korean', 'id' => 'Indonesian', 'hr' => 'Croatian', 'el' => 'Greek',
    ];

    /** Where the abstract of an entry came from (R2-27): the import table, a source, or the team. */
    public const ABSTRACT_SOURCES = ['table', 'crossref', 'openalex', 'editor'];

    /** Where the details of an entry came from (shown in "About this entry"). */
    public const SOURCES = ['import', 'crossref', 'openalex', 'pubmed', 'manual'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'open_access' => 'boolean',
            'added_at' => 'datetime',
            'checked_at' => 'datetime',
            'abstract_loaded_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // The address is made once and never changes, not even when the authors are corrected.
        static::creating(function (Publication $publication) {
            $publication->slug ??= self::uniqueSlug($publication->authors, $publication->year);
            $publication->status ??= self::PUBLISHED;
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

    /** @return BelongsTo<Publication, $this> */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(Publication::class, 'merged_into_id');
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
    public static function uniqueSlug(string $authors, int $year): string
    {
        $base = rtrim(Str::limit(Str::slug(Str::ascii(self::firstSurname($authors))), 100, ''), '-') ?: 'entry';
        $base .= '-'.$year;

        $candidates = array_merge([$base], array_map(fn ($l) => $base.'-'.$l, range('b', 'z')));
        foreach ($candidates as $slug) {
            if (! self::where('slug', $slug)->exists()) {
                return $slug;
            }
        }
        for ($n = 27; ; $n++) {
            if (! self::where('slug', $base.'-'.$n)->exists()) {
                return $base.'-'.$n;
            }
        }
    }

    /**
     * Creates an entry. If another entry took the same address at the same moment, the address
     * is made again, so a clash never ends in an error page.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createWithUniqueSlug(array $attributes): self
    {
        for ($try = 1; ; $try++) {
            try {
                return self::create($attributes);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3 || ! str_contains($e->getMessage(), 'slug')) {
                    throw $e;
                }
            }
        }
    }
}
