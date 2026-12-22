<?php

namespace App\Models;

use App\Calendar\CalendarEntry;
use App\Teaching\Lines;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One General Assembly (R8-07). `starts_at` is stored in UTC and shown in the assembly's own time zone.
 * Only a draft can be deleted or fully changed. After the invitation the fields in LOCKED_INPUTS are fixed
 * (statutes § 13 (4), (5)). Filled only through `forceFill`, from validated data.
 */
class Assembly extends Model
{
    public const DRAFT = 'draft';

    public const INVITED = 'invited';

    public const OPEN = 'open';

    public const ENDED = 'ended';

    public const CANCELED = 'canceled';

    public const STATUS_LABELS = [
        self::DRAFT => 'Draft',
        self::INVITED => 'Invited',
        self::OPEN => 'In session',
        self::ENDED => 'Ended',
        self::CANCELED => 'Canceled',
    ];

    /** What members see (R8-09): never a draft, never a canceled assembly. Use `scopeVisibleToMembers()`, nowhere else. */
    public const MEMBER_STATUSES = [self::INVITED, self::OPEN, self::ENDED];

    public const MEMBER_STATUS_LABELS = [
        self::INVITED => 'Upcoming',
        self::OPEN => 'In session',
        self::ENDED => 'Ended',
    ];

    public const IN_PERSON = 'in_person';

    public const HYBRID = 'hybrid';

    public const ONLINE = 'online';

    public const FORMATS = [
        self::IN_PERSON => 'In person',
        self::HYBRID => 'Hybrid',
        self::ONLINE => 'Online',
    ];

    public const DEFAULT_TIMEZONE = 'Europe/Berlin';

    /** Whole days that must lie between the invitation and the assembly (statutes § 13 (4)). */
    public const INVITATION_DAYS = 14;

    public const MAX_AGENDA_ITEMS = 30;

    public const MAX_AGENDA_LENGTH = 300;

    /** The four boxes "The agenda names": column => label. */
    public const TOPIC_BOXES = [
        'names_statutes' => 'a change of the statutes',
        'names_dissolution' => 'the dissolution of the association',
        'names_merger' => 'a merger or split',
        'names_legal_form' => 'a change of the legal form',
    ];

    /** The form inputs that are fixed once the invitation has gone out. */
    public const LOCKED_INPUTS = [
        'date', 'time', 'timezone', 'format', 'place', 'video_link', 'agenda',
        'names_statutes', 'names_dissolution', 'names_merger', 'names_legal_form',
    ];

    protected $table = 'assemblies';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'names_statutes' => 'boolean',
            'names_dissolution' => 'boolean',
            'names_merger' => 'boolean',
            'names_legal_form' => 'boolean',
            'opened_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'minutes_uploaded_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<AssemblyVote, $this> In the order of the page. */
    public function votes(): HasMany
    {
        return $this->hasMany(AssemblyVote::class)->orderBy('position')->orderBy('id');
    }

    /** @return BelongsTo<MemberMailing, $this> */
    public function invitationMailing(): BelongsTo
    {
        return $this->belongsTo(MemberMailing::class, 'invitation_mailing_id');
    }

    /**
     * The one place that decides which assemblies a member may read: invited, open and ended. A draft and a canceled
     * assembly are not there for members (404, the same as an unknown number).
     *
     * @param  Builder<Assembly>  $query
     */
    public function scopeVisibleToMembers(Builder $query): void
    {
        $query->whereIn('status', self::MEMBER_STATUSES);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function memberStatusLabel(): string
    {
        return self::MEMBER_STATUS_LABELS[$this->status] ?? (string) $this->status;
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? (string) $this->status;
    }

    public function formatLabel(): string
    {
        return self::FORMATS[$this->format] ?? (string) $this->format;
    }

    /** @return list<string> */
    public function agendaItems(): array
    {
        return Lines::split($this->agenda);
    }

    /** The start in the assembly's own zone. */
    public function localStart(): CarbonImmutable
    {
        return $this->starts_at->setTimezone($this->zone());
    }

    /** "12 March 2027, 18:00 (Berlin time)" */
    public function whenText(): string
    {
        return $this->localStart()->format('j F Y, H:i').' ('.CalendarEntry::zoneName($this->timezone ?: self::DEFAULT_TIMEZONE).')';
    }

    /** "12 March 2027" in the assembly's own zone. */
    public function dateText(): string
    {
        return $this->localStart()->format('j F Y');
    }

    /** "18:00 (Berlin time)" in the assembly's own zone. */
    public function timeText(): string
    {
        return $this->localStart()->format('H:i').' ('.CalendarEntry::zoneName($this->zone()).')';
    }

    /** The assembly's own time zone, never empty. */
    private function zone(): string
    {
        return $this->timezone ?: self::DEFAULT_TIMEZONE;
    }

    /**
     * Whole calendar days from `$day` to the assembly's date, both read as dates in the assembly's own zone (statutes § 13 (4)).
     * Dates only, never hours: 1 March to 16 March is 15.
     */
    public function daysAhead(CarbonInterface $day): int
    {
        $from = CarbonImmutable::parse($day->setTimezone($this->zone())->toDateString(), 'UTC');
        $to = CarbonImmutable::parse($this->localStart()->toDateString(), 'UTC');

        return intdiv($to->getTimestamp() - $from->getTimestamp(), 86400);
    }

    /** The last day on which an invitation still leaves 14 whole days before the assembly, in the assembly's zone. */
    public function lastInvitationDay(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->localStart()->toDateString(), 'UTC')->subDays(self::INVITATION_DAYS + 1);
    }

    /** The invitation may go out today: 14 whole days lie between today and the assembly (the date is at least 15 days away). */
    public function mayInviteToday(): bool
    {
        return $this->daysAhead(CarbonImmutable::now('UTC')) >= self::INVITATION_DAYS + 1;
    }

    /**
     * True when the invitation went out, or is still going out, fewer than 15 days before the assembly: the day of the last
     * e-mail (today while it is still going out) in the assembly's zone. R8-21 uses it for the overview line.
     */
    public function invitationLate(): bool
    {
        $mailing = $this->invitationMailing;
        if ($mailing === null || ! ($mailing->isActive() || $mailing->status === MemberMailing::SENT)) {
            return false;
        }
        $day = $mailing->isActive() || $mailing->finished_at === null ? CarbonImmutable::now('UTC') : CarbonImmutable::instance($mailing->finished_at);

        return $this->daysAhead($day) < self::INVITATION_DAYS + 1;
    }

    /** True when the sending of the invitation was stopped half way (a backup restore does it) while the assembly is still invited. */
    public function invitationStopped(): bool
    {
        return $this->status === self::INVITED && $this->invitationMailing?->status === MemberMailing::CANCELED;
    }

    /** "Invitation: <title> on 12 March 2027" */
    public function invitationSubject(): string
    {
        $tail = ' on '.$this->localStart()->format('j F Y');
        $room = MemberMailing::MAX_SUBJECT - mb_strlen('Invitation: '.$tail);
        $title = mb_strlen((string) $this->title) > $room ? mb_substr((string) $this->title, 0, $room - 1).'…' : (string) $this->title;

        return 'Invitation: '.$title.$tail;
    }

    /**
     * The members' page of this assembly (R8-09): the same address as the route `members.assemblies.show`. A string on
     * `config('app.url')`, not `route()`, because the invitation e-mail is built in the console, where the request has no host.
     */
    public function memberPageUrl(): string
    {
        return rtrim((string) config('app.url'), '/').'/members/assemblies/'.$this->id;
    }
}
