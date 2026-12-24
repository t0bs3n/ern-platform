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
    public function index(): View
    {
        $waiting = CandidateQueue::waiting()->with('publication.workTopics')->paginate(30, ['*'], 'page')->withQueryString();

        return view('admin.database.queue', [
            'waiting' => $waiting,
            'inReview' => CandidateQueue::waitingForReview($waiting->items()),
            'decided' => CandidateQueue::decidedRecently()->paginate(30, ['*'], 'decided')->withQueryString(),
            'search' => SearchStatus::all(),
            'classifier' => ClassifierStatus::forAdmin(),
        ]);
    }

    /** "Check and edit before publishing": the candidate's details as a form. */
    public function check(PublicationCandidate $candidate): View|RedirectResponse
    {
        if ($candidate->status !== PublicationCandidate::NEW) {
            return redirect()->route('admin.database.queue')->with('status', 'Nothing changed: this article was already decided.');
        }

        // Published once and undone: the entry with the corrections made since fills the form, not the details as they were found (R2-30).
        $entry = $candidate->publication_id ? Publication::where('status', '!=', Publication::MERGED)->find($candidate->publication_id) : null;
        $entry ??= new Publication([
            'type' => $candidate->type, 'title' => $candidate->title, 'authors' => $candidate->authors, 'year' => $candidate->year,
            'venue' => $candidate->venue, 'doi' => $candidate->doi, 'url' => $candidate->url, 'language' => $candidate->language,
            'open_access' => $candidate->open_access,
        ]);

        return view('admin.database.queue-check', ['candidate' => $candidate, 'entry' => $entry]);
    }

    public function publish(Request $request, PublicationCandidate $candidate, CandidateQueue $queue): RedirectResponse
    {
        $outcome = $queue->publish($candidate, $request->only(['type', 'title', 'authors', 'year', 'venue', 'doi', 'url', 'language', 'open_access', 'topic', 'topics', 'themes', 'method', 'countries', 'seen']), $request->user());

        if ($outcome->errors !== null) {
            return redirect()->route('admin.database.queue.check', $candidate)
                ->withErrors($outcome->errors)->withInput($outcome->fields)->with('status', $outcome->message);
        }

        return $this->done($outcome);
    }

    public function reject(Request $request, PublicationCandidate $candidate, CandidateQueue $queue): RedirectResponse
    {
        return $this->done($queue->reject($candidate, $request->user()));
    }

    public function undo(Request $request, PublicationCandidate $candidate, CandidateQueue $queue): RedirectResponse
    {
        return $this->done($queue->undo($candidate, $request->user()));
    }

    private function done(QueueOutcome $outcome): RedirectResponse
    {
        return redirect()->route('admin.database.queue')->with('status', $outcome->message);
    }
}
