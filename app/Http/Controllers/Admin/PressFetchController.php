<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PressSource;
use App\Press\CollectResult;
use App\Press\PressCollector;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;

/**
 * "Collect now" on one press source (R6-03): runs the same code as the daily command for that one source. The route carries
 * can:edit-content and the throttle `press-fetch`; the check is made again here. No input is read except the CSRF token.
 * The answer is always a redirect to the list, with a plain sentence. Nothing an editor decided changed, so no content_log line.
 */
class PressFetchController extends Controller
{
    public function __invoke(PressSource $source, PressCollector $collector): RedirectResponse
    {
        abort_unless(Gate::allows('edit-content'), 403);

        $result = $collector->collect($source->id);

        return redirect()->route('admin.content.press.sources.index')->with('status', $this->sentence($source, $result));
    }

    private function sentence(PressSource $source, CollectResult $result): string
    {
        return match ($result->state) {
            CollectResult::COLLECTED => 'Collected: '.$result->new.($result->new === 1 ? ' new headline.' : ' new headlines.'),
            CollectResult::PROBLEM => (string) $source->fresh()?->problemSentence(),
            CollectResult::PAUSED => 'This source is paused. Resume it first.',
            CollectResult::BUSY => 'This source is being collected right now. Please try again in a minute.',
            default => 'This source is not in the list any more.',
        };
    }
}
