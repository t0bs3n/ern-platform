<?php

namespace App\Models;

use App\Press\FeedAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One headline collected from a press feed (R6-03): title, link, first category, date. Nothing else from the feed is kept.
 * Nothing is fillable: the collector sets every value with forceFill. It waits for an editor's check (R6-04) before members see it.
 */
class PressItem extends Model
{
    public const WAITING = 'waiting';

    public const SHOWN = 'shown';

    public const LEFT_OUT = 'left_out';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
            'found_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(PressSource::class, 'press_source_id');
    }

    /**
     * The link, only if it is still safe to send a member or an editor there: an https address that passes the address check
     * (no user, port, IP address, local or own name) and whose host is a host of the headline's source. A pure string check, no
     * request. The check runs again on every render and before a headline is shown, so a row changed by hand or by a restore, or a
     * source whose website was changed later, never leads somewhere else. R6-05 uses this method for the member's links.
     */
    public function safeUrl(): ?string
    {
        $url = (string) $this->url;
        if ($url === '' || FeedAddress::check($url) !== null) {
            return null;
        }
        $source = $this->source;
        if ($source === null || ! in_array(FeedAddress::host($url), $source->allowedLinkHosts(), true)) {
            return null;
        }

        return $url;
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
