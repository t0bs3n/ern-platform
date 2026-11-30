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
