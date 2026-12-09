<?php

namespace App\Models;

use App\Calendar\CalendarEntry;
use App\Teaching\Lines;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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

    public const IN_PERSON = 'in_person';

    public const HYBRID = 'hybrid';

    public const ONLINE = 'online';

    public const FORMATS = [
        self::IN_PERSON => 'In person',
        self::HYBRID => 'Hybrid',
        self::ONLINE => 'Online',
    ];

    public const DEFAULT_TIMEZONE = 'Europe/Berlin';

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
        return $this->starts_at->setTimezone($this->timezone ?: self::DEFAULT_TIMEZONE);
    }

    /** "12 March 2027, 18:00 (Berlin time)" */
    public function whenText(): string
    {
        return $this->localStart()->format('j F Y, H:i').' ('.CalendarEntry::zoneName($this->timezone ?: self::DEFAULT_TIMEZONE).')';
    }
}
