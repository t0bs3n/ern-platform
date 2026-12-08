<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An article found by the nightly search, waiting for the Database Lead (R2-16). Never public:
 * no controller outside the Database tab reads this table.
 */
class PublicationCandidate extends Model
{
    public const NEW = 'new';

    public const PUBLISHED = 'published';

    public const REJECTED = 'rejected';

    public const DUPLICATE = 'duplicate';

    /** A decided candidate is deleted this many days after the decision. */
    public const KEEP_DECIDED_DAYS = 180;

    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'open_access' => 'boolean',
            'esports' => 'boolean',
            'classify_attempts' => 'integer',
            'classified_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'found_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Publication, $this> */
    public function publication(): BelongsTo
    {
        return $this->belongsTo(Publication::class);
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
