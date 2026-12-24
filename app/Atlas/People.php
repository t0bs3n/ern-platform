<?php

namespace App\Atlas;

use App\Models\Researcher;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who is public in the atlas (R9-08). The one rule for every page and every file: state `shown` and at least four
 * public works. A work "Not reviewed yet" is public and counts. Hidden, unclear, sorted out and merged ones do not.
 */
final class People
{
    public const MIN_WORKS = 4;

    /** @return Builder<Researcher> The public people, each with the number `public_works`. */
    public static function public(): Builder
    {
        $counted = PublicWorks::rows('work_researchers')
            ->select('researcher_id')->selectRaw('count(*) as public_works')
            ->groupBy('researcher_id')
            ->havingRaw('count(*) >= ?', [self::MIN_WORKS]);

        return Researcher::query()
            ->joinSub($counted, 'counted', 'counted.researcher_id', '=', 'researchers.id')
            ->where('researchers.state', Researcher::SHOWN)
            ->whereNull('researchers.objected_at')
            ->select('researchers.*', 'counted.public_works')
            ->withCasts(['public_works' => 'integer']);
    }

    /** Null alike for an unknown address and for a person who is not public: the answer never says which. */
    public static function find(string $slug): ?Researcher
    {
        $person = self::public()->where('researchers.slug', $slug)->first();

        // The database of the server does not tell capitals and accents apart.
        return $person?->slug === $slug ? $person : null;
    }

    public static function isPublic(Researcher $person): bool
    {
        return self::public()->whereKey($person->getKey())->exists();
    }
}
