<?php

namespace App\Http\Controllers;

use App\Database\SavedLibrary;
use App\Database\SavedSearches;
use App\Models\Publication;
use App\Search\PublicationQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The saved library (R2-10). Members keep it in their account; visitors are asked to sign in. */
class SavedController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_if($user && ! $user->can('use-member-area'), 403);

        $publications = $user
            ? $user->savedPublications()->published()->orderByPivot('created_at', 'desc')->orderBy('title')->get()
            : collect();

        // Newest first, the newest id first among searches saved in the same second.
        $searches = $user ? $user->savedSearches()->orderByDesc('created_at')->orderByDesc('id')->get() : collect();

        return response()->view('saved.index', ['publications' => $publications, 'searches' => $searches, 'member' => (bool) $user])
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, SavedLibrary $library, string $slug): RedirectResponse
    {
        $publication = Publication::published()->where('slug', $slug)->firstOrFail();

        $message = match ($library->add($request->user(), $publication)) {
            'full' => 'Your library is full at '.SavedLibrary::LIMIT.' publications. Remove one to save another.',
            default => 'Saved to your library.',
        };

        return $this->back($request, $publication, $message);
    }

    public function destroy(Request $request, SavedLibrary $library, string $slug): RedirectResponse
    {
        // Only from the member's own library, at any status: an entry hidden since saving it can
        // still be removed, and other hidden entries stay as unknown as addresses that never existed.
        $publication = $request->user()->savedPublications()->where('slug', $slug)->firstOrFail();
        $library->remove($request->user(), $publication);

        return $this->back($request, $publication, 'Removed from your library.');
    }

    /**
     * A member moves the list kept in the browser into the account (R2-11, R2-12). Only after the
     * member pressed the button. Nothing is logged: the slugs and the search words say what a person reads.
     */
    public function move(Request $request, SavedLibrary $library, SavedSearches $searches): RedirectResponse
    {
        $nothing = 'There was nothing to move.';
        $request->validate([
            'slugs' => ['required_without:searches', 'array', 'max:'.SavedLibrary::BROWSER_LIMIT],
            'slugs.*' => ['required', 'string', 'max:120'],
            'searches' => ['required_without:slugs', 'array', 'max:'.SavedSearches::BROWSER_LIMIT],
            // A search as address parameters: letters of other scripts take up to 12 characters each once encoded.
            'searches.*' => ['required', 'string', 'max:4000'],
        ], [
            'slugs.required_without' => $nothing,
            'slugs.array' => $nothing,
            'slugs.max' => 'The list in this browser holds more than '.SavedLibrary::BROWSER_LIMIT.' publications. Nothing was moved.',
            'slugs.*.required' => $nothing,
            'slugs.*.string' => $nothing,
            'slugs.*.max' => $nothing,
            'searches.required_without' => $nothing,
            'searches.array' => $nothing,
            'searches.max' => 'The list in this browser holds more than '.SavedSearches::BROWSER_LIMIT.' searches. Nothing was moved.',
            'searches.*.required' => $nothing,
            'searches.*.string' => $nothing,
            'searches.*.max' => $nothing,
        ]);

        $submitted = array_values(array_unique($request->input('slugs', [])));
        $valid = array_values(array_filter($submitted, fn (string $slug) => preg_match('/\A[a-z0-9-]{1,120}\z/', $slug) === 1));

        // A published entry counts as itself; a merged one as the entry it was merged into, if that is published.
        $resolved = [];
        foreach (Publication::whereIn('slug', $valid)->with('mergedInto')->get() as $publication) {
            $target = $publication->isPublished() ? $publication : ($publication->mergedInto?->isPublished() ? $publication->mergedInto : null);
            if ($target) {
                $resolved[$publication->slug] = $target;
            }
        }

        // The browser lists the newest first: when the library cannot take all, the first ones go in.
        $resolved = collect($submitted)->filter(fn (string $slug) => isset($resolved[$slug]))->mapWithKeys(fn (string $slug) => [$slug => $resolved[$slug]])->all();

        $result = $library->addMany($request->user(), collect($resolved)->unique('id'));
        $moved = $result['added'] + $result['already'];
        $leftOut = count($submitted) - count($resolved);

        // The searches: keys that are not a hash, and searches with no word or filter, are left out.
        $queries = [];
        foreach ((array) $request->input('searches', []) as $key => $value) {
            $key = (string) $key;
            if (preg_match('/\A[0-9a-f]{64}\z/', $key) !== 1 || ! is_string($value)) {
                continue;
            }
            // A search has at most 9 parameters: more is not from the script, and parse_str would warn at max_input_vars.
            if (substr_count($value, '&') > 20) {
                continue;
            }
            parse_str($value, $input);
            $query = PublicationQuery::fromArray($input, member: false);
            if (! $query->isEmpty()) {
                $queries[$key] = $query;
            }
        }
        $found = $searches->addMany($request->user(), $queries);
        $movedSearches = $found['added'] + $found['already'];

        $total = $moved + $movedSearches;
        $message = $total === 0
            ? 'Nothing was moved.'
            : ($total === 1 ? 'Your saved item is now in your account.' : 'Your '.$total.' saved items are now in your account.');
        if ($leftOut > 0) {
            $message .= ' '.($leftOut === 1 ? '1 was' : $leftOut.' were').' no longer in the database and '.($leftOut === 1 ? 'was' : 'were').' left out and removed from this browser.';
        }
        if ($result['full'] > 0) {
            $message .= ' Your library is full at '.SavedLibrary::LIMIT.' publications. '.$result['full'].' stay in this browser.';
        }
        if ($found['full'] > 0) {
            $message .= ' Your library is full at '.SavedSearches::LIMIT.' searches. '.$found['full'].' stay in this browser.';
        }

        // The page names what the browser forgets: everything that was sent, also what was left out, but not what a full library
        // refused. What another tab saved after the page was loaded was never sent, so it stays (R2-30). The array is the marker of a move.
        $refused = collect($resolved)->filter(fn (Publication $p) => in_array($p->id, $result['refused'], true))->keys()->all();
        $forget = [
            'slugs' => array_values(array_diff($valid, $refused)),
            'searches' => array_values(array_diff(
                array_filter(array_map(strval(...), array_keys((array) $request->input('searches', []))), fn (string $key) => preg_match('/\A[0-9a-f]{64}\z/', $key) === 1),
                $found['refused'],
            )),
        ];

        return redirect()->to(route('saved').'#publications')->with('status', $message)->with('browser_forget', $forget);
    }

    /** Back to where the button was, at the same place, never to another site. */
    private function back(Request $request, Publication $publication, string $message): RedirectResponse
    {
        $target = $this->previousOnThisSite(route('database.show', $publication->slug));

        $anchor = match ($request->input('at')) {
            'row' => '#pub-'.$publication->id,
            'page' => '#keep',
            'saved' => '#publications',
            default => '',
        };

        return redirect()->to($target.$anchor)->with('status', $message)->with('saved_slug', $publication->slug);
    }
}
