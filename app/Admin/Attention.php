<?php

namespace App\Admin;

use App\Assembly\AssemblyAttention;
use App\Atlas\BuildStatus;
use App\Backup\BackupCopy;
use App\Calendar\CalendarEntry;
use App\Conference\SubmissionAttention;
use App\Database\CandidateQueue;
use App\Database\SearchStatus;
use App\Members\MemberImportFile;
use App\Members\MembershipKindsFile;
use App\Models\MembershipApplication;
use App\Models\News;
use App\Models\Notice;
use App\Models\PressItem;
use App\Models\PressSource;
use App\Models\PublicationReport;
use App\Models\SystemValue;
use App\Models\User;
use App\Support\FormMailCap;
use App\Teaching\ProposalQueue;
use App\Teaching\TeachingAttention;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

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
            $objections = PublicationReport::open()->where('about', PublicationReport::OBJECTION)->selectRaw('count(*) as n, min(created_at) as oldest')->toBase()->first();
            if ((int) $objections->n > 0) {
                $late = Carbon::parse($objections->oldest)->lte(now()->subDays(PublicationReport::OBJECTION_WARN_DAYS));
                array_unshift($items, [
                    'text' => ((int) $objections->n === 1 ? '1 note says' : $objections->n.' notes say').' that somebody does not want to be listed in the atlas'
                        .($late ? '. The oldest has waited more than '.PublicationReport::OBJECTION_WARN_DAYS.' days. Data protection law allows one month.' : ''),
                    'owner' => 'Database Lead', 'action' => 'Read the notes', 'url' => route('admin.database.reports'),
                ]);
            }
            $reports = PublicationReport::open()->where('about', '<>', PublicationReport::OBJECTION)->count();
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
            array_push($items, ...$this->pressLines());
        }

        if (Gate::allows('administer') && ($digests = $this->digestLine()) !== null) {
            $items[] = $digests;
        }

        if (Gate::allows('administer') && ($overdue = BackupCopy::overdueSentence()) !== null) {
            $items[] = ['text' => $overdue, 'owner' => 'Admin', 'action' => 'Open System', 'url' => route('admin.tab', 'system')];
        }

        if (Gate::allows('administer')) {
            array_push($items, ...$this->forgottenImportLines());
            if (($held = FormMailCap::heldSentence()) !== null) {
                $items[] = ['text' => $held, 'owner' => 'Admin', 'action' => 'Open System', 'url' => route('admin.tab', 'system')];
            }
            if (($since = BuildStatus::warningSince()) !== null) {
                $items[] = ['text' => 'The files of the atlas could not be made since '.$since->utc()->format('j F Y, H:i').' UTC', 'owner' => 'Admin', 'action' => 'Open System', 'url' => route('admin.tab', 'system')];
            }
        }

        return $items;
    }

    /** Import files that name members; the import deletes them after success, a trial run does not. */
    private const MEMBER_FILES = [MemberImportFile::PATH, MembershipKindsFile::PATH];

    /**
     * R1-72: a list of members that lies on the server for more than a day.
     *
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    private function forgottenImportLines(): array
    {
        $lines = [];
        foreach (self::MEMBER_FILES as $path) {
            if (Storage::disk('local')->exists($path) && Storage::disk('local')->lastModified($path) < now()->subDay()->getTimestamp()) {
                $lines[] = ['text' => 'The file '.basename($path).' with details of members is still on the server. Import it or delete it there.', 'owner' => 'Admin', 'action' => 'Open System', 'url' => route('admin.tab', 'system')];
            }
        }

        return $lines;
    }

    /** A source is warned about after this many days in a row with a failed collection (R6-11). */
    public const PRESS_WARN_AFTER_DAYS = 3;

    /** Saved-search e-mails are warned about when they have been paused for longer than this (R6-11). */
    public const DIGESTS_WARN_AFTER_MINUTES = 30;

    /**
     * R6-11: headlines waiting for the editor's check, and active sources that failed for days. Names a source, never a member.
     *
     * @return list<array{text: string, owner: string, action: string, url: string}>
     */
    private function pressLines(): array
    {
        $lines = [];
        $waiting = PressItem::where('status', PressItem::WAITING)->count();
        if ($waiting > 0) {
            $lines[] = ['text' => $waiting.' press '.($waiting > 1 ? 'headlines wait' : 'headline waits').' for a check', 'owner' => 'Editor', 'action' => 'Check', 'url' => route('admin.content.press.index')];
        }
        $failing = PressSource::where('status', PressSource::ACTIVE)->where('failures', '>=', self::PRESS_WARN_AFTER_DAYS)
            ->orderByDesc('failures')->orderBy('name')->orderBy('id')->get(['id', 'name', 'failures']);
        foreach ($failing as $source) {
            $lines[] = ['text' => 'The press source '.$source->name.' has failed for '.$source->failures.' days', 'owner' => 'Editor', 'action' => 'Open the sources', 'url' => route('admin.content.press.sources.index')];
        }

        return $lines;
    }

    /**
     * R6-11: the saved-search e-mails are paused (R6-08) for more than 30 minutes. Names no member and no search.
     *
     * @return array{text: string, owner: string, action: string, url: string}|null
     */
    private function digestLine(): ?array
    {
        $since = SystemValue::time(SystemValue::DIGESTS_PAUSED_AT);
        if ($since === null || $since->gte(now()->subMinutes(self::DIGESTS_WARN_AFTER_MINUTES))) {
            return null;
        }
        $zone = 'Europe/Berlin';

        return ['text' => 'Saved-search e-mails could not be sent since '.$since->setTimezone($zone)->format('j F Y, H:i').' ('.CalendarEntry::zoneName($zone).')', 'owner' => 'Admin', 'action' => 'Open the System page', 'url' => route('admin.tab', 'system')];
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
