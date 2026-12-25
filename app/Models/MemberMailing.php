<?php

namespace App\Models;

use App\Members\MailingSender;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One e-mail to all members (R8-05, docs/DATA_MODEL.md). Only the subject and the body are fillable;
 * `kind`, `status` and `created_by` are set with forceFill from the server's own values.
 * No address is stored: the recipients are read from `users` at sending time (App\Members\MailingRecipients).
 */
class MemberMailing extends Model
{
    public const KIND_GENERAL = 'general';

    public const KIND_INVITATION = 'invitation';

    public const DRAFT = 'draft';

    public const WAITING = 'waiting';

    public const SENDING = 'sending';

    public const PAUSED = 'paused';

    public const SENT = 'sent';

    public const CANCELED = 'canceled';

    public const STATUS_LABELS = [
        self::DRAFT => 'Draft',
        self::WAITING => 'Waiting',
        self::SENDING => 'Sending',
        self::PAUSED => 'Paused',
        self::SENT => 'Sent',
        self::CANCELED => 'Canceled',
    ];

    /** Statuses of a mailing that is going out (or waits to): the sender works on these, nothing may delete them. */
    public const ACTIVE = [self::WAITING, self::SENDING, self::PAUSED];

    /** The one pause reason of R8-06: a fixed word, never an error text. */
    public const PAUSE_MAIL_SERVER = 'mail-server';

    /** The mail server took an e-mail without confirming it, directly after another member who was listed (R1-86). */
    public const PAUSE_UNCONFIRMED = 'unconfirmed';

    public const MAX_SUBJECT = 150;

    public const MAX_BODY = 10000;

    protected $table = 'member_mailings';

    protected $fillable = ['subject', 'body'];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'paused_at' => 'datetime',
        ];
    }

    /** Why sending paused and when it goes on, for the pages of the admins. */
    public function pauseWords(): string
    {
        return $this->pause_reason === self::PAUSE_UNCONFIRMED
            ? 'the mail server did not confirm the last e-mails. Sending tries again once an hour, with the next member. You do not have to start it again.'
            : 'the mail server refused an e-mail. Sending tries again every minute.';
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    public function isInvitation(): bool
    {
        return $this->kind === self::KIND_INVITATION;
    }

    /**
     * The values of a mailing that is stopped (by "Stop sending", by canceling its assembly, by a restore): one list, so that
     * a later column is not forgotten in one of the places.
     *
     * @return array<string, mixed>
     */
    public static function stopValues(): array
    {
        return ['status' => self::CANCELED, 'finished_at' => now(), 'pause_reason' => null, 'paused_at' => null, 'refused_runs' => 0, 'refused_user_id' => null];
    }

    /** @return BelongsTo<Assembly, $this> */
    public function assembly(): BelongsTo
    {
        return $this->belongsTo(Assembly::class, 'assembly_id');
    }

    public function isGeneral(): bool
    {
        return $this->kind === self::KIND_GENERAL;
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return HasMany<MemberMailingFailure, $this> */
    public function failures(): HasMany
    {
        return $this->hasMany(MemberMailingFailure::class, 'mailing_id');
    }

    /**
     * The member whose e-mail the mail server keeps refusing, when sending cannot go on by itself (R8-39): refused three times,
     * right after another member who was refused too. Null while the pause may still end by itself.
     */
    public function stuckAt(): ?User
    {
        return $this->status === self::PAUSED && $this->refused_runs >= MailingSender::PERMANENT_REFUSALS && $this->refused_user_id !== null
            ? User::query()->find($this->refused_user_id) : null;
    }
}
