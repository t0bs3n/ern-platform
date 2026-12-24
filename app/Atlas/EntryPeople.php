<?php

namespace App\Atlas;

use App\Database\ApaAuthors;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * "People in the atlas" in the editor of an entry (R9-13). It suggests people whose name fits the author line. A
 * suggestion is never ticked by itself: two people can share a name.
 */
final class EntryPeople
{
    public const FIELD = 'people';

    /** The mark of what the form showed. */
    public const SEEN = 'seen_people';

    public const NOT_OFFERED = 'This person cannot be chosen any more. Reload the page.';

    private const MOST = 100;

    /**
     * @return array{people: Collection<int, Researcher>, current: list<int>, objected: bool} The current people and the
     *                                                                                        suggestions, in the order of the author line. `objected`: a name fits somebody who is not offered.
     */
    public static function of(Publication $entry): array
    {
        $current = array_map(intval(...), $entry->researchers()->pluck('researchers.id')->all());
        $names = self::matchNames((string) $entry->authors);
        $found = $names === [] ? collect() : Researcher::query()->withCount(PeopleDesk::counted())->whereIn('match_name', array_keys($names))->orderBy('id')->limit(self::MOST)->get();
        $missing = array_diff($current, $found->pluck('id')->all());
        $people = $found->concat($missing === [] ? [] : Researcher::query()->withCount(PeopleDesk::counted())->whereKey($missing)->get())->keyBy('id');

        $place = fn (Researcher $person): array => [
            // Somebody connected by hand can have another name than the line: after the others, in the order of before.
            $names[$person->match_name] ?? 1000, ($at = array_search($person->id, $current, true)) === false ? 1000 : $at, $person->id,
        ];

        return [
            'people' => $people->reject(PeopleDesk::objected(...))->sort(fn (Researcher $a, Researcher $b) => $place($a) <=> $place($b)),
            'current' => $current,
            'objected' => $people->contains(PeopleDesk::objected(...)),
        ];
    }

    /** @param  list<int>  $current */
    public static function stamp(array $current): string
    {
        sort($current);

        return hash('sha256', implode(' ', $current));
    }

    /**
     * Connects the ticked people. The caller holds the lock on the entry and has not changed it yet: the suggestions come
     * from the author line that the form showed.
     *
     * @param  mixed  $ticked  What the form sent. Null: the form has no such field, so nothing changes.
     */
    public static function save(Publication $entry, mixed $ticked, mixed $seen): void
    {
        if ($ticked === null) {
            return;
        }
        $ticked = array_values(array_unique(array_map(intval(...), array_filter((array) $ticked, fn (mixed $id) => is_string($id) && $id !== ''))));
        ['people' => $people, 'current' => $current] = self::of($entry);
        if (! is_string($seen) || ! hash_equals(self::stamp($current), $seen) || array_diff($ticked, $people->keys()->all()) !== []) {
            throw ValidationException::withMessages([self::FIELD => self::NOT_OFFERED]);
        }
        if (array_diff($ticked, $current) === [] && array_diff($current, $ticked) === []) {
            return;
        }

        // Somebody can object between the look above and this lock.
        $locked = Researcher::query()->whereKey(array_unique([...$ticked, ...$current]))->orderBy('id')->lockForUpdate()->get();
        if ($locked->whereIn('id', $ticked)->contains(PeopleDesk::objected(...)) || $locked->whereIn('id', $ticked)->count() !== count($ticked)) {
            throw ValidationException::withMessages([self::FIELD => self::NOT_OFFERED]);
        }
        $entry->forceFill(['people_by_hand' => true])->save();
        $entry->setPeople(array_values(array_intersect($people->keys()->all(), $ticked)));
        BuildStatus::stale();
    }

    /** @return array<string, int> "example a" => place in the author line */
    private static function matchNames(string $line): array
    {
        $authors = ApaAuthors::problem($line) === null ? ApaAuthors::names($line)['names'] : (preg_split('/\s*[;&]\s*/u', $line) ?: []);
        $names = [];
        foreach ($authors as $place => $author) {
            // "Example, A. B." or, in an older form, "Example, Alex". An organization has no comma.
            $parts = array_map(trim(...), explode(',', $author));
            if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
                continue;
            }
            // Written with and without its accents: Müllfeld, Mullfeld, Muellfeld.
            foreach ([$parts[0], ...PersonMatch::familyWords($parts[0], $parts[0])] as $family) {
                $names[PersonMatch::matchName($parts[1].' '.$family, $family)] ??= $place;
            }
        }

        return $names;
    }
}
