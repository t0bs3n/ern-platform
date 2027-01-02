<?php

namespace App\Http\Controllers\Admin;

use App\Database\CandidateQueue;
use App\Database\ClassifierStatus;
use App\Database\QueueOutcome;
use App\Database\SearchStatus;
use App\Http\Controllers\Controller;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The queue of the Database tab (R2-17): the Database Lead checks each found article and
 * publishes it with a topic or discards it, and can undo either for 7 days. Every route sits
 * behind `can:manage-database`. Nothing is published except by a POST from this controller.
 */
class DatabaseQueueController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        $waiting = CandidateQueue::waiting()->with('publication.workTopics')->paginate(30, ['*'], 'page')->withQueryString();
        $decided = CandidateQueue::decidedRecently()->paginate(30, ['*'], 'decided')->withQueryString();
        // The last article of the last page was just decided or undone.
        if ($waiting->currentPage() > $waiting->lastPage() || $decided->currentPage() > $decided->lastPage()) {
            $request->session()->reflash();
            $pages = ['page' => min($waiting->currentPage(), $waiting->lastPage()), 'decided' => min($decided->currentPage(), $decided->lastPage())];

            return redirect()->route('admin.database.queue', array_filter($pages, fn (int $page) => $page > 1));
        }

        return view('admin.database.queue', [
            'waiting' => $waiting,
            'inReview' => CandidateQueue::waitingForReview($waiting->items()),
            'sameTitle' => CandidateQueue::sameTitle($waiting->items()),
            'decided' => $decided,
            'pages' => self::pages($request),
            'search' => SearchStatus::all(),
            'classifier' => ClassifierStatus::forAdmin(),
        ]);
    }

    /** "Check and edit before publishing": the candidate's details as a form. */
    public function check(Request $request, PublicationCandidate $candidate): View|RedirectResponse
    {
        if ($candidate->status !== PublicationCandidate::NEW) {
            return redirect()->route('admin.database.queue', self::pages($request))->with('status', 'Nothing changed: this article was already decided.');
        }

        // Published once and undone: the entry with the corrections made since fills the form, not the details as they were found (R2-30).
        $entry = $candidate->publication_id ? Publication::where('status', '!=', Publication::MERGED)->find($candidate->publication_id) : null;
        $entry ??= new Publication([
            'type' => $candidate->type, 'title' => $candidate->title, 'authors' => $candidate->authors, 'year' => $candidate->year,
            'venue' => $candidate->venue, 'doi' => $candidate->doi, 'url' => $candidate->url, 'language' => $candidate->language,
            'open_access' => $candidate->open_access,
        ]);

        return view('admin.database.queue-check', [
            'candidate' => $candidate, 'entry' => $entry, 'pages' => self::pages($request),
            'sameTitle' => CandidateQueue::sameTitle([$candidate])[$candidate->id] ?? null,
        ]);
    }

    public function publish(Request $request, PublicationCandidate $candidate, CandidateQueue $queue): RedirectResponse
    {
        $outcome = $queue->publish($candidate, $request->only(['type', 'title', 'authors', 'year', 'venue', 'doi', 'url', 'language', 'open_access', 'topic', 'topics', 'themes', 'method', 'countries', 'seen']), $request->user());

        if ($outcome->errors !== null) {
            return redirect()->route('admin.database.queue.check', ['candidate' => $candidate] + self::pages($request))
                ->withErrors($outcome->errors)->withInput($outcome->fields)->with('status', $outcome->message);
        }

        return $this->done($request, $outcome);
    }

    public function reject(Request $request, PublicationCandidate $candidate, CandidateQueue $queue): RedirectResponse
    {
        return $this->done($request, $queue->reject($candidate, $request->user()));
    }

    public function undo(Request $request, PublicationCandidate $candidate, CandidateQueue $queue): RedirectResponse
    {
        return $this->done($request, $queue->undo($candidate, $request->user()));
    }

    /** Back to the same pages of the two lists (R1-95). */
    private function done(Request $request, QueueOutcome $outcome): RedirectResponse
    {
        return redirect()->route('admin.database.queue', self::pages($request))->with('status', $outcome->message);
    }

    /**
     * The pages of the two lists in the address, made again from checked values. The list of works to check (DatabaseReviewController) has the same two.
     *
     * @return array<string, int>
     */
    public static function pages(Request $request): array
    {
        $pages = [];
        foreach (['page', 'decided'] as $key) {
            $page = filter_var($request->query($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 100000]]);
            if ($page !== false) {
                $pages[$key] = $page;
            }
        }

        return $pages;
    }
}
