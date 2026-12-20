<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A member whose admin, final editor, member-management, reviewer or conference team roles differ between the state before the last
 * restore and the restored database (R1-32). Ids and role words only. Each restore replaces all rows.
 */
class RestoreRoleDifference extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    /** @return BelongsTo<User, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_id');
    }

    /** @return list<string> */
    public function before(): array
    {
        return self::words($this->roles_before);
    }

    /** @return list<string> */
    public function after(): array
    {
        return self::words($this->roles_after);
    }

    /** @return list<string> */
    private static function words(?string $list): array
    {
        return $list === null || $list === '' ? [] : explode(',', $list);
    }
}
