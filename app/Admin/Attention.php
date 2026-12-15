<?php

namespace App\Admin;

use App\Assembly\AssemblyAttention;
use App\Backup\BackupCopy;
use App\Conference\SubmissionAttention;
use App\Database\CandidateQueue;
use App\Database\SearchStatus;
use App\Models\MembershipApplication;
use App\Models\News;
use App\Models\Notice;
use App\Models\PublicationReport;
use App\Models\User;
use App\Teaching\ProposalQueue;
use App\Teaching\TeachingAttention;
use Illuminate\Support\Facades\Gate;

/**
 * "Needs attention" on the admin overview (R1-16): the open queues, each shown only to
 * the people whose roles cover it. Later releases add their queues here.
 */
final class Attention
{
    /**
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    public function forCurrentUser(): array
    {
        $items = [];

        if (Gate::allows('manage-members')) {
            $open = MembershipApplication::where('status', MembershipApplication::OPEN)->count();
            if ($open > 0) {
                $items[] = ['text' => $open.' membership application'.($open > 1 ? 's wait' : ' waits').' for the board', 'owner' => 'Board', 'action' => 'Confirm or decline', 'url' => route('admin.members.index')];
            }
            $waiting = User::whereNotNull('approved_at')->whereNull('membership_ended_at')->whereNotNull('membership_end_requested_at');
            $leaving = (clone $waiting)->count();
            if ($leaving > 0) {
                $oldest = $waiting->orderBy('membership_end_requested_at')->orderBy('id')->first();
                $url = route('admin.members.show', $oldest);
                $items[] = ['text' => $leaving.' '.($leaving > 1 ? 'members have' : 'member has').' left and '.($leaving > 1 ? 'wait' : 'waits').' to be ended', 'owner' => 'Admin', 'action' => 'Open the member', 'url' => $url];
                if ($oldest->membership_end_requested_at->lt(now()->subDays(21))) {
                    // Data protection law allows one month: the warning goes first.
                    array_unshift($items, ['text' => 'A member left more than 21 days ago and is not ended yet. Data protection law allows one month.', 'owner' => 'Admin', 'action' => 'Open the member', 'url' => $url]);
                }
            }
            array_push($items, ...app(AssemblyAttention::class)->memberLines(now()));
        }

        if (Gate::allows('run-assembly')) {
            array_push($items, ...app(AssemblyAttention::class)->assemblyLines(now()));
        }

        if (Gate::allows('manage-teaching')) {
            array_push($items, ...app(TeachingAttention::class)->lines(now()));
        }

        // R5-17: each line asks for its own role inside (conference team, final editor, reviewer).
        if ($user = auth()->user()) {
            array_push($items, ...app(SubmissionAttention::class)->lines($user));
        }

        if (Gate::allows('manage-database')) {
            $queued = CandidateQueue::openCount();
            if ($queued > 0) {
                $items[] = ['text' => $queued.' new '.($queued > 1 ? 'articles wait' : 'article waits').' for a check', 'owner' => 'Database Lead', 'action' => 'Check', 'url' => route('admin.database.queue')];
            }
            $reports = PublicationReport::where('status', PublicationReport::OPEN)->count();
            if ($reports > 0) {
                $items[] = ['text' => $reports.' problem report'.($reports > 1 ? 's wait' : ' waits'), 'owner' => 'Database Lead', 'action' => 'Read the notes', 'url' => route('admin.database.reports')];
            }
            $failing = SearchStatus::longestFailure();
            if ($failing >= SearchStatus::WARN_AFTER_DAYS) {
                $items[] = ['text' => 'The search for new articles has failed for '.$failing.' days', 'owner' => 'Database Lead', 'action' => 'Open the queue', 'url' => route('admin.database.queue')];
            }
        }

        if (Gate::allows('edit-content')) {
            $drafts = News::where('status', News::DRAFT)->count();
            if ($drafts > 0) {
                $items[] = ['text' => $drafts.' news '.($drafts > 1 ? 'posts are' : 'post is').' still a draft', 'owner' => 'Editor', 'action' => 'Open the content', 'url' => route('admin.tab', 'content')];
            }
            $noticeDrafts = Notice::where('status', Notice::DRAFT)->count();
            if ($noticeDrafts > 0) {
                $items[] = ['text' => $noticeDrafts.' '.($noticeDrafts > 1 ? 'notices are' : 'notice is').' still a draft', 'owner' => 'Editor', 'action' => 'Open the content', 'url' => route('admin.tab', 'content')];
            }
        }

        if (Gate::allows('administer') && ($overdue = BackupCopy::overdueSentence()) !== null) {
            $items[] = ['text' => $overdue, 'owner' => 'Admin', 'action' => 'Open System', 'url' => route('admin.tab', 'system')];
        }

        return $items;
    }

    /**
     * The number tiles, each only for the roles it belongs to.
     *
     * @return list<array{count: int, label: string, url: string}>
     */
    public function tilesForCurrentUser(): array
    {
        $tiles = [];
        if (Gate::allows('manage-members')) {
            $tiles[] = ['count' => MembershipApplication::where('status', MembershipApplication::OPEN)->count(), 'label' => 'Applications to confirm', 'url' => route('admin.members.index')];
        }
        if (Gate::allows('manage-database')) {
            $tiles[] = ['count' => CandidateQueue::openCount(), 'label' => 'Articles to check', 'url' => route('admin.database.queue')];
        }
        if (Gate::allows('manage-teaching')) {
            $tiles[] = ['count' => ProposalQueue::toAnswerCount(), 'label' => 'Proposals to answer', 'url' => route('admin.teaching.proposals')];
        }
        if (Gate::allows('manage-members')) {
            $tiles[] = ['count' => User::whereNotNull('approved_at')->count(), 'label' => 'Members', 'url' => route('admin.members.index')];
        }
        if (Gate::allows('edit-content')) {
            $tiles[] = ['count' => News::where('status', News::DRAFT)->count() + Notice::where('status', Notice::DRAFT)->count(), 'label' => 'Drafts', 'url' => route('admin.tab', 'content')];
        }

        return $tiles;
    }
}
