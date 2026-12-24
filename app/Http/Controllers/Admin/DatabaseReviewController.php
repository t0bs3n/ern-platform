<?php

namespace App\Http\Controllers\Admin;

use App\Database\QueueOutcome;
use App\Database\ReviewList;
use App\Http\Controllers\Controller;
use App\Models\Publication;
use App\Support\SeenStamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The review list of the Database tab (R9-12). Every route sits behind `can:manage-database`. Nothing is decided for more
 * than one work at once.
 */
class DatabaseReviewController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $filters = ReviewList::filters($request);
        $works = ReviewList::works($filters)->appends($this->query($filters));
        $decided = ReviewList::decidedRecently()->withQueryString();
        // The last work of the last page was just decided or undone.
        if ($works->currentPage() > $works->lastPage() || $decided->currentPage() > $decided->lastPage()) {
            $request->session()->reflash();
            $pages = ['page' => min($works->currentPage(), $works->lastPage()), 'decided' => min($decided->currentPage(), $decided->lastPage())];

            return redirect()->route('admin.database.review', $this->query($filters) + array_filter($pages, fn (int $page) => $page > 1));
        }

        return view('admin.database.review', [
            'filters' => $filters,
            'query' => $this->query($filters),
            'counts' => ReviewList::counts(),
            'works' => $works,
            'decided' => $decided,
        ]);
    }

    public function decide(Request $request, Publication $publication, ReviewList $list): RedirectResponse
    {
        $outcome = $list->decide($publication->id, $request->post('decision'), $request->only(['topics', SeenStamp::FIELD, ReviewList::SEEN_TOPICS]), $request->user());

        return $this->done($request, $outcome, $publication->id);
    }

    public function undo(Request $request, Publication $publication, ReviewList $list): RedirectResponse
    {
        return $this->done($request, $list->undo($publication->id, $request->post(SeenStamp::FIELD), $request->user()), $publication->id);
    }

    /** Back to the same list, filters and page. The address is made again from checked values. */
    private function done(Request $request, QueueOutcome $outcome, int $id): RedirectResponse
    {
        $query = $this->query(ReviewList::filters($request));
        foreach (['page', 'decided'] as $key) {
            $page = filter_var($request->query($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 100000]]);
            if ($page !== false) {
                $query[$key] = $page;
            }
        }
        $back = redirect()->route('admin.database.review', $query)->with('status', $outcome->message);

        return $outcome->errors === null ? $back : $back->withErrors($outcome->errors, 'work'.$id)->withInput($outcome->fields);
    }

    /**
     * @param  array{list: string, q: string, topic: ?string, type: ?string, year: ?int}  $filters
     * @return array<string, string|int>
     */
    private function query(array $filters): array
    {
        return array_filter($filters, fn (mixed $value) => $value !== null && $value !== '');
    }
}
