<?php

namespace App\Http\Controllers;

use App\Http\Requests\LectureProposalRequest;
use App\Mail\ProposalReceived;
use App\Models\LectureProposal;
use App\Models\LectureSeries;
use App\Models\TeachingLog;
use App\Support\LimitKey;
use App\Support\OneAtATime;
use App\Teaching\ProposalLimits;
use App\Teaching\ProposalLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Propose a lecture (R3-14). Open to everyone. A robot send, a repeated send and a real send get the same answer.
 * The private link of the proposal goes only into the e-mail: it is never logged, flashed, stored or queued.
 */
class LectureProposalController extends Controller
{
    private const TEXT_FIELDS = ['title', 'description', 'level', 'format', 'outcomes', 'expertise', 'availability', 'timezone_note', 'materials_offer', 'support_wish'];

    public function show(Request $request): Response
    {
        $series = $this->openSeries();

        return response()->view('teaching.propose', [
            'proposed' => session('proposed'),
            'member' => $request->user()?->can('use-member-area') ? $request->user() : null,
            'series' => $series,
            'lecturesText' => $series !== null ? $this->lecturesText($series) : null,
            'limits' => LectureProposalRequest::LIMITS,
            'team' => (string) config('ern.lecture_team_email'),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(LectureProposalRequest $request): RedirectResponse
    {
        $sender = $request->member()?->email ?? $request->validated('email');

        return OneAtATime::run('proposal', LimitKey::email($sender), fn () => $this->storeOnce($request));
    }

    private function storeOnce(LectureProposalRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $member = $request->member();
        $name = $member !== null ? mb_substr((string) $member->full_name, 0, LectureProposalRequest::LIMITS['name']) : trim((string) $data['name']);
        $email = Str::lower(trim($member !== null ? (string) $member->email : (string) $data['email']));
        $title = trim((string) $data['title']);

        if (ProposalLimits::personalReached($request, $email, $member)) {
            return $this->refused('You have sent several proposals already. Please try again tomorrow, or write to '.config('ern.lecture_team_email').'.');
        }

        // A robot, or the same address with the same title within 24 hours: nothing is stored and the answer is the same.
        if ($this->isRobot($request) || $this->isRepeat($email, $title)) {
            ProposalLimits::hitPersonal($request, $email, $member);

            return redirect()->route('teaching.propose')->with('proposed', $title);
        }

        if (ProposalLimits::siteReached($member)) {
            return $this->refused('We received many proposals today. Please try again tomorrow.');
        }

        [$proposal, $token] = DB::transaction(function () use ($data, $member, $name, $email) {
            $proposal = new LectureProposal;
            $proposal->forceFill([
                'lecture_series_id' => $this->openSeries()?->id,
                'user_id' => $member?->id,
                'source' => LectureProposal::SOURCE_FORM,
                // Sending the form counts as the speaker's agreement that name, title and description are published (R3-34).
                'publish_agreed_at' => now(),
                'name' => $name,
                'email' => $email,
                'step' => 0,
                // Set at once, replaced by issue() in the same transaction: the column has no default.
                'token_hash' => hash('sha256', Str::random(48)),
            ] + collect(self::TEXT_FIELDS)->mapWithKeys(fn (string $field) => [$field => filled($data[$field] ?? null) ? trim((string) $data[$field]) : null])->all());
            $proposal->save();
            $token = ProposalLink::issue($proposal);
            TeachingLog::write(TeachingLog::PROPOSED, $member?->id, proposal: $proposal->id);

            return [$proposal, $token];
        });
        ProposalLimits::hitPersonal($request, $email, $member);
        ProposalLimits::hitSite();

        // Sent at once, inside the deferred callback and never through the queue, so the link is not written into the jobs table.
        $link = ProposalLink::url($token);
        $id = $proposal->id;
        defer(function () use ($email, $link, $id) {
            try {
                Mail::to($email)->send(new ProposalReceived($link));
            } catch (Throwable $e) {
                Log::warning('The confirmation of a lecture proposal could not be sent.', ['proposal' => $id, 'error' => $e::class]);
            }
        });

        return redirect()->route('teaching.propose')->with('proposed', $title);
    }

    /** The hidden field is filled. Any value counts, also an array or a very long text. */
    private function isRobot(Request $request): bool
    {
        return filled($request->input('website'));
    }

    private function refused(string $message): RedirectResponse
    {
        return redirect()->route('teaching.propose')->withInput()->withErrors(['limit' => $message]);
    }

    /** The same address and the same title (case and spacing ignored) within the last 24 hours. */
    private function isRepeat(string $email, string $title): bool
    {
        $wanted = $this->plain($title);

        return LectureProposal::where('email', $email)->where('created_at', '>=', now()->subDay())
            ->pluck('title')->contains(fn ($known) => $this->plain((string) $known) === $wanted);
    }

    private function plain(string $title): string
    {
        return Str::lower((string) preg_replace('/\s+/u', ' ', trim($title)));
    }

    /** The series that takes proposals, also when its closing date has passed (the lecture team switches it off). */
    private function openSeries(): ?LectureSeries
    {
        return LectureSeries::where('takes_proposals', true)->orderByDesc('year')->first();
    }

    /** "September to November 2027": only for a published series that has lectures. */
    private function lecturesText(LectureSeries $series): ?string
    {
        if (! $series->isPublished()) {
            return null;
        }
        $lectures = $series->lectures()->get();
        if ($lectures->isEmpty()) {
            return null;
        }
        $first = $lectures->first()->setRelation('series', $series)->startsLocal();
        $last = $lectures->last()->setRelation('series', $series)->startsLocal();

        if ($first->format('Y-m') === $last->format('Y-m')) {
            return $first->format('F Y');
        }

        return $first->year === $last->year
            ? $first->format('F').' to '.$last->format('F Y')
            : $first->format('F Y').' to '.$last->format('F Y');
    }
}
