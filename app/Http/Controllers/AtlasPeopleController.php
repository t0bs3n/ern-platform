<?php

namespace App\Http\Controllers;

use App\Atlas\People;
use App\Atlas\PersonMatch;
use App\Atlas\WorkPart;
use App\Members\AtlasLink;
use App\Models\Researcher;
use App\Support\Input;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The people of the atlas as plain pages (R9-23). Everything is read through App\Atlas\People. No answer says whether
 * somebody objected, is held or has too few works: such a person is as unknown as an invented name. Search engines are
 * told to leave these pages out (SecurityHeaders), and the session does not keep their addresses.
 */
class AtlasPeopleController extends Controller
{
    /** For names that do not begin with a letter from A to Z. */
    public const OTHER = 'other';

    private const PAGE = 100;

    public function index(Request $request): View
    {
        $q = trim(mb_substr(Input::text($request->query('q')), 0, 100));
        $letters = People::public()->toBase()->select(DB::raw('distinct substr(researchers.match_name, 1, 1) as letter'))->pluck('letter')
            ->map(fn ($letter) => self::letter((string) $letter))->unique()->all();
        $letter = strtolower(Input::text($request->query('letter')));
        $letter = in_array($letter, $letters, true) ? $letter : '';

        $people = People::public();
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $folded = PersonMatch::fold($word);
            $people->where(fn (Builder $either) => $either->whereRaw("researchers.name LIKE ? ESCAPE '!'", [Like::contains($word)])
                ->when($folded !== '', fn (Builder $also) => $also->orWhereRaw("researchers.match_name LIKE ? ESCAPE '!'", [Like::contains($folded)])));
        }
        if ($letter === self::OTHER) {
            $people->whereRaw("substr(researchers.match_name, 1, 1) not in ('".implode("','", range('a', 'z'))."')");
        } elseif ($letter !== '') {
            $people->whereRaw('substr(researchers.match_name, 1, 1) = ?', [$letter]);
        }
        // In the order of the family names: "van der Test" stands under T.
        $people = $people->orderBy('researchers.match_name')->orderBy('researchers.name')->orderBy('researchers.slug')
            ->paginate(self::PAGE)->appends(array_filter(['q' => $q, 'letter' => $letter], filled(...)));
        abort_if($people->currentPage() > $people->lastPage(), 404);

        return view('atlas.people', ['people' => $people, 'q' => $q, 'letter' => $letter, 'letters' => $letters]);
    }

    public function show(Request $request, string $slug): View
    {
        $person = People::find($slug);
        abort_if(! $person instanceof Researcher, 404);
        $part = new WorkPart('person', $person->id);
        $numbers = $part->numbers();

        // For signed-in members only (R9-25). A guest's page is made without a look at the members.
        $member = $request->user()?->can('use-member-area') ? $request->user() : null;

        return view('atlas.person', [
            'member' => $member, 'linked' => $member === null ? null : AtlasLink::memberOf($person),
            'person' => $person, 'numbers' => $numbers, 'recent' => WorkPart::recent(), 'works' => $part->paged($numbers['works']),
            'topics' => $part->count('topic'), 'people' => $part->people(20),
        ]);
    }

    private static function letter(string $first): string
    {
        return preg_match('/\A[a-z]\z/', $first) === 1 ? $first : self::OTHER;
    }
}
