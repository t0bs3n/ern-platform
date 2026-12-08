<?php

namespace App\Http\Controllers;

use App\Database\SavedLibrary;
use App\Models\Publication;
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

        return response()->view('saved.index', ['publications' => $publications, 'member' => (bool) $user])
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
     * A member moves the list kept in the browser into the account (R2-11). Only after the member
     * pressed the button. Nothing is logged: the slugs say what a person reads.
     */
    public function move(Request $request, SavedLibrary $library): RedirectResponse
    {
        $request->validate([
            'slugs' => ['required', 'array', 'max:'.SavedLibrary::BROWSER_LIMIT],
            'slugs.*' => ['required', 'string', 'max:120'],
        ], [
            'slugs.required' => 'There was nothing to move.',
            'slugs.array' => 'There was nothing to move.',
            'slugs.max' => 'The list in this browser holds more than '.SavedLibrary::BROWSER_LIMIT.' publications. Nothing was moved.',
            'slugs.*.required' => 'There was nothing to move.',
            'slugs.*.string' => 'There was nothing to move.',
            'slugs.*.max' => 'There was nothing to move.',
        ]);

        $submitted = array_values(array_unique($request->input('slugs')));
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

        $message = $moved === 0
            ? 'Nothing was moved.'
            : ($moved === 1 ? 'Your saved item is now in your account.' : 'Your '.$moved.' saved items are now in your account.');
        if ($leftOut > 0) {
            $message .= ' '.($leftOut === 1 ? '1 was' : $leftOut.' were').' no longer in the database and '.($leftOut === 1 ? 'was' : 'were').' left out.';
        }
        if ($result['full'] > 0) {
            $message .= ' Your library is full at '.SavedLibrary::LIMIT.' publications. '.$result['full'].' stay in this browser.';
        }

        // The browser forgets everything the server took care of, and keeps what the full library refused.
        $keep = collect($resolved)->filter(fn (Publication $p) => in_array($p->id, $result['refused'], true))->keys()->all();
        $forget = array_values(array_diff($submitted, $keep));

        return redirect()->to(route('saved').'#publications')->with('status', $message)->with('browser_forget', $forget);
    }

    /** Back to where the button was, at the same place, never to another site. */
    private function back(Request $request, Publication $publication, string $message): RedirectResponse
    {
        $previous = url()->previous(route('database.show', $publication->slug));
        $own = url('/');
        $target = str_starts_with($previous, $own.'/') || $previous === $own
            ? strtok($previous, '#')
            : route('database.show', $publication->slug);

        $anchor = match ($request->input('at')) {
            'row' => '#pub-'.$publication->id,
            'page' => '#keep',
            'saved' => '#publications',
            default => '',
        };

        return redirect()->to($target.$anchor)->with('status', $message)->with('saved_slug', $publication->slug);
    }
}
