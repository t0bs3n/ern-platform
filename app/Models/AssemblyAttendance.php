<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member's presence at one General Assembly (R8-10). The name and the kind are copies from check-in, so the minutes keep
 * them after the membership ends. Written only by `App\Assembly\Attendance`, with `forceFill`. Holds nothing about votes.
 */
class AssemblyAttendance extends Model
{
    public $timestamps = false;

    protected $table = 'assembly_attendance';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'immutable_datetime',
            'left_at' => 'immutable_datetime',
        ];
    }

    /**
     * On the list now: not left, and still linked to an account. R8-11's eligibility uses this scope.
     *
     * @param  Builder<AssemblyAttendance>  $query
     */
    public function scopePresent(Builder $query): void
    {
        $query->whereNull('left_at')->whereNotNull('user_id');
    }

    /** @return BelongsTo<Assembly, $this> */
    public function assembly(): BelongsTo
    {
        return $this->belongsTo(Assembly::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }
}
