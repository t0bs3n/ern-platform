<?php

namespace App\Models;

use App\Teaching\Lines;
use App\Teaching\WithheldTalkException;
use App\Teaching\WithheldTalks;
use Database\Factories\TeachingUnitFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use LogicException;

/**
 * A teaching unit (R3-01, docs/DATA_MODEL.md). The two withheld ERNC26 talks (docs/DECISIONS.md,
 * section 3) can never be saved as a unit, and `public()` leaves such a row out even if one got
 * into the table past the model.
 *
 * Only content fields are fillable. Slug, status, version, permissions, slides and the draft are set
 * with forceFill() by the actions of later tasks. Application code never writes this table past the
 * model (no writes without events, no query-builder writes): a test enforces it.
 */
#[Fillable([
    'title', 'speaker_line', 'topic', 'level', 'prerequisites', 'brief_start', 'brief_purpose', 'brief_conclusion',
    'outcomes', 'questions_before', 'questions_seminar', 'activity', 'recording_provider', 'recording_id',
    'recording_minutes', 'chapters', 'recorded_on', 'recorded_where', 'transcript', 'transcript_checked',
])]
class TeachingUnit extends Model
{
    /** @use HasFactory<TeachingUnitFactory> */
    use HasFactory;

    public const LEVELS = ['Bachelor', 'Master', 'Bachelor and Master', 'Doctoral'];

    public const DRAFT = 'draft';

    public const RECORDING = 'recording';

    public const READY = 'ready';

    public const STATUSES = [self::DRAFT, self::RECORDING, self::READY];

    public const PUBLIC_STATUSES = [self::RECORDING, self::READY];

    /** Words that are addresses of their own under /teaching (docs/DECISIONS.md, section 2). */
    public const RESERVED_SLUGS = ['guide', 'propose', 'my-lectures', 'series'];

    public const SLUG_LENGTH = 80;

    public const SOURCE_ONLINE = 'online';

    public const SOURCE_PAPER = 'paper';

    protected function casts(): array
    {
        return [
            'chapters' => 'array',
            'draft' => 'array',
            'recorded_on' => 'date',
            'transcript_checked' => 'boolean',
            'permission_recording' => 'boolean',
            'permission_slides_share' => 'boolean',
            'permission_slides_adapt' => 'boolean',
            'permissions_at' => 'datetime',
            'permission_withdrawn_at' => 'datetime',
            'published_at' => 'datetime',
            'draft_saved_at' => 'datetime',
            'recording_minutes' => 'integer',
            'version_minor' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $unit): void {
            if (WithheldTalks::isWithheld($unit->title) || WithheldTalks::isWithheld(self::draftTitle($unit->draft))) {
                throw new WithheldTalkException;
            }
        });

        static::creating(function (self $unit): void {
            $unit->slug ??= self::uniqueSlug((string) $unit->title);
            $unit->status ??= self::DRAFT;
        });

        static::updating(function (self $unit): void {
            if ($unit->isDirty('slug') && $unit->getOriginal('slug') !== null) {
                throw new LogicException('The address of a teaching unit never changes.');
            }
        });
    }

    /** @param  mixed  $draft */
    private static function draftTitle($draft): ?string
    {
        return is_array($draft) && isset($draft['title']) && is_string($draft['title']) ? $draft['title'] : null;
    }

    /** The address, made once from the title: at most 80 characters, -2 and up on a clash, never a reserved word. */
    public static function uniqueSlug(string $title): string
    {
        $base = rtrim(Str::limit(Str::slug(Str::ascii($title)), self::SLUG_LENGTH, ''), '-') ?: 'unit';

        for ($n = 1; ; $n++) {
            $candidate = $n === 1 ? $base : $base.'-'.$n;
            if (! in_array($candidate, self::RESERVED_SLUGS, true) && ! self::where('slug', $candidate)->exists()) {
                return $candidate;
            }
        }
    }

    /**
     * Creates a unit. If another unit took the same address at the same moment, the address is made again.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $forced
     */
    public static function createWithUniqueSlug(array $attributes, array $forced = []): self
    {
        for ($try = 1; ; $try++) {
            try {
                $unit = (new self($attributes))->forceFill($forced);
                $unit->save();

                return $unit;
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= 3 || ! str_contains($e->getMessage(), 'slug')) {
                    throw $e;
                }
            }
        }
    }

    /**
     * What visitors may see: status recording or ready, the speaker's recording permission, and not
     * a withheld title. The last check is a second guard for rows written past the model (a raw
     * query, an old backup, a manual fix). The folding cannot be done in SQL on every database, and
     * the table holds tens of units, so one small extra query is fine. Revisit past a few thousand rows.
     *
     * @param  Builder<self>  $query
     */
    public function scopePublic(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::PUBLIC_STATUSES)
            ->where($query->qualifyColumn('permission_recording'), true)
            ->whereNotIn($query->qualifyColumn('id'), self::withheldIds());
    }

    /** @return list<int> */
    private static function withheldIds(): array
    {
        $ids = [];
        foreach ((new self)->newQuery()->toBase()
            ->whereIn('status', self::PUBLIC_STATUSES)->where('permission_recording', true)
            ->get(['id', 'title']) as $row) {
            if (WithheldTalks::isWithheld($row->title)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    /** The same rule as `public()`, for a unit that is already loaded. */
    public function isPublic(): bool
    {
        return in_array($this->status, self::PUBLIC_STATUSES, true)
            && $this->permission_recording === true
            && ! WithheldTalks::isWithheld($this->title);
    }

    /** @return BelongsToMany<Publication, $this> */
    public function publications(): BelongsToMany
    {
        return $this->belongsToMany(Publication::class, 'teaching_unit_publication')
            ->withPivot('position')->orderByPivot('position');
    }

    /** The proposal the unit was made from (R3-24). @return BelongsTo<LectureProposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(LectureProposal::class, 'lecture_proposal_id');
    }

    /** @return BelongsTo<User, $this> */
    public function draftSavedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'draft_saved_by');
    }

    /** @return list<string> */
    public function outcomeLines(): array
    {
        return Lines::split($this->outcomes);
    }

    /** @return list<string> */
    public function questionsBeforeLines(): array
    {
        return Lines::split($this->questions_before);
    }

    /** @return list<string> */
    public function questionsSeminarLines(): array
    {
        return Lines::split($this->questions_seminar);
    }
}
