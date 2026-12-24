<?php

namespace App\Http\Controllers;

use App\Atlas\People;
use App\Atlas\WorkPart;
use App\Members\AtlasLink;
use App\Models\Researcher;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/** "This is me" on the page of a person in the atlas (R9-25). Routes carry auth and can:use-member-area. */
class AtlasMeController extends Controller
{
    public function show(Request $request, string $slug): View
    {
        $person = People::find($slug);
        abort_if(! $person instanceof Researcher, 404);

        return view('atlas.person-me', [
            'person' => $person, 'works' => (new WorkPart('person', $person->id))->numbers()['works'],
            'listed' => $request->user()->isInDirectory(),
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        try {
            $answer = AtlasLink::claim($request->user(), $slug);
        } catch (QueryException|DeadlockException $e) {
            // Class and code only: the message holds the ids.
            Log::warning('A link to the atlas could not be saved.', ['error' => $e::class, 'code' => $e->getCode()]);
            $answer = 'Not saved. Please press again.';
        }

        return redirect()->route('atlas.person', $slug)->with('status', $answer);
    }

    /** Under My details. No id in the address: a member can only remove their own link. */
    public function destroy(Request $request): RedirectResponse
    {
        AtlasLink::remove($request->user()->id);

        return redirect()->route('members.profile')->with('status', 'The link is removed.');
    }
}
