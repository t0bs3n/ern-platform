<?php

namespace App\Models;

use App\Search\PublicationQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One saved search of one member (R2-12). Personal data: only the member sees it. */
class SavedSearch extends Model
{
    public const WEEK = 'week';

    public const MONTH = 'month';

    public const NONE = 'none';

    /** The choices in the order of the select (R6-06). The new columns are not fillable: only SavedSearches sets them. */
    public const FREQUENCIES = ['week' => 'Every week', 'month' => 'Every month', 'none' => 'No e-mail'];

    protected $fillable = ['params', 'params_hash'];

    protected function casts(): array
    {
        return ['params' => 'array', 'digest_checked_at' => 'datetime'];
    }

    public function emailsOn(): bool
    {
        return in_array($this->email_frequency, [self::WEEK, self::MONTH], true);
    }

    public function frequencyLabel(): string
    {
        return self::FREQUENCIES[$this->email_frequency] ?? self::FREQUENCIES[self::NONE];
    }

    /** @param Builder<SavedSearch> $query */
    public function scopeEmailsOn(Builder $query): void
    {
        $query->whereIn('email_frequency', [self::WEEK, self::MONTH]);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The search as the database page and the feed read it. Never a member's "New" view. */
    public function toQuery(): PublicationQuery
    {
        return PublicationQuery::fromArray($this->params ?? [], member: false);
    }
}
