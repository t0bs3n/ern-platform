<?php

namespace App\Atlas;

use App\Models\ConferenceAbstract;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Models\User;
use App\Support\Like;
use App\Support\SeenStamp;
use App\Teaching\WithdrawalRecord;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The people pages of the Database tab (R9-13): every rule about looking at a person and deciding about them.
 *
 * Locks are always taken in this order, as in App\Atlas\Work: the works, then the people by id, then their rows. A page
 * that is older than the row decides nothing.
 */
final class PeopleDesk
{
    public const OLD_PAGE = 'Nothing changed: somebody else changed this person since you opened the page. Look again, then decide.';

    public const UNREAD = 'Not deleted: there is an open note about this person. Read and close it under Reports first.';

    public const WANTS_OUT = 'Not shown: somebody asked that this person is not listed. Read the note under Reports first.';

    public const ALREADY_OUT = 'Nothing changed: this person was already taken out.';

    /** How many works can be ticked at a time. */
    public const MOST_WORKS = 200;

    /** Under load MariaDB ends some of two clashing changes; then the whole step runs again. */
    private const TRIES = 5;

    /** @return array<int|string, mixed> For withCount(): a merged entry is no work of its own. */
    public static function counted(): array
    {
        return ['publications' => fn (Builder $works) => $works->where('status', '!=', Publication::MERGED), 'abstracts'];
    }

    /** @return array{check: int, all: int} */
    public static function counts(): array
    {
        return ['check' => Researcher::query()->where('state', Researcher::HELD)->count(), 'all' => Researcher::query()->whereNull('objected_at')->count()];
    }

    /**
     * People who objected are in no list to browse. Only somebody who searches for the name finds them.
     *
     * @return LengthAwarePaginator<int, Researcher>
     */
    public static function people(string $list, string $q): LengthAwarePaginator
    {
        $query = Researcher::query()->withCount(self::counted());
        if ($q === '') {
            $list === 'check' ? $query->where('state', Researcher::HELD) : $query->whereNull('objected_at');
        }
        foreach (preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $folded = PersonMatch::fold($word);
            $query->where(fn (Builder $either) => $either->whereRaw("name LIKE ? ESCAPE '!'", [Like::contains($word)])
                ->when($folded !== '', fn (Builder $also) => $also->orWhereRaw("match_name LIKE ? ESCAPE '!'", [Like::contains($folded)])));
        }

        return $query->orderBy('family_name')->orderBy('name')->orderBy('id')->paginate(30)->withQueryString();
    }

    /**
     * The works of a person for the page. Merged entries are left out: the kept one has the person. ERN abstracts that
     * are not public are only counted, because drafts belong to the conference team.
     *
     * @return array{works: Collection<int, array{key: string, title: string, year: ?int, where: string, url: string, tag: ?string}>, others: int}
     */
    public static function works(Researcher $person): array
    {
        $publications = $person->publications()->where('status', '!=', Publication::MERGED)
            ->get(['publications.id', 'title', 'year', 'venue', 'status', 'review'])
            ->map(fn (Publication $work) => [
                'key' => 'publication-'.$work->id, 'title' => (string) $work->title, 'year' => $work->year, 'where' => (string) $work->venue,
                'url' => route('admin.database.edit', $work->id),
                'tag' => $work->isPublished() ? ($work->awaitsReview() ? 'Not reviewed yet' : null) : 'Hidden',
            ])->all();
        $abstracts = $person->abstracts()->with('conference')->get(['conference_abstracts.id', 'conference_id', 'title', 'status']);
        $public = $abstracts->filter(fn (ConferenceAbstract $work) => $work->isPublic())->map(fn (ConferenceAbstract $work) => [
            'key' => 'abstract-'.$work->id, 'title' => (string) $work->title, 'year' => $work->conference->start_date?->year, 'where' => (string) $work->conference->name,
            'url' => route('conferences.abstract', [$work->conference->slug, $work->id]), 'tag' => null,
        ]);

        return [
            'works' => collect([...$publications, ...$public])->sortBy([['year', 'desc'], ['title', 'asc'], ['key', 'asc']])->values(),
            'others' => $abstracts->count() - $public->count(),
        ];
    }

    /** What a page showed: the person, their works, and who objected and could be the same. */
    public static function stamp(Researcher $person): string
    {
        $works = DB::table('work_researchers')->where('researcher_id', $person->id)->get(['work_type', 'work_id'])
            ->map(fn ($row) => $row->work_type.'-'.$row->work_id)->sort()->values()->all();

        return SeenStamp::of($person, ['name', 'family_name', 'institution', 'state'], [$works, SimilarPeople::objectorsLike($person)->pluck('id')->all()]);
    }

    /** Is there an open objection from the form of the atlas (R9-24)? */
    public static function wantsOut(Researcher $person): bool
    {
        return PublicationReport::open()->where('about', PublicationReport::OBJECTION)->where('researcher_id', $person->id)->exists();
    }

    /** "Take out for good", also for "The same person". */
    public function takeOut(int $id, mixed $seen, User $user): string
    {
        return DB::transaction(function () use ($id, $seen, $user): string {
            $person = Researcher::query()->lockForUpdate()->findOrFail($id);
            if (self::objected($person)) {
                return self::ALREADY_OUT;
            }
            if (! self::same($seen, $person)) {
                return self::OLD_PAGE;
            }
            $works = DB::table('work_researchers')->where('researcher_id', $id)->count();
            Objection::store($person);
            DatabaseLog::write(DatabaseLog::PERSON_OBJECTED, $user->id, detail: 'person '.$id.', '.self::number($works));

            return 'Taken out. This person is no longer named in the atlas, also after a later import.';
        }, self::TRIES);
    }

    /** "A different person: show", for somebody who was held because of the name. */
    public function show(int $id, mixed $seen, User $user): string
    {
        return DB::transaction(function () use ($id, $seen, $user): string {
            $person = Researcher::query()->lockForUpdate()->findOrFail($id);
            if (self::objected($person)) {
                return self::ALREADY_OUT;
            }
            if ($person->state !== Researcher::HELD || ! self::same($seen, $person)) {
                return self::OLD_PAGE;
            }
            if (self::wantsOut($person)) {
                return self::WANTS_OUT;
            }
            $person->forceFill(['state' => Researcher::SHOWN, 'released_at' => now()])->save();
            DatabaseLog::write(DatabaseLog::PERSON_SHOWN, $user->id, detail: 'person '.$id);
            DB::afterCommit(fn () => WithdrawalRecord::appendResearcherSafely([[$id, Objection::createdAt($person), 'shown']]));
            BuildStatus::stale();

            return 'Shown. The person appears in the atlas when they have at least four public works.';
        }, self::TRIES);
    }

    /**
     * "These works are by somebody else": takes the ticked works away, and gives them to a new person if there is one.
     * From then on no import adds people to these works.
     *
     * @param  list<string>  $works  "publication-12", "abstract-3"
     * @param  array{name: string, family_name: string, institution: ?string}|null  $new
     * @return array{message: string, person: int} the message and the page to open
     */
    public function separate(int $id, array $works, ?array $new, mixed $seen, User $user): array
    {
        $ids = ['publication' => [], 'abstract' => []];
        foreach ($works as $key) {
            [$type, $work] = explode('-', $key);
            $ids[$type][] = (int) $work;
        }
        // Everybody of these works is locked at once and by id: setPeople() below then waits for nobody. Read before the transaction,
        // because its first plain read fixes what it sees: that must come after the locks.
        $around = DB::table('work_researchers')->where(function ($query) use ($ids): void {
            foreach ($ids as $type => $list) {
                $query->orWhere(fn ($part) => $part->where('work_type', $type)->whereIn('work_id', $list));
            }
        })->pluck('researcher_id')->all();

        return DB::transaction(function () use ($id, $ids, $around, $works, $new, $seen, $user): array {
            $locked = collect([
                ...Publication::query()->whereKey($ids['publication'])->orderBy('id')->lockForUpdate()->get(),
                ...ConferenceAbstract::query()->whereKey($ids['abstract'])->orderBy('id')->lockForUpdate()->get(),
            ]);
            $person = Researcher::query()->whereKey(array_unique([$id, ...$around]))->orderBy('id')->lockForUpdate()->get()->find($id);
            abort_if($person === null, 404);
            if (self::objected($person)) {
                return ['message' => self::ALREADY_OUT, 'person' => $id];
            }
            if (! self::same($seen, $person)) {
                return ['message' => self::OLD_PAGE, 'person' => $id];
            }
            ['works' => $shown, 'others' => $others] = self::works($person);
            if (array_diff($works, $shown->pluck('key')->all()) !== []) {
                return ['message' => self::OLD_PAGE, 'person' => $id];
            }
            if (count($works) >= $shown->count() + $others) {
                // The row keeps the id of the literature database: without works it would miss a later objection.
                throw ValidationException::withMessages(['works' => 'Leave at least one work with this person.']);
            }

            $other = null;
            if ($new !== null) {
                $held = SimilarPeople::objectorsLike((new Researcher)->forceFill($new))->isNotEmpty();
                $other = Researcher::createWithUniqueSlug($new, ['state' => $held ? Researcher::HELD : Researcher::SHOWN]);
            }
            foreach ($locked as $work) {
                $people = array_map(intval(...), $work->researchers()->lockForUpdate()->pluck('researchers.id')->all());
                $people = $other === null ? array_values(array_diff($people, [$id])) : array_map(fn (int $one) => $one === $id ? $other->id : $one, $people);
                $work->forceFill(['people_by_hand' => true])->save();
                $work->setPeople($people);
            }
            DatabaseLog::write(DatabaseLog::PERSON_UNLINKED, $user->id, detail: 'person '.$id.($other === null ? '' : ' to person '.$other->id).', '.self::number(count($works)));
            BuildStatus::stale();

            return ['person' => $other->id ?? $id, 'message' => match (true) {
                $other === null => 'Removed from this person: '.self::number(count($works)).'.',
                $other->state === Researcher::HELD => 'Moved to a new person, who stays hidden: the name fits somebody who does not want to be listed. Look under To check.',
                default => 'Moved to a new person: '.self::number(count($works)).'.',
            }];
        }, self::TRIES);
    }

    /** Only for somebody who objected, and only when the person asks for it: nothing keeps them out any longer. */
    public function delete(int $id, mixed $seen, User $user): string
    {
        return DB::transaction(function () use ($id, $seen, $user): string {
            $person = Researcher::query()->lockForUpdate()->findOrFail($id);
            abort_unless(self::objected($person), 404);
            if (! self::same($seen, $person)) {
                return self::OLD_PAGE;
            }
            // The notes go with the row, so somebody reads them first.
            if (PublicationReport::open()->where('researcher_id', $person->id)->whereNotNull('note')->exists()) {
                return self::UNREAD;
            }
            $person->delete();
            DatabaseLog::write(DatabaseLog::PERSON_DELETED, $user->id, detail: 'person '.$id);

            return 'The row is deleted.';
        }, self::TRIES);
    }

    /** The one rule for "this person objected" on a loaded row. It needs the columns state and objected_at. */
    public static function objected(Researcher $person): bool
    {
        return $person->state === Researcher::OBJECTED || $person->objected_at !== null;
    }

    public static function number(int $works): string
    {
        return $works.($works === 1 ? ' work' : ' works');
    }

    private static function same(mixed $seen, Researcher $person): bool
    {
        return is_string($seen) && hash_equals(self::stamp($person), $seen);
    }
}
