<?php

namespace App\Models;

use App\Casts\KeyedRows;
use App\Conference\AbstractLists;
use App\Conference\SubmissionWindow;
use Database\Factories\SubmissionFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use LogicException;

/**
 * One abstract submitted to a conference, or a draft of one (R5-02, docs/DATA_MODEL.md "Release 5"). Personal data. Nothing
 * is fillable: the code sets every field by name. The token hash, the address and the first version never leave the model
 * through toArray() or JSON. The token itself is never stored (App\Conference\SubmissionLink).
 */
class Submission extends Model
{
    /** @use HasFactory<SubmissionFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const SUBMITTED = 'submitted';

    /** A "Revisions requested" decision was sent. */
    public const REVISING = 'revising';

    public const REVISED = 'revised';

    public const ACCEPTED = 'accepted';

    public const REJECTED = 'rejected';

    public const STATUSES = [self::DRAFT, self::SUBMITTED, self::REVISING, self::REVISED, self::ACCEPTED, self::REJECTED];

    /** Lengths for the form (R5-03, R5-04) and the copy into abstracts (R5-14). The formats and headings are in SubmissionWindow. */
    public const TITLE = 300;

    public const NAME = 150;

    public const AFFILIATION = 150;

    public const COAUTHOR_LINES = 29;

    public const COAUTHORS = 650;

    public const REFERENCE_LINES = 80;

    public const REFERENCE = 1000;

    public const KEYWORDS = 400;

    public const KEYWORD = 60;

    /** The same as the abstract's section text, so that the copy into an abstract (R5-14) always fits. */
    public const SECTION_TEXT = AbstractLists::MAX_SECTION_TEXT;

    /** One or two reviewers per submission (R5 question 1, answered by Tobi on 13 December 2026). */
    public const MAX_REVIEWERS = 2;

    protected $table = 'submissions';

    protected $guarded = ['*'];

    protected $hidden = ['token_hash', 'email', 'before_revision'];

    /** @var array<string, mixed> */
    protected $attributes = ['sections' => '[]', 'status' => self::DRAFT];

    protected static function booted(): void
    {
        static::saving(function (self $submission): void {
            if (! in_array($submission->status, self::STATUSES, true)) {
                throw new LogicException('A submission has one of the known states.');
            }
            if ($submission->format !== null && ! array_key_exists($submission->format, SubmissionWindow::FORMATS)) {
                throw new LogicException('A submission has one of the known formats.');
            }
        });
    }

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'sections' => KeyedRows::class.':heading,text',
            'unavailable_days' => 'array',
            'before_revision' => 'array',
            'registration_promised' => 'boolean',
            'coauthors_agreed' => 'boolean',
            'editor_conflict' => 'boolean',
            'submitted_at' => 'immutable_datetime',
            'draft_saved_at' => 'immutable_datetime',
            'revised_at' => 'immutable_datetime',
            'abstract_made_at' => 'immutable_datetime',
        ];
    }

    /** Every writer stores the address in lower case, so that comparing and finding never depend on how it was typed. */
    protected function email(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => $value === null ? null : Str::lower(trim($value)));
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    /** The text of one section, by its heading; empty when there is none. */
    public function sectionText(string $heading): string
    {
        foreach ($this->sections ?? [] as $row) {
            if (is_array($row) && ($row['heading'] ?? null) === $heading) {
                return (string) ($row['text'] ?? '');
            }
        }

        return '';
    }

    /**
     * What was first submitted, once a revision was sent (R5-12), or null. The nested rows of `before_revision` are not covered
     * by the cast, and MySQL sorts the keys of a JSON object, so the keys are read by name and put in a fixed order here: title,
     * sections (heading then text, in the order of the six headings), references, keywords, and the parts that R5-12 keeps since
     * the author may change them (format, strand, affiliation, coauthors, unavailable_days). Never read the raw attribute.
     * `extended` says whether the snapshot holds those five parts (a snapshot made before R5-12 did not): each is null when it does not.
     *
     * @return array{title: ?string, sections: list<array{heading: string, text: string}>, reference_list: ?string, keywords: ?string, format: ?string, strand: ?string, affiliation: ?string, coauthors: ?string, unavailable_days: ?list<string>, extended: bool}|null
     */
    public function firstVersion(): ?array
    {
        $before = $this->before_revision;
        if (! is_array($before)) {
            return null;
        }

        $rows = [];
        foreach (is_array($before['sections'] ?? null) ? $before['sections'] : [] as $row) {
            if (is_array($row)) {
                $rows[] = ['heading' => (string) ($row['heading'] ?? ''), 'text' => (string) ($row['text'] ?? '')];
            }
        }
        $order = array_flip(SubmissionWindow::HEADINGS);
        usort($rows, fn (array $a, array $b) => ($order[$a['heading']] ?? count($order)) <=> ($order[$b['heading']] ?? count($order)));

        $text = fn (string $key): ?string => isset($before[$key]) && is_string($before[$key]) ? $before[$key] : null;
        $days = isset($before['unavailable_days']) && is_array($before['unavailable_days'])
            ? array_values(array_filter($before['unavailable_days'], 'is_string'))
            : null;

        return [
            'title' => $before['title'] ?? null,
            'sections' => $rows,
            'reference_list' => $before['reference_list'] ?? null,
            'keywords' => $before['keywords'] ?? null,
            'format' => $text('format'),
            'strand' => $text('strand'),
            'affiliation' => $text('affiliation'),
            'coauthors' => $text('coauthors'),
            'unavailable_days' => $days,
            'extended' => array_key_exists('affiliation', $before),
        ];
    }

    /** @return BelongsTo<Conference, $this> */
    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<SubmissionReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(SubmissionReview::class);
    }

    /** @return HasMany<SubmissionDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(SubmissionDecision::class);
    }

    /** @return BelongsTo<ConferenceAbstract, $this> */
    public function conferenceAbstract(): BelongsTo
    {
        return $this->belongsTo(ConferenceAbstract::class);
    }
}
