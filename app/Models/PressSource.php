<?php

namespace App\Models;

use App\Press\FeedAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A press site whose public feed the platform reads (R6-02). Nothing is fillable: the controller sets every value.
 * The list of sources is also the list of hosts a headline may come from and link to.
 */
class PressSource extends Model
{
    public const MAX = 10;

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    protected $guarded = ['*'];

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'last_fetched_at' => 'datetime',
            'last_success_at' => 'datetime',
            'failures' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PressItem::class, 'press_source_id');
    }

    /** The hosts a headline of this source may link to: the host of the feed and of the website, each with and without a leading "www.". */
    /** @return list<string> */
    public function allowedLinkHosts(): array
    {
        $hosts = [];
        foreach ([$this->feedHost(), $this->siteHost()] as $host) {
            if ($host === '') {
                continue;
            }
            $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
            $hosts[] = $bare;
            $hosts[] = 'www.'.$bare;
        }

        return array_values(array_unique($hosts));
    }

    /** The key of a feed address: sha256 of the normalized address (FeedAddress::normalize). */
    public static function hashOf(string $normalizedFeedUrl): string
    {
        return hash('sha256', $normalizedFeedUrl);
    }

    public function feedHost(): string
    {
        return FeedAddress::host((string) $this->feed_url);
    }

    public function siteHost(): string
    {
        return FeedAddress::host((string) $this->site_url);
    }

    public function isPaused(): bool
    {
        return $this->status === self::PAUSED;
    }

    /** The last problem in plain words (a fixed sentence; never a text from outside). The list and "Collect now" (R6-03) use the same map. `failed` has the fallback sentence. */
    public function problemSentence(): ?string
    {
        $problem = $this->last_problem;
        if ($problem === null || $problem === '') {
            return null;
        }
        if (preg_match('/^answer-(\d{3})$/D', $problem, $m) === 1) {
            return 'The feed answered with an error ('.$m[1].').';
        }

        return match ($problem) {
            'timeout' => 'The feed could not be reached in time.',
            'too-large' => 'The feed is larger than 2 MB.',
            'moved' => 'The feed has moved. Check its address.',
            'not-a-feed' => 'This is not an RSS or Atom feed.',
            'address-refused' => 'This address is not allowed.',
            'no-items' => 'The feed had no headlines.',
            'links-refused' => 'The headlines link to another site. Check the website address.',
            default => 'The last collection did not work.',
        };
    }
}
