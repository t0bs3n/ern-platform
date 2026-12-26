<?php

namespace App\Models;

use App\Atlas\BuildStatus;
use App\Atlas\PersonMatch;
use App\Atlas\Work;
use App\Casts\KeyedRows;
use App\Teaching\Recording;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Database\Factories\ConferenceAbstractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One abstract of a conference, as printed in a Book of Abstracts (R4-03, docs/DATA_MODEL.md "Release 4").
 *
 * docs/DECISIONS.md, section 3: "Two ERNC26 talks must never show a recording, a transcript or a teaching
 * unit". Their abstracts stay, as printed. So a row with a withheld title can be saved and shown, but it
 * can never carry a recording field (`saving` refuses it), and `showsRecording()` checks the title again on
 * every read, so a row written past the model still shows nothing.
 *
 * Only content fields are fillable. Status, recording, transcript and agreement fields are set with
 * forceFill() by the actions of later tasks (R4-04, R4-09). The table is never written past the model in
 * `app/` (no quiet saves, no query-builder writes, no mass updates through a query or a relation): a test
 * enforces it. "Publish all drafts" (R4-04) must save each row through the model.
 */
#[Fillable(['ref', 'position', 'title', 'byline', 'authors', 'sections', 'keywords', 'references', 'format', 'book_page'])]
#[Hidden(['literature_id', 'researchers', 'people_by_hand'])]
class ConferenceAbstract extends Model
{
    /** @use HasFactory<ConferenceAbstractFactory> */
    use HasFactory;

    use Work;

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const HIDDEN = 'hidden';

    public const STATUSES = [self::DRAFT, self::PUBLISHED, self::HIDDEN];

    public const FORMATS = [
        'talk' => 'Presentation',
        'online' => 'Pre-recorded talk',
        'panel' => 'Panel',
        'poster' => 'Poster',
        'workshop' => 'Workshop',
    ];

    public const AGREEMENT_SOURCES = ['registration' => 'At registration', 'writing' => 'In writing'];

    public const TITLE_MAX = 400;

    public const BYLINE_MAX = 1000;

    /** The fields a withheld talk can never carry: a recording, its transcript, "in preparation" and an agreement. */
    public const RECORDING_FIELDS = [
        'recording_provider', 'recording_id', 'transcript', 'recording_agreed', 'recording_soon',
        'recording_agreed_source', 'recording_agreed_on',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'authors' => '[]',
        'sections' => '[]',
        'keywords' => '[]',
        'references' => '[]',
        'status' => self::DRAFT,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'authors' => 'array',
            'sections' => KeyedRows::class.':heading,text',
            'keywords' => 'array',
            'references' => 'array',
            'recording_soon' => 'boolean',
            'people_by_hand' => 'boolean',
            'transcript_checked' => 'boolean',
            'recording_agreed' => 'boolean',
            'recording_agreed_on' => 'date',
            'position' => 'integer',
            'book_page' => 'integer',
            'recording_minutes' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $abstract): void {
            if (! WithheldTalks::isWithheld($abstract->title)) {
                return;
            }
            // The values after the change: renaming a recorded abstract to a withheld title is refused, and
            // clearing the fields of a bad row is allowed.
            foreach (self::RECORDING_FIELDS as $field) {
                if (self::isSet($abstract->getAttribute($field))) {
                    throw new WithheldTalkException(WithheldTalks::RECORDING_MESSAGE);
                }
            }
        });
        // R9-36: with a removed name goes the person of that name.
        static::updating(function (self $abstract): void {
            if ($abstract->isDirty('authors')) {
                $abstract->dropRemovedAuthors((array) $abstract->getOriginal('authors'));
            }
        });
        // R9-15: an abstract that was taken down must not be readable in the files of the atlas any longer.
        static::updated(function (self $abstract): void {
            if ($abstract->wasChanged('status')) {
                $abstract->getOriginal('status') === self::PUBLISHED ? BuildStatus::close() : BuildStatus::stale();
            } elseif ($abstract->wasChanged('authors')) {
                // R9-36: a name that was corrected or removed leaves the files of the atlas with the next build.
                BuildStatus::stale();
            }
        });
        static::deleted(function (self $abstract): void {
            if ($abstract->getOriginal('status') === self::PUBLISHED) {
                BuildStatus::close();
            }
        });
    }

    /** "Set": not null, not an empty or blank string, and for a switch true. */
    private static function isSet(mixed $value): bool
    {
        if ($value === null || $value === false) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }

        return true;
    }

    /** @return BelongsTo<Conference, $this> */
    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }

    /**
     * The order of the book: position, then id.
     *
     * @param  Builder<ConferenceAbstract>  $query
     */
    public function scopeInBookOrder(Builder $query): void
    {
        $query->orderBy('position')->orderBy('id');
    }

    /**
     * Every public read starts here: published, and the conference is not a draft (an allow list, so an
     * unknown conference status is not public either). The abstract of a withheld talk stays public.
     *
     * @param  Builder<ConferenceAbstract>  $query
     */
    public function scopePublic(Builder $query): void
    {
        $query->where('status', self::PUBLISHED)
            ->whereHas('conference', fn (Builder $conference) => $conference->whereIn('status', [Conference::UPCOMING, Conference::PAST]));
    }

    /** The same answer as `public()` for a loaded row (loads the conference). */
    public function isPublic(): bool
    {
        return $this->status === self::PUBLISHED
            && in_array($this->conference?->status, [Conference::UPCOMING, Conference::PAST], true);
    }

    public function isWithheld(): bool
    {
        return WithheldTalks::isWithheld($this->title);
    }

    /**
     * A recording shows only with a well-formed stored id, the presenters' agreement and a title that is not
     * withheld. Worked out on every call, never kept in a column.
     */
    public function showsRecording(): bool
    {
        return Recording::fromStored($this->recording_provider, $this->recording_id) !== null
            && $this->recording_agreed === true
            && ! $this->isWithheld();
    }

    /** The stored recording, only when it may be shown, so a page never calls `fromStored()` itself. */
    public function recording(): ?Recording
    {
        return $this->showsRecording() ? Recording::fromStored($this->recording_provider, $this->recording_id) : null;
    }

    public function showsTranscript(): bool
    {
        return $this->showsRecording() && filled($this->transcript);
    }

    /** "The recording of this talk is in preparation": only with the agreement, and never for a withheld talk. */
    public function showsRecordingSoon(): bool
    {
        return $this->recording_soon === true
            && $this->recording_agreed === true
            && ! $this->isWithheld()
            && ! $this->showsRecording();
    }

    /** The teaching unit made from this talk (R4-21). Public pages read it through `App\Teaching\AbstractLink`. @return HasOne<TeachingUnit, $this> */
    public function teachingUnit(): HasOne
    {
        return $this->hasOne(TeachingUnit::class, 'conference_abstract_id');
    }

    /** The place of this abstract in the program (R4-12); at most one, deleted with the abstract. @return HasOne<ConferenceSlot, $this> */
    public function slot(): HasOne
    {
        return $this->hasOne(ConferenceSlot::class, 'conference_abstract_id');
    }

    /** The history of the presenters' agreement (R4-09), newest first when read with `orderByDesc('id')`. @return HasMany<ConferenceAbstractAgreement, $this> */
    public function agreements(): HasMany
    {
        return $this->hasMany(ConferenceAbstractAgreement::class);
    }

    /** The author claims of this abstract (R4-35); deleted with it. @return HasMany<ConferenceAbstractClaim, $this> */
    public function claims(): HasMany
    {
        return $this->hasMany(ConferenceAbstractClaim::class);
    }

    public function formatLabel(): string
    {
        return self::FORMATS[$this->format] ?? (string) $this->format;
    }

    /**
     * Ends the connection with every person who was among the authors before and is not any more (R9-36). A short or a full first
     * name, an accent or a title before the name is still the same person; another first name is not, and neither is Jorg after Joerg (it could be another
     * name, like Michal after Michael). After that an import
     * does not connect people here again.
     *
     * @param  array<mixed>  $before
     */
    private function dropRemovedAuthors(array $before): void
    {
        $among = fn (Researcher $person, array $names): bool => array_filter($names, fn ($name) => is_string($name) && PersonMatch::isWrittenAs($person, $name)) !== [];
        // Locked, so that an objection of one of them comes before or after, never in between.
        $people = $this->researchers()->lockForUpdate()->get();
        $stay = $people->reject(fn (Researcher $person) => $among($person, $before) && ! $among($person, $this->authors ?? []));
        if ($stay->count() === $people->count()) {
            return;
        }
        $this->setPeople(array_map(intval(...), $stay->modelKeys()));
        // Saved with the authors: this runs just before.
        $this->setAttribute('people_by_hand', true);
    }
}
