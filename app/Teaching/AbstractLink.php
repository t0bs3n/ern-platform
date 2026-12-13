<?php

namespace App\Teaching;

use App\Models\ConferenceAbstract;
use App\Models\TeachingUnit;
use App\Support\Like;
use Illuminate\Support\Collection;

/**
 * The link between a teaching unit and the abstract of its talk (R4-21). A link is shown on a public page only when
 * the unit and the abstract are both public and neither title is withheld. Every check is made again here, for rows
 * written past the model (a raw query, an old backup).
 */
final class AbstractLink
{
    public const NOT_PUBLIC = 'Choose an abstract from the search. Only published abstracts can be linked.';

    public const WITHHELD = 'This talk is not linked. Its abstract stays on the conference pages only.';

    public const TAKEN = 'That abstract is linked to another teaching unit already.';

    public const SEARCH_LIMIT = 10;

    /** The abstract a public unit links to, or null. For the unit page and the teacher guide. */
    public static function abstractOf(TeachingUnit $unit): ?ConferenceAbstract
    {
        if ($unit->conference_abstract_id === null || ! $unit->isPublic()) {
            return null;
        }
        $abstract = ConferenceAbstract::public()->whereKey($unit->conference_abstract_id)
            ->with('conference:id,slug,name,status')->first(['id', 'conference_id', 'title', 'status']);

        return $abstract !== null && $abstract->conference !== null && ! $abstract->isWithheld() ? $abstract : null;
    }

    /** The public unit of an abstract, or null. For the abstract page. */
    public static function unitOf(ConferenceAbstract $abstract): ?TeachingUnit
    {
        if ($abstract->isWithheld()) {
            return null;
        }
        $unit = TeachingUnit::public()->where('conference_abstract_id', $abstract->id)
            ->first(['id', 'slug', 'title', 'status', 'permission_recording', 'conference_abstract_id']);

        return $unit !== null && $unit->isPublic() ? $unit : null;
    }

    /** True when the abstract may be linked: published, in a public conference, title not withheld. */
    public static function mayLink(?ConferenceAbstract $abstract): bool
    {
        return $abstract !== null && $abstract->isPublic() && ! $abstract->isWithheld();
    }

    /**
     * The search of the editor: public abstracts whose title or byline holds the words, not linked to a unit yet,
     * withheld titles left out. At most ten.
     *
     * @return Collection<int, ConferenceAbstract>
     */
    public static function search(string $q): Collection
    {
        if ($q === '') {
            return collect();
        }
        $pattern = Like::contains($q);

        return ConferenceAbstract::public()
            ->whereDoesntHave('teachingUnit')
            ->where(fn ($w) => $w->whereRaw("conference_abstracts.title LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("conference_abstracts.byline LIKE ? ESCAPE '!'", [$pattern]))
            ->with('conference:id,name,slug')
            ->orderBy('conference_id')->orderBy('position')->orderBy('id')
            ->limit(60)->get(['id', 'conference_id', 'title', 'byline', 'status'])
            ->reject(fn (ConferenceAbstract $a) => $a->isWithheld())
            ->take(self::SEARCH_LIMIT)->values();
    }
}
