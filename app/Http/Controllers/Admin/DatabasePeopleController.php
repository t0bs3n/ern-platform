<?php

namespace App\Http\Controllers\Admin;

use App\Atlas\People;
use App\Atlas\PeopleDesk;
use App\Atlas\SimilarPeople;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SeparateWorksRequest;
use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Support\SeenStamp;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * People in the Database tab (R9-13). Every route sits behind `can:manage-database`; deleting a row also needs an admin
 * and the password. The id stands in the address, never the name. The rules live in App\Atlas\PeopleDesk.
 */
class DatabasePeopleController extends Controller
{
    public const BUSY = 'Not saved: somebody else was working on the same person at that moment. Please press again.';

    public function index(Request $request): View
    {
        $q = is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 200) : '';
        $list = $request->query('list') === 'all' ? 'all' : 'check';
        $people = PeopleDesk::people($list, $q);

        return view('admin.database.people', [
            'q' => $q, 'list' => $list, 'people' => $people, 'counts' => PeopleDesk::counts(),
            'public' => People::public()->whereKey($people->pluck('id'))->pluck('researchers.id')->all(),
        ]);
    }

    public function show(Researcher $person): View
    {
        return view('admin.database.person', [
            'person' => $person, 'objected' => PeopleDesk::objected($person), 'public' => People::isPublic($person),
            'wantsOut' => PeopleDesk::wantsOut($person),
            'similar' => $person->state === Researcher::HELD ? SimilarPeople::objectorsLike($person) : SimilarPeople::othersLike($person),
            'seen' => PeopleDesk::stamp($person),
        ] + PeopleDesk::works($person));
    }

    public function objection(Researcher $person): View|RedirectResponse
    {
        if (PeopleDesk::objected($person)) {
            return $this->to($person->id, PeopleDesk::ALREADY_OUT);
        }

        return view('admin.database.person-objection', [
            'person' => $person, 'similar' => SimilarPeople::othersLike($person), 'seen' => PeopleDesk::stamp($person),
            'notes' => PublicationReport::open()->where('researcher_id', $person->id)
                ->where(fn ($either) => $either->where('about', '<>', PublicationReport::OBJECTION)->orWhereNotNull('note'))->count(),
        ] + PeopleDesk::works($person));
    }

    public function takeOut(Request $request, Researcher $person, PeopleDesk $desk): RedirectResponse
    {
        return $this->decide($person->id, fn () => $desk->takeOut($person->id, $request->post(SeenStamp::FIELD), $request->user()));
    }

    public function release(Request $request, Researcher $person, PeopleDesk $desk): RedirectResponse
    {
        return $this->decide($person->id, fn () => $desk->show($person->id, $request->post(SeenStamp::FIELD), $request->user()));
    }

    public function separate(SeparateWorksRequest $request, Researcher $person, PeopleDesk $desk): RedirectResponse
    {
        try {
            $done = $desk->separate($person->id, $request->works(), $request->newPerson(), $request->post(SeenStamp::FIELD), $request->user());
        } catch (QueryException|DeadlockException $e) {
            return $this->busy($person->id, $e)->withInput();
        }

        return $this->to($done['person'], $done['message']);
    }

    public function confirmDelete(Researcher $person): View
    {
        abort_unless(PeopleDesk::objected($person), 404);

        return view('admin.database.person-delete', ['person' => $person, 'seen' => PeopleDesk::stamp($person)]);
    }

    public function destroy(Request $request, Researcher $person, PeopleDesk $desk): RedirectResponse
    {
        try {
            $message = $desk->delete($person->id, $request->post(SeenStamp::FIELD), $request->user());
        } catch (QueryException|DeadlockException $e) {
            return $this->busy($person->id, $e);
        }

        return in_array($message, [PeopleDesk::OLD_PAGE, PeopleDesk::UNREAD], true) ? $this->to($person->id, $message) : redirect()->route('admin.database.people')->with('status', $message);
    }

    /** @param  callable(): string  $step */
    private function decide(int $id, callable $step): RedirectResponse
    {
        try {
            return $this->to($id, $step());
        } catch (QueryException|DeadlockException $e) {
            return $this->busy($id, $e);
        }
    }

    private function busy(int $id, QueryException|DeadlockException $e): RedirectResponse
    {
        // Never the message: it holds the name.
        Log::error('A change under People was refused by the database ('.class_basename($e).', '.($e->errorInfo[1] ?? 0).').');

        return $this->to($id, self::BUSY);
    }

    private function to(int $id, string $message): RedirectResponse
    {
        return redirect()->route('admin.database.people.show', $id)->with('status', $message);
    }
}
