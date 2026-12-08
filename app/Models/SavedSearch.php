<?php

namespace App\Models;

use App\Search\PublicationQuery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One saved search of one member (R2-12). Personal data: only the member sees it. */
class SavedSearch extends Model
{
    protected $fillable = ['params', 'params_hash'];

    protected function casts(): array
    {
        return ['params' => 'array'];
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
