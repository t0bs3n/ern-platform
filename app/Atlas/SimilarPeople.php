<?php

namespace App\Atlas;

use App\Models\Researcher;
use App\Support\Like;
use Illuminate\Support\Collection;

/** Who has a similar name (R9-13). Only a hint for a person who looks: nothing is decided here. */
final class SimilarPeople
{
    /** More rows with one family name are never compared at once. */
    private const MOST = 500;

    /** @return Collection<int, Researcher> Everybody who objected and could be this person. */
    public static function objectorsLike(Researcher $person): Collection
    {
        return self::like($person, Researcher::query()->whereNotNull('objected_at')->orderBy('id')->get());
    }

    /** @return Collection<int, Researcher> Everybody else in the list who could be this person. */
    public static function othersLike(Researcher $person): Collection
    {
        $words = PersonMatch::familyWords((string) $person->name, (string) $person->family_name);

        if ($words === []) {
            return collect();
        }
        // The names written the same way first, then the other spellings, so that a frequent pattern never pushes out the plain ones (R1-86).
        $same = self::named(array_map(Like::contains(...), $words));
        $others = self::named(PersonMatch::familyPatterns((string) $person->name, (string) $person->family_name));

        return self::like($person, $same->concat($others)->unique('id')->sortBy([['name', 'asc'], ['id', 'asc']])->values());
    }

    /**
     * @param  list<string>  $patterns
     * @return Collection<int, Researcher>
     */
    private static function named(array $patterns): Collection
    {
        return $patterns === [] ? collect() : Researcher::query()
            ->where(function ($query) use ($patterns): void {
                foreach ($patterns as $pattern) {
                    $query->orWhereRaw("match_name LIKE ? ESCAPE '!'", [$pattern]);
                }
            })->orderBy('name')->orderBy('id')->limit(self::MOST)->get()->toBase();
    }

    /**
     * @param  Collection<int, Researcher>  $people
     * @return Collection<int, Researcher>
     */
    private static function like(Researcher $person, Collection $people): Collection
    {
        return $people->filter(fn (Researcher $other) => $other->id !== $person->id && PersonMatch::compare($person, $other) !== PersonMatch::DIFFERENT)->values();
    }
}
