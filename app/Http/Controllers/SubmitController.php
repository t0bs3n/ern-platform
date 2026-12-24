<?php

namespace App\Http\Controllers;

use App\Conference\SubmissionForm;
use App\Conference\SubmissionLimits;
use App\Conference\SubmissionLink;
use App\Conference\SubmissionNumber;
use App\Conference\SubmissionWindow;
use App\Mail\SubmissionDraftSaved;
use App\Mail\SubmissionReceived;
use App\Models\Conference;
use App\Models\Submission;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * The Submit tab (R5-03): the form, the preview, "Submit now" and "Save as a draft" (R5-04). Public on purpose, like /report-a-concern and
 * /teaching/propose: no sign-in and no role, CSRF stays on.
 *
 * What makes a long abstract safe, and what a change here must not break:
 * - Every answer is rendered, never redirected. The typed text is plain view data of one answer; it is never put in the
 *   session (the errors are a shared ViewErrorBag, as on the concern form), so a refusal, a timeout (419), a limit or the
 *   deadline never loses it.
 * - The private link exists in memory between SubmissionLink::issue() and the e-mail. It is never in a page, the session,
 *   a log or a job: the e-mail is sent at once inside defer(), never queued.
 * - The preview, "Back to edit", the errors, the robot and the duplicate store nothing. The only other trace is the
 *   limiters' counters in the cache, keyed by an HMAC (R1-37).
 */
class SubmitController extends Controller
{
    public function show(Request $request, Conference $conference): Response|RedirectResponse
    {
        abort_unless($conference->status === Conference::UPCOMING, 404);
        if (! $conference->submissionWindow()->takesSubmissions()) {
            return self::notHere($conference);
        }

        $member = self::member($request);
        $typed = SubmissionForm::typed(null, $member);
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($conference, $typed, $member, shows: false);
        }

        return self::render($conference, 'form', $typed, $member);
    }

    public function send(Request $request, Conference $conference): Response|RedirectResponse
    {
        abort_unless($conference->status === Conference::UPCOMING, 404);
        $window = $conference->submissionWindow();
        $member = self::member($request);
        $typed = SubmissionForm::typed($request, $member);
        // Switched off while the author was typing (R5-44): the text is shown so that it can be copied. No way to another website from
        // here: the browser blocks that after a form (Content-Security-Policy), and the button would do nothing.
        if (! $window->takesSubmissions()) {
            return self::render($conference, 'not-here', $typed, $member, showText: self::hasText($typed));
        }
        $do = Input::text($request->input('do'));

        // After the deadline nothing is stored, and the typed text is shown so that a late author can keep it.
        if (! $window->isOpen()) {
            return self::closed($conference, $typed, $member, shows: true);
        }
        if ($do === 'draft') {
            return $this->draft($request, $conference, $typed, $member);
        }
        if (! in_array($do, ['preview', 'submit'], true)) {
            return self::render($conference, 'form', $typed, $member);
        }

        $validator = SubmissionForm::validator($conference, $typed, $member !== null);
        if ($validator->fails()) {
            return self::render($conference, 'form', $typed, $member, 422, $validator->errors());
        }

        if ($do === 'preview') {
            return self::render($conference, 'preview', $typed, $member);
        }

        return $this->submit($request, $conference, $typed, $member);
    }

    /**
     * "Save as a draft" (R5-04): only a valid address is needed, everything else is checked for its length. The draft is stored
     * with the hash of a new token, and the link goes to the typed address at once, after the answer. The answer holds no link.
     * A robot gets the same answer and nothing is stored or sent. The same limits as "Submit now".
     *
     * @param  array<string, mixed>  $typed
     */
    private function draft(Request $request, Conference $conference, array $typed, ?User $member): Response
    {
        $validator = Validator::make($typed, SubmissionForm::draftRules($conference, $member !== null), SubmissionForm::draftMessages());
        if ($validator->fails()) {
            return self::render($conference, 'form', $typed, $member, 422, $validator->errors());
        }

        $email = Str::lower(trim((string) $typed['sub_email']));
        if (SubmissionLimits::personalReached($request, $email, $member)) {
            return self::render($conference, 'form', $typed, $member, 429, self::notice('You have sent several abstracts already. Please try again tomorrow, or write to '.config('ern.conference_email').'.'));
        }
        if (filled($request->input(SubmissionForm::HONEYPOT))) {
            SubmissionLimits::hitPersonal($request, $email, $member);

            return self::saved($conference, $email);
        }
        if (SubmissionLimits::draftsReached($member)) {
            return self::render($conference, 'form', $typed, $member, 429, self::notice('We received many abstracts today. Please try again tomorrow.'));
        }

        // One insert: no number is given to a draft, so the conference row is not locked (R5-02 lock order starts at "Submit now").
        $submission = new Submission;
        SubmissionForm::fillDraft($submission, $conference, $typed, $member);
        $token = SubmissionLink::issue($submission);

        SubmissionLimits::hitPersonal($request, $email, $member);
        SubmissionLimits::hitDrafts();

        // Sent at once, inside the deferred callback and never through the queue, so the link is not written into the jobs table.
        $name = (string) $conference->name;
        $deadline = (string) $conference->submissionWindow()->deadlineText();
        $link = SubmissionLink::url($token);
        $id = $submission->id;
        defer(function () use ($email, $name, $deadline, $link, $id) {
            try {
                Mail::to($email)->send(new SubmissionDraftSaved($name, $deadline, $link));
            } catch (Throwable $e) {
                Log::warning('A draft link could not be sent.', ['submission' => $id, 'kind' => 'draft', 'error' => $e::class]);
            }
        });

        return self::saved($conference, $email);
    }

    /**
     * @param  array<string, mixed>  $typed
     */
    private function submit(Request $request, Conference $conference, array $typed, ?User $member): Response
    {
        $email = Str::lower(trim((string) $typed['sub_email']));
        $title = trim((string) $typed['sub_title']);

        if (SubmissionLimits::personalReached($request, $email, $member)) {
            return self::render($conference, 'form', $typed, $member, 429, self::notice('You have sent several abstracts already. Please try again tomorrow, or write to '.config('ern.conference_email').'.'));
        }

        // A robot, or the same address with the same title within 24 hours: nothing is stored, nothing is sent, and the answer is the same.
        if (filled($request->input(SubmissionForm::HONEYPOT))) {
            SubmissionLimits::hitPersonal($request, $email, $member);

            return self::done($conference, $typed, $email, null);
        }
        $known = self::repeat($conference, $email, $title);
        if ($known !== null) {
            SubmissionLimits::hitPersonal($request, $email, $member);

            return self::done($conference, $typed, $email, $known->reference);
        }

        if (SubmissionLimits::siteReached($member)) {
            return self::render($conference, 'form', $typed, $member, 429, self::notice('We received many abstracts today. Please try again tomorrow.'));
        }

        [$submission, $token] = DB::transaction(function () use ($conference, $typed, $member, $email, $title) {
            // The lock on the conference comes first, before the insert (R5-02: two submits at once must not deadlock),
            // and the duplicate check runs again under it, so two clicks at once give one row.
            SubmissionNumber::lockConference($conference->id);
            $known = self::repeat($conference, $email, $title);
            if ($known !== null) {
                return [$known, null];
            }

            $submission = new Submission;
            SubmissionForm::fill($submission, $conference, $typed, $member);
            $token = SubmissionLink::issue($submission);
            SubmissionNumber::assign($submission);

            return [$submission, $token];
        });

        SubmissionLimits::hitPersonal($request, $email, $member);
        if ($token === null) {
            return self::done($conference, $typed, $email, $submission->reference);
        }
        SubmissionLimits::hitSite();

        // Sent at once, inside the deferred callback and never through the queue, so the link is not written into the jobs table.
        $name = (string) $conference->name;
        $reference = (string) $submission->reference;
        $link = SubmissionLink::url($token);
        $id = $submission->id;
        defer(function () use ($email, $name, $reference, $link, $id) {
            try {
                Mail::to($email)->send(new SubmissionReceived($name, $reference, $link));
            } catch (Throwable $e) {
                Log::warning('A submission confirmation could not be sent.', ['submission' => $id, 'kind' => 'received', 'error' => $e::class]);
            }
        });

        return self::done($conference, $typed, $email, $reference);
    }

    /** The limiter's answer (see AppServiceProvider): the form again, with the text, and the minutes to wait. */
    public static function tooMany(Request $request, array $headers): Response|RedirectResponse
    {
        $conference = self::conferenceOf($request);
        if ($conference === null || $conference->status !== Conference::UPCOMING) {
            throw new NotFoundHttpException;
        }
        if (! $conference->submissionWindow()->takesSubmissions()) {
            return self::notHere($conference);
        }
        // The text is shown again only for a post from the site's own pages.
        if (! ConcernController::isSameSite($request)) {
            return response('Too Many Requests', 429);
        }

        $member = self::member($request);
        $typed = SubmissionForm::typed($request, $member);
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($conference, $typed, $member, shows: true, status: 429);
        }

        return self::render($conference, 'form', $typed, $member, 429, self::notice(AppServiceProvider::tooMany($headers).' Your text is still here.'));
    }

    /**
     * The session ran out while the form was open (419, see bootstrap/app.php): the text is shown again with a fresh token.
     * Null (the plain 419 page) for a conference that does not take submissions, or a post from another site.
     */
    public static function expired(Request $request): ?Response
    {
        $conference = self::conferenceOf($request);
        if ($conference === null || $conference->status !== Conference::UPCOMING || ! $conference->submissionWindow()->takesSubmissions()) {
            return null;
        }

        $typed = SubmissionForm::typed($request, null);
        $notice = self::notice('The page was open for a long time. Your text is still here: please send it again.');
        if (! $conference->submissionWindow()->isOpen()) {
            return self::closed($conference, $typed, null, shows: true, status: 419);
        }

        return self::render($conference, 'form', $typed, null, 419, $notice);
    }

    /** The route's conference by its address: the limiter and the 419 answer run before the models are looked up. */
    private static function conferenceOf(Request $request): ?Conference
    {
        $value = $request->route('conference');
        if ($value instanceof Conference) {
            return $value;
        }

        return is_string($value) ? Conference::where('slug', $value)->first() : null;
    }

    private static function member(Request $request): ?User
    {
        $user = $request->user();

        return $user !== null && $user->can('use-member-area') ? $user : null;
    }

    /**
     * The platform does not take submissions for this conference: until its call is over, the tab leads to the form on the old website
     * (R5-01). After that, or once the old address is our own, a page without a link to it (R1-64).
     */
    private static function notHere(Conference $conference): Response|RedirectResponse
    {
        if ($conference->submissionWindow()->leadsToOldForm()) {
            return redirect()->away((string) config('ern.submission_url'));
        }

        return self::render($conference, 'not-here', SubmissionForm::typed(null), null);
    }

    private static function notice(string $text): MessageBag
    {
        return new MessageBag(['notice' => [$text]]);
    }

    /** The same address and the same title (case and spacing ignored) among the submitted ones of the last 24 hours. */
    private static function repeat(Conference $conference, string $email, string $title): ?Submission
    {
        $wanted = self::plain($title);

        return Submission::where('conference_id', $conference->id)->where('email', $email)
            ->where('status', '!=', Submission::DRAFT)->where('submitted_at', '>=', now()->subDay())
            ->orderBy('id')->get(['id', 'title', 'reference'])
            ->first(fn (Submission $known) => self::plain((string) $known->title) === $wanted);
    }

    private static function plain(string $title): string
    {
        return Str::lower((string) preg_replace('/\s+/u', ' ', trim($title)));
    }

    /**
     * "Thank you, your abstract is submitted": the title, the format and strand, the reference number (none for a robot).
     *
     * @param  array<string, mixed>  $typed
     */
    private static function done(Conference $conference, array $typed, string $email, ?string $reference): Response
    {
        return self::render($conference, 'done', $typed, null, done: [
            'title' => trim((string) $typed['sub_title']),
            'format' => SubmissionWindow::FORMATS[(string) $typed['sub_format']] ?? '',
            'strand' => trim((string) $typed['sub_strand']),
            'reference' => $reference,
            'email' => $email,
        ]);
    }

    /**
     * "Your draft is saved": the time, the address and the deadline. No link and no button: the link is in the e-mail only.
     */
    private static function saved(Conference $conference, string $email): Response
    {
        $window = $conference->submissionWindow();

        return self::render($conference, 'saved', SubmissionForm::typed(null), null, saved: [
            'email' => $email,
            'time' => $window->momentText(now()),
            'deadline' => (string) $window->deadlineText(),
        ]);
    }

    /**
     * After the deadline: the notice, and for a post the typed text read-only. Nothing is stored.
     *
     * @param  array<string, mixed>  $typed
     */
    private static function closed(Conference $conference, array $typed, ?User $member, bool $shows, int $status = 200): Response
    {
        return self::render($conference, 'closed', $typed, $member, $status, showText: $shows && self::hasText($typed));
    }

    /** @param  array<string, mixed>  $typed */
    private static function hasText(array $typed): bool
    {
        return trim((string) $typed['sub_title']) !== '' || SubmissionForm::wordCount($typed) > 0;
    }

    /**
     * One answer: the page without the session. The errors and the typed text are view data of this one answer.
     *
     * @param  array<string, mixed>  $typed
     * @param  array<string, mixed>|null  $done
     */
    private static function render(Conference $conference, string $state, array $typed, ?User $member, int $status = 200, ?MessageBag $errors = null, ?array $done = null, bool $showText = false, ?array $saved = null): Response
    {
        // Shared, so that the components of the page (the notice, the field messages) see them too.
        view()->share('errors', (new ViewErrorBag)->put('default', self::onePerGroup($errors ?? new MessageBag)));

        $limit = (int) $conference->submission_word_limit;

        return response()->view('conferences.submit', [
            'conference' => $conference,
            'window' => $conference->submissionWindow(),
            'state' => $state,
            'typed' => $typed,
            'member' => $member,
            'strands' => SubmissionForm::strands($conference),
            'days' => SubmissionForm::days($conference),
            'limit' => $limit,
            'words' => SubmissionForm::wordCount($typed),
            'abstract' => in_array($state, ['preview'], true) || $showText ? SubmissionForm::shown($typed, $limit) : null,
            'done' => $done,
            'saved' => $saved,
            'active' => 'submit',
        ], $status)->header('Cache-Control', 'no-store, private');
    }

    /** A refused day box ("sub_days.2") is the message of the whole list, which the page marks once. */
    private static function onePerGroup(MessageBag $errors): MessageBag
    {
        $grouped = [];
        foreach ($errors->messages() as $key => $messages) {
            $key = str_starts_with($key, 'sub_days.') ? 'sub_days' : $key;
            $grouped[$key] ??= $messages;
        }

        return new MessageBag($grouped);
    }
}
