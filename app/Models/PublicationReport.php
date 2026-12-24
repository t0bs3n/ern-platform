<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A note about a mistake in an entry (R2-14) or in the atlas, or an objection to being named there (R9-24). It never holds who wrote it. */
class PublicationReport extends Model
{
    public const OPEN = 'open';

    public const DONE = 'done';

    public const KEEP_CLOSED_DAYS = 30;

    /** Data protection law allows one month for an answer to an objection. */
    public const OBJECTION_WARN_DAYS = 21;

    /** From the form at an entry of the Database. */
    public const ENTRY = 'entry';

    public const OBJECTION = 'objection';

    /** What somebody can choose in the form of the atlas. */
    public const CHOICES = [
        'wrong' => 'Something is wrong',
        'missing' => 'A work is missing',
        'mixed' => 'These works are by different people',
        self::OBJECTION => 'I do not want to be listed',
    ];

    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    /** @var array<string, mixed> */
    protected $attributes = ['about' => self::ENTRY];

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

    /** @return BelongsTo<Researcher, $this> */
    public function researcher(): BelongsTo
    {
        return $this->belongsTo(Researcher::class);
    }

    /** @return Builder<self> */
    public static function open(): Builder
    {
        return self::query()->where('status', self::OPEN);
    }

    public function isObjection(): bool
    {
        return $this->about === self::OBJECTION;
    }
}
