<?php

namespace App\Members;

use App\Models\PressItem;
use App\Models\PressSource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The tab "Press" of the member area (R6-05): only headlines an editor showed to members (status `shown`).
 * Waiting, left-out and taken-down headlines never come through here.
 */
final class PressHeadlines
{
    public const PER_PAGE = 50;

    /** @return Builder<PressItem> */
    public static function query(?int $sourceId = null): Builder
    {
        return PressItem::query()->with('source')
            ->where('status', PressItem::SHOWN)
            ->when($sourceId !== null, fn (Builder $q) => $q->where('press_source_id', $sourceId))
            ->orderByDesc('published_at')->orderByDesc('id');
    }

    public static function count(): int
    {
        return PressItem::query()->where('status', PressItem::SHOWN)->count();
    }

    /** The sources that have at least one shown headline, by name: the chips. @return Collection<int, PressSource> */
    public static function sources(): Collection
    {
        return PressSource::query()
            ->whereIn('id', PressItem::query()->where('status', PressItem::SHOWN)->select('press_source_id'))
            ->orderBy('name')->orderBy('id')->get();
    }

    /** The newest successful collection of any source, or null. */
    public static function lastCollected(): ?Carbon
    {
        $value = PressSource::query()->max('last_success_at');

        return $value === null ? null : Carbon::parse($value, 'UTC');
    }

    /** A `source` value from the address: only the digits of a source that has shown headlines count, anything else means all. */
    public static function filter(mixed $value, Collection $sources): ?int
    {
        if (! is_string($value) || ! ctype_digit($value) || strlen($value) > 18) {
            return null;
        }
        $id = (int) $value;

        return $sources->contains('id', $id) ? $id : null;
    }
}
