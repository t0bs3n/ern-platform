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

        return $words === [] ? collect() : self::like($person, Researcher::query()
            ->where(function ($query) use ($words): void {
                foreach ($words as $word) {
                    $query->orWhereRaw("match_name LIKE ? ESCAPE '!'", [Like::contains($word)]);
                }
            })->orderBy('name')->orderBy('id')->limit(self::MOST)->get());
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
