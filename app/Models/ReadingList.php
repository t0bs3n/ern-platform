<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A reading list of the database (R2-07): publications on one subject, curated by the Database
 * Lead (R2-09), readable by everyone once published.
 */
#[Fillable(['slug', 'name', 'note', 'order', 'position'])]
class ReadingList extends Model
{
    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const OLDEST_FIRST = 'oldest_first';

    public const NEWEST_FIRST = 'newest_first';

    /**
     * @param  Builder<ReadingList>  $query
     */
    public function scopePublished(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), self::PUBLISHED);
    }

    /** @return BelongsToMany<Publication, $this> */
    public function publications(): BelongsToMany
    {
        return $this->belongsToMany(Publication::class, 'reading_list_publication')->withPivot('added_at');
    }

    /**
     * The public entries of the list in the list's order. Hidden and merged ones are left out.
     *
     * @return Collection<int, Publication>
     */
    public function entries(): Collection
    {
        $direction = $this->order === self::OLDEST_FIRST ? 'asc' : 'desc';

        return $this->publications()->published()->orderBy('year', $direction)->orderBy('title')->get();
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }
}
