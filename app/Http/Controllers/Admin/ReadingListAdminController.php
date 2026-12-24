<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReadingListRequest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\ReadingList;
use App\Support\Like;
use App\Support\SeenStamp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Reading lists in the Database tab (R2-09): create, choose publications, order, publish and
 * delete. Deleting a list removes only the list, never a publication.
 */
class ReadingListAdminController extends Controller
{
    /** What the form shows and saves: an old page must not overwrite it (App\Support\SeenStamp, R1-78). */
    public const FORM_COLUMNS = ['name', 'note', 'order', 'position'];

    public function index(): View
    {
        return view('admin.database.lists', [
            'lists' => ReadingList::orderBy('position')->orderBy('name')->withCount('publications')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.database.list-form', ['list' => new ReadingList(['order' => ReadingList::NEWEST_FIRST]), 'q' => '', 'found' => collect()]);
    }

    public function store(ReadingListRequest $request): RedirectResponse
    {
        $list = new ReadingList($request->validated());
        $list->position = (int) ($request->validated('position') ?? (ReadingList::max('position') + 10));
        $list->slug = $this->uniqueSlug($list->name);
        $list->forceFill(['status' => ReadingList::DRAFT])->save();
        $this->log($request, $list, 'created');

        return redirect()->route('admin.database.lists.edit', $list)->with('status', 'The list is saved as a draft. Now choose its publications.');
    }

    public function edit(Request $request, ReadingList $list): View
    {
        $q = mb_substr(trim(is_string($request->query('q')) ? $request->query('q') : ''), 0, 200);
        $found = collect();
        if ($q !== '') {
            $pattern = Like::contains($q);
            $found = Publication::published()
                ->whereNotIn('id', $list->publications()->pluck('publications.id'))
                ->where(fn ($w) => $w->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("authors LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("doi LIKE ? ESCAPE '!'", [$pattern]))
                ->orderByDesc('year')->limit(10)->get();
        }

        return view('admin.database.list-form', ['list' => $list, 'q' => $q, 'found' => $found]);
    }

    public function update(ReadingListRequest $request, ReadingList $list): RedirectResponse
    {
        $list->fill($request->validated());
        $list->position = (int) ($request->validated('position') ?? $list->position);
        DB::transaction(function () use ($request, $list): void {
            SeenStamp::checkStored($request, $list, self::FORM_COLUMNS);
            $list->save();
            $this->log($request, $list, 'saved');
        });

        return redirect()->route('admin.database.lists.edit', $list)->with('status', 'Saved.');
    }

    public function add(Request $request, ReadingList $list): RedirectResponse
    {
        $request->validate(['publication_id' => ['required', 'integer']]);
        $publication = Publication::published()->findOrFail($request->integer('publication_id'));

        if ($list->publications()->whereKey($publication->id)->exists()) {
            return back()->with('status', 'It is in the list already.');
        }
        try {
            $list->publications()->attach($publication->id, ['added_at' => now()]);
        } catch (UniqueConstraintViolationException) {
            // "Add" pressed twice at the same moment: the first one added it.
            return back()->with('status', 'It is in the list already.');
        }
        $this->log($request, $list, 'added '.$publication->id);

        return back()->with('status', 'Added to the list.');
    }

    public function remove(Request $request, ReadingList $list, Publication $publication): RedirectResponse
    {
        if ($list->publications()->detach($publication->id) === 0) {
            return back()->with('status', 'Nothing changed: it was not in the list.');
        }
        $this->log($request, $list, 'removed '.$publication->id);

        return back()->with('status', 'Removed from the list.');
    }

    public function publish(Request $request, ReadingList $list): RedirectResponse
    {
        $list->forceFill(['status' => ReadingList::PUBLISHED])->save();
        $this->log($request, $list, 'published');

        return back()->with('status', 'Published. Everyone can read the list now.');
    }

    public function draft(Request $request, ReadingList $list): RedirectResponse
    {
        $list->forceFill(['status' => ReadingList::DRAFT])->save();
        $this->log($request, $list, 'back to draft');

        return back()->with('status', 'Back to draft. Only the Database tab shows the list now.');
    }

    public function confirmDelete(ReadingList $list): View
    {
        return view('admin.database.list-delete', ['list' => $list]);
    }

    public function destroy(Request $request, ReadingList $list): RedirectResponse
    {
        $name = $list->name;
        $this->log($request, $list, 'deleted');
        $list->delete();

        return redirect()->route('admin.database.lists')->with('status', 'The list "'.$name.'" is deleted. Its publications stay in the database.');
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name), 70, '') ?: 'list';
        $base = rtrim($base, '-');
        $slug = $base;
        for ($n = 2; ReadingList::where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** One log line: who changed which list, and what (ids and words only). */
    private function log(Request $request, ReadingList $list, string $what): void
    {
        DatabaseLog::write(DatabaseLog::LIST_CHANGED, $request->user()->id, null, null, 'list '.$list->id.' '.$what);
    }
}
