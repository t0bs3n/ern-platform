<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member an e-mail to all members could not be addressed to (R8-05 creates the table, R8-06 fills it).
 * The key is both columns; there is no id and no timestamp. Deleted 90 days after the mailing finished.
 */
class MemberMailingFailure extends Model
{
    /** The address could not be used (R8-06). */
    public const UNUSABLE = 'unusable';

    /** An invitation only: the member was left out because of the switch "invitations by post" (R8-08). */
    public const BY_POST = 'by_post';

    /** An invitation only: the member's request to end the membership was open when the e-mails went out, and was withdrawn later (R8-39). */
    public const MISSED = 'missed';

    protected $table = 'member_mailing_failures';

    /** The key is two columns, so there is no single key: a model delete is not possible. Delete with a query only. */
    protected $primaryKey = null;

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return BelongsTo<MemberMailing, $this> */
    public function mailing(): BelongsTo
    {
        return $this->belongsTo(MemberMailing::class, 'mailing_id');
    }

    /** @return BelongsTo<User, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
