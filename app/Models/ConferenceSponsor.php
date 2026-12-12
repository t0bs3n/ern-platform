<?php

namespace App\Models;

use App\Conference\SponsorLogo;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A sponsor of a conference (R4-18, docs/DATA_MODEL.md "Release 4"). Company data only. A sponsor shows on public pages
 * only when `shown` is true, and `shown` can only be saved together with the day the sponsor agreed (the request checks it).
 * The logo is a private file, served by SponsorLogoController; `logo_path`, `logo_width`, `logo_height` and `shown`
 * are set by the admin controller with forceFill().
 */
#[Fillable(['name', 'level', 'link', 'agreed_on', 'position'])]
class ConferenceSponsor extends Model
{
    /** The levels in rank order: the first is the highest. The order lives here, not in the database. */
    public const LEVELS = [
        'host' => 'Host',
        'partner' => 'Partner',
        'main' => 'Main sponsor',
        'sponsor' => 'Sponsors',
        'supporter' => 'Supporters',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'agreed_on' => 'date',
            'shown' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Conference, $this>
     */
    public function conference(): BelongsTo
    {
        return $this->belongsTo(Conference::class);
    }

    /**
     * @param  Builder<ConferenceSponsor>  $query
     */
    public function scopeShown(Builder $query): void
    {
        $query->where('shown', true);
    }

    public function levelLabel(): string
    {
        return self::LEVELS[$this->level] ?? (string) $this->level;
    }

    /** 0 for the highest level; a level that is not known sorts last. */
    public function levelRank(): int
    {
        $rank = array_search($this->level, array_keys(self::LEVELS), true);

        return $rank === false ? count(self::LEVELS) : $rank;
    }

    /** True when a logo is stored and its file is there (false after a restore that did not bring the file back). */
    public function hasLogoFile(): bool
    {
        if (! SponsorLogo::isStoredPath($this->logo_path, (int) $this->conference_id)) {
            return false;
        }

        try {
            return Storage::disk(SponsorLogo::DISK)->exists($this->logo_path);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The public address of the logo. The `v` part changes with the file, so a replaced logo is not served stale from a cache. */
    public function logoUrl(): ?string
    {
        if (blank($this->logo_path) || $this->conference === null) {
            return null;
        }

        return route('conferences.sponsor-logo', ['slug' => $this->conference->slug, 'id' => $this->id]).'?v='.substr(sha1($this->logo_path), 0, 8);
    }
}
