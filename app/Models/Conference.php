<?php

namespace App\Models;

use App\Atlas\BuildStatus;
use App\Casts\KeyedRows;
use App\Conference\BookPdf;
use App\Conference\SubmissionWindow;
use App\Support\Markdown;
use Database\Factories\ConferenceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * An ERN conference (R1-06). Key dates are a list of {label, date}.
 */
#[Fillable(['theme', 'place', 'mode', 'host', 'start_date', 'end_date', 'status', 'key_dates', 'timezone', 'time_label', 'hero_note', 'program_note', 'registration_host', 'registration_button', 'registration_url', 'registration_opens_on', 'decisions_on', 'revisions_due_on', 'register_by_on', 'submission_word_limit'])]
class Conference extends Model
{
    /** @use HasFactory<ConferenceFactory> */
    use HasFactory;

    public const UPCOMING = 'upcoming';

    public const PAST = 'past';

    /** Not public anywhere: every public address answers 404 (R4-01). */
    public const DRAFT = 'draft';

    /** Words that cannot be a conference's address: they are the names of fixed addresses. */
    public const RESERVED_SLUGS = ['submit', 'new', 'reviews'];

    /** The submission settings (R5-01): 1 to 8 strands of at most 80 characters, a word limit of 100 to 2,000. */
    public const MAX_STRANDS = 8;

    public const STRAND_LENGTH = 80;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'facts' => 'array',
            'key_dates' => 'array',
            'registration_opens_on' => 'date',
            'submissions_on_platform' => 'boolean',
            'submission_deadline_at' => 'datetime',
            'decisions_on' => 'date',
            'revisions_due_on' => 'date',
            'register_by_on' => 'date',
            'submission_strands' => 'array',
            'submission_word_limit' => 'integer',
            'submissions_next_number' => 'integer',
            'program_published_at' => 'datetime',
            'book_pdf_pages' => 'integer',
            'book_pdf_bytes' => 'integer',
            'registration_facts' => KeyedRows::class.':label,text',
        ];
    }

    protected static function booted(): void
    {
        // R9-15: the files of the atlas name the conference and hold its abstracts, never those of a draft.
        static::updated(function (self $conference): void {
            if ($conference->wasChanged('status') && $conference->status === self::DRAFT) {
                BuildStatus::close();
            } elseif ($conference->wasChanged(['status', 'name', 'slug', 'start_date'])) {
                BuildStatus::stale();
            }
        });
    }

    /**
     * The submissions of this conference, drafts included, in no order (R5-02). Only the team's pages (R5-07) and the private link read them.
     *
     * @return HasMany<Submission, $this>
     */
    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /**
     * The abstracts of this conference, in no order (R4-03). Public pages start from ConferenceAbstract::public().
     *
     * @return HasMany<ConferenceAbstract, $this>
     */
    public function abstracts(): HasMany
    {
        return $this->hasMany(ConferenceAbstract::class);
    }

    /**
     * The sponsors of this conference, in no order (R4-18). Public pages use only the shown ones, through sponsorsInOrder().
     *
     * @return HasMany<ConferenceSponsor, $this>
     */
    public function sponsors(): HasMany
    {
        return $this->hasMany(ConferenceSponsor::class);
    }

    /**
     * The sponsors by level (the order of ConferenceSponsor::LEVELS), then position, then name. Sorted in PHP so that it works
     * the same on SQLite, MySQL and MariaDB. Only the shown ones unless $onlyShown is false (the admin list).
     *
     * @return Collection<int, ConferenceSponsor>
     */
    public function sponsorsInOrder(bool $onlyShown = true): Collection
    {
        $query = $this->sponsors();
        if ($onlyShown) {
            $query->shown();
        }

        return $query->get()
            ->sortBy([
                fn (ConferenceSponsor $a, ConferenceSponsor $b) => $a->levelRank() <=> $b->levelRank(),
                fn (ConferenceSponsor $a, ConferenceSponsor $b) => $a->position <=> $b->position,
                fn (ConferenceSponsor $a, ConferenceSponsor $b) => strcasecmp($a->name, $b->name),
                fn (ConferenceSponsor $a, ConferenceSponsor $b) => $a->id <=> $b->id,
            ])
            ->values();
    }

    /** @var Collection<int, ConferenceSponsor>|null */
    private ?Collection $shownSponsorsMemo = null;

    /**
     * The shown sponsors in order, read once per request (the tabs, the band and the Sponsors tab all ask). Each one knows
     * its conference, so a logo address needs no further query (R4-20).
     *
     * @return Collection<int, ConferenceSponsor>
     */
    public function shownSponsors(): Collection
    {
        return $this->shownSponsorsMemo ??= $this->sponsorsInOrder()->each(fn (ConferenceSponsor $s) => $s->setRelation('conference', $this));
    }

    /** True from the first to the last day, counted in the conference's own time zone (R4-20: the band on ERN Live). */
    public function isOnNow(): bool
    {
        $today = now($this->timezone)->toDateString();

        return $today >= $this->start_date->toDateString() && $today <= $this->end_date->toDateString();
    }

    /**
     * The rooms of this conference, in the order of the program (R4-11): position, then name.
     *
     * @return HasMany<ConferenceRoom, $this>
     */
    public function rooms(): HasMany
    {
        return $this->hasMany(ConferenceRoom::class)->orderBy('position')->orderBy('name')->orderBy('id');
    }

    /**
     * The sessions of this conference by start (R4-11).
     *
     * @return HasMany<ConferenceSession, $this>
     */
    public function sessions(): HasMany
    {
        return $this->hasMany(ConferenceSession::class)->orderBy('starts_at')->orderBy('id');
    }

    /** True once "Publish the program" was pressed and not taken back (R4-12; question 5). */
    public function programIsPublished(): bool
    {
        return $this->program_published_at !== null;
    }

    /** True when a Book of Abstracts file is stored for this conference and lies on the disk (R4-19). */
    public function hasBookFile(): bool
    {
        return BookPdf::exists($this->book_pdf_path, $this->id);
    }

    /**
     * Where the Book of Abstracts can be read (R4-19): the stored file at its own address, else the link to the current website.
     * Null when there is neither. One computation for the tab, the summary and the overview.
     *
     * @return array{url: string, own: bool, pages: ?int, bytes: ?int}|null
     */
    public function bookLink(): ?array
    {
        if ($this->hasBookFile()) {
            return ['url' => route('conferences.book-pdf', $this->slug), 'own' => true, 'pages' => $this->book_pdf_pages, 'bytes' => $this->book_pdf_bytes];
        }
        if (filled($this->book_pdf_url)) {
            return ['url' => (string) $this->book_pdf_url, 'own' => false, 'pages' => null, 'bytes' => null];
        }

        return null;
    }

    /** The submission settings as one object (R5-01). */
    public function submissionWindow(): SubmissionWindow
    {
        return new SubmissionWindow($this);
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @param  Builder<Conference>  $query
     */
    public function scopeUpcoming(Builder $query): void
    {
        $query->where('status', self::UPCOMING)->orderBy('start_date');
    }

    /**
     * @param  Builder<Conference>  $query
     */
    public function scopePast(Builder $query): void
    {
        $query->where('status', self::PAST)->orderByDesc('start_date');
    }

    /** The conference shown on the start page and at the top of /conferences. */
    public static function featured(): ?self
    {
        return static::upcoming()->first();
    }

    /** "9 to 11 November 2027", "30 October to 1 November 2024", "31 December 2026 to 2 January 2027". */
    public function datesText(): string
    {
        $start = $this->start_date;
        $end = $this->end_date;

        if ($start->isSameDay($end)) {
            return $end->format('j F Y');
        }
        if ($start->isSameMonth($end)) {
            return $start->format('j').' to '.$end->format('j F Y');
        }
        if ($start->isSameYear($end)) {
            return $start->format('j F').' to '.$end->format('j F Y');
        }

        return $start->format('j F Y').' to '.$end->format('j F Y');
    }

    /**
     * The key dates in order, as label and date.
     *
     * @return Collection<int, array{label: string, date: Carbon}>
     */
    public function keyDates(): Collection
    {
        return collect($this->key_dates ?? [])
            ->filter(fn ($row) => is_array($row) && filled($row['label'] ?? null) && filled($row['date'] ?? null))
            ->map(fn (array $row) => ['label' => (string) $row['label'], 'date' => Carbon::parse($row['date'])])
            ->sortBy('date')
            ->values();
    }

    /** The Registration tab exists only when the host is named (R4-02). */
    public function hasRegistration(): bool
    {
        return filled($this->registration_host);
    }

    /** The button text: the stored one, or "Register at <host>". */
    public function registrationButtonText(): string
    {
        return filled($this->registration_button) ? (string) $this->registration_button : 'Register at '.$this->registration_host;
    }

    /**
     * True from the opening day on, counted in the conference's own time zone (not the server's). Without an
     * opening day the registration page is linked at once, as long as it has an address.
     */
    public function registrationIsOpen(): bool
    {
        if (blank($this->registration_url)) {
            return false;
        }
        if ($this->registration_opens_on === null) {
            return true;
        }

        return now($this->timezone)->toDateString() >= $this->registration_opens_on->toDateString();
    }

    /**
     * The fact rows of the Registration tab (label and text), without empty rows.
     *
     * @return list<array{label: string, text: string}>
     */
    public function registrationFacts(): array
    {
        return collect($this->registration_facts ?? [])
            ->filter(fn ($row) => is_array($row) && filled($row['label'] ?? null) && filled($row['text'] ?? null))
            ->map(fn (array $row) => ['label' => (string) $row['label'], 'text' => (string) $row['text']])
            ->values()
            ->all();
    }

    public function introHtml(): HtmlString
    {
        return Markdown::toHtml($this->intro);
    }

    public function summaryHtml(): HtmlString
    {
        return Markdown::toHtml($this->summary);
    }

    /** The note on the Program tab before the program is published (R4-13): Markdown, raw HTML off. */
    public function programNoteHtml(): HtmlString
    {
        return Markdown::toHtml($this->program_note);
    }
}
