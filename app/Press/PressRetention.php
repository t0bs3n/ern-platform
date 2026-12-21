<?php

namespace App\Press;

use App\Models\PressItem;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The keeping periods of press headlines (R6-09, question 5 of release 6). All times are UTC and "due" means on or before the
 * limit. Waiting headlines go 30 days after `found_at`, headlines left out or taken down 30 days after `decided_at`, shown
 * headlines 12 calendar months (counted back without overflow) after `published_at`. A date that is empty falls back to the next one
 * named in `dueQuery()`; a row with none of its dates is broken and is deleted. The table has no `updated_at`, so nothing counts from it.
 */
final class PressRetention
{
    public const WAITING_DAYS = 30;

    public const LEFT_OUT_DAYS = 30;

    public const SHOWN_MONTHS = 12;

    /** @return array{waiting: CarbonImmutable, left_out: CarbonImmutable, shown: CarbonImmutable} the latest due time per rule */
    public static function limits(CarbonImmutable $now): array
    {
        $now = $now->utc();

        return [
            PressItem::WAITING => $now->subDays(self::WAITING_DAYS),
            PressItem::LEFT_OUT => $now->subDays(self::LEFT_OUT_DAYS),
            PressItem::SHOWN => $now->subMonthsNoOverflow(self::SHOWN_MONTHS),
        ];
    }

    /**
     * The headlines of one rule that are due (`waiting` stands for every status word that is not `shown` or `left_out`). No raw SQL.
     *
     * @return Builder<PressItem>
     */
    public static function dueQuery(string $status, CarbonImmutable $now): Builder
    {
        $limits = self::limits($now);
        $query = PressItem::query();

        if ($status === PressItem::LEFT_OUT) {
            $limit = $limits[PressItem::LEFT_OUT];

            return $query->where('status', PressItem::LEFT_OUT)->where(fn (Builder $q) => self::dueByFirstDate($q, ['decided_at', 'found_at', 'published_at'], $limit));
        }
        if ($status === PressItem::SHOWN) {
            $limit = $limits[PressItem::SHOWN];

            return $query->where('status', PressItem::SHOWN)->where(fn (Builder $q) => self::dueByFirstDate($q, ['published_at', 'found_at', 'decided_at'], $limit));
        }
        // `waiting`, and every other status word (a hand edit) by the same rule.
        $limit = $limits[PressItem::WAITING];

        return $query->whereNotIn('status', [PressItem::SHOWN, PressItem::LEFT_OUT])->where(fn (Builder $q) => self::dueByFirstDate($q, ['found_at', 'published_at'], $limit));
    }

    /**
     * Due by the first of the columns that holds a date; due too when none of them does.
     *
     * @param  Builder<PressItem>  $query
     * @param  list<string>  $columns
     */
    private static function dueByFirstDate(Builder $query, array $columns, CarbonImmutable $limit): void
    {
        foreach ($columns as $i => $column) {
            $query->orWhere(function (Builder $q) use ($columns, $i, $column, $limit): void {
                foreach (array_slice($columns, 0, $i) as $earlier) {
                    $q->whereNull($earlier);
                }
                $q->where($column, '<=', $limit);
            });
        }
        $query->orWhere(function (Builder $q) use ($columns): void {
            foreach ($columns as $column) {
                $q->whereNull($column);
            }
        });
    }
}
