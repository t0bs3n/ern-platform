<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A note about a mistake in an entry (R2-14). It never holds who wrote it. */
class PublicationReport extends Model
{
    public const OPEN = 'open';

    public const DONE = 'done';

    public const KEEP_CLOSED_DAYS = 30;

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['closed_at' => 'datetime', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<Publication, $this> */
    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }
}
