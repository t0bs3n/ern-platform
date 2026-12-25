<?php

namespace App\Http\Controllers;

use App\Mail\ConcernReport;
use App\Providers\AppServiceProvider;
use App\Support\Input;
use App\Support\OwnAddresses;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Throwable;

/**
 * Report a concern (R1-17). The report goes by e-mail to the address in config('ern.concern.address') and nowhere else,
 * and the platform keeps nothing of it: no table, no session, no log line with content, no queue.
 *
 * What makes that true, and what a change here must not break:
 * - The form is shown again with the typed text as plain view data. Neither Validator redirects (which flash the input
 *   into the session) nor FormRequest are used here.
 * - The mail is sent at once, never queued or deferred (a queued job holds the text in the database).
 * - Only the class of an error is logged, never its message (an SMTP message can hold addresses).
 * - The only trace of a visit is the rate limiter's counters, keyed by an HMAC of the network (R1-37).
 * The page is public on purpose: guests, members and admins get the same form.
 */
class ConcernController extends Controller
{
    /** What the form says in a field and in the e-mail; the names carry the prefix so that dontFlash cannot touch other forms. */
    private const TEXT_FIELDS = [
        'event_other' => 'concern_event_other',
        'type' => 'concern_type',
        'type_other' => 'concern_type_other',
        'description' => 'concern_description',
        'more' => 'concern_more',
        'first' => 'concern_first',
        'last' => 'concern_last',
        'email' => 'concern_email',
    ];

    public function show(): View|Response
    {
        if (! self::ready()) {
            return self::render(503, [], new MessageBag, showForm: false);
        }

        return view('about.concern', [
            'sent' => (bool) session('report_sent'),
            'ready' => true,
            'typed' => self::typed(null),
        ]);
    }

    public function send(Request $request): RedirectResponse|Response
    {
        $typed = self::typed($request);

        if (! self::ready()) {
            return self::render(503, $typed, new MessageBag(['notice' => [self::failure()]]));
        }

        $validator = Validator::make($request->all(), self::rules(), self::messages());
        if ($validator->fails()) {
            return self::render(422, $typed, $validator->errors());
        }

        // A robot filled the hidden field: the same answer as for a real report, and nothing happens.
        if (filled($request->input('concern_trap_hp'))) {
            return redirect()->route('concern')->with('report_sent', true);
        }

        try {
            // At once, never queued or deferred. The only recipient is the configured address.
            Mail::to((string) config('ern.concern.address'))->send(new ConcernReport($typed));
        } catch (Throwable $e) {
            Log::warning('A concern report could not be sent.', ['error' => $e::class]);

            return self::render(503, $typed, new MessageBag(['notice' => [self::failure()]]));
        }

        return redirect()->route('concern')->with('report_sent', true);
    }

    /** The limiter's answer (see AppServiceProvider): the form again, with the text, and the minutes to wait. */
    public static function tooMany(Request $request, array $headers): Response
    {
        $notice = AppServiceProvider::tooMany($headers).' Your text is still here.';

        return self::render(429, self::typed($request), new MessageBag(['notice' => [$notice]]));
    }

    /**
     * Only a post from the site's own pages may be answered with its own text shown again: a post from another site
     * would otherwise let that site put words into this form. The browser says where a post comes from.
     */
    public static function isSameSite(Request $request): bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');
        if ($fetchSite !== null && $fetchSite !== 'same-origin') {
            return false;
        }

        $origin = $request->headers->get('Origin');
        if ($origin !== null) {
            $own = parse_url((string) config('app.url'));
            $sent = parse_url($origin);
            if (! is_array($own) || ! is_array($sent) || ! isset($own['scheme'], $own['host'], $sent['scheme'], $sent['host'])) {
                return false;
            }
            $port = fn (array $u) => $u['port'] ?? ($u['scheme'] === 'https' ? 443 : 80);

            return strtolower($own['scheme']) === strtolower($sent['scheme'])
                && OwnAddresses::has($sent['host'])
                && $port($own) === $port($sent);
        }

        return true;
    }

    /** The session ran out while the form was open (419, see bootstrap/app.php): the text is shown again with a fresh token. */
    public static function expired(Request $request): Response
    {
        $notice = 'The page was open for a long time. Your text is still here: please send it again.';

        return self::render(419, self::typed($request), new MessageBag(['notice' => [$notice]]));
    }

    /** Tobi's text of 9 December 2026. The address comes from the settings, not from the page. */
    private static function failure(): string
    {
        return 'Your report could not be sent. Your text is still here. Please try again later, or write to '.config('ern.concern.fallback_address').'.';
    }

    /** The address is a valid e-mail address, and (live) the mailer really sends: the log mailer would write the report to a file. */
    private static function ready(): bool
    {
        $address = config('ern.concern.address');
        if (! is_string($address) || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return app()->environment('local', 'testing') || config('mail.default') === 'smtp';
    }

    /**
     * The page without the session: the errors and the typed text are view data of this one answer.
     *
     * @param  array<string, mixed>  $typed
     */
    private static function render(int $status, array $typed, MessageBag $errors, bool $showForm = true): Response
    {
        // Shared, so that the components of the page (the notice, the field messages) see them too.
        view()->share('errors', (new ViewErrorBag)->put('default', self::oneMessagePerGroup($errors)));

        return response()->view('about.concern', [
            'sent' => false,
            'ready' => $showForm,
            'typed' => $typed === [] ? self::typed(null) : $typed,
        ], $status);
    }

    /** A refused box of the list ("concern_events.2") is the message of the whole list, which the page marks once. */
    private static function oneMessagePerGroup(MessageBag $errors): MessageBag
    {
        $grouped = [];
        foreach ($errors->messages() as $key => $messages) {
            $grouped[str_starts_with($key, 'concern_events.') ? 'concern_events' : $key] = $grouped[str_starts_with($key, 'concern_events.') ? 'concern_events' : $key] ?? $messages;
        }

        return new MessageBag($grouped);
    }

    /**
     * What was typed, as plain text and a list, with forged values made harmless. The request is the only source.
     *
     * @return array{events: list<string>, event_other: string, type: string, type_other: string, description: string, more: string, first: string, last: string, email: string}
     */
    private static function typed(?Request $request): array
    {
        $events = $request?->input('concern_events');
        $typed = ['events' => is_array($events) ? array_values(array_filter($events, 'is_string')) : []];

        foreach (self::TEXT_FIELDS as $key => $field) {
            $typed[$key] = Input::text($request?->input($field));
        }

        return $typed;
    }

    /** @return array<string, mixed> */
    private static function rules(): array
    {
        return [
            'concern_events' => ['required', 'array', 'min:1'],
            'concern_events.*' => ['string', 'distinct', Rule::in((array) config('ern.concern.events'))],
            'concern_event_other' => ['nullable', 'string', 'max:200'],
            'concern_type' => ['required', 'string', Rule::in((array) config('ern.concern.types'))],
            'concern_type_other' => ['nullable', 'string', 'max:200'],
            'concern_description' => ['required', 'string', 'max:20000'],
            'concern_more' => ['nullable', 'string', 'max:10000'],
            'concern_first' => ['nullable', 'string', 'max:100'],
            'concern_last' => ['nullable', 'string', 'max:100'],
            'concern_email' => ['nullable', 'string', 'email', 'max:254'],
        ];
    }

    /** @return array<string, string> */
    private static function messages(): array
    {
        $long = 'This is too long. Please keep it under :max characters.';
        $event = 'Please choose the event or platform.';
        $type = 'Please choose the type of concern.';
        $mail = 'This does not look like an e-mail address. Correct it or leave the field empty.';

        return [
            'concern_events.required' => $event, 'concern_events.array' => $event, 'concern_events.min' => $event,
            'concern_events.*.string' => $event, 'concern_events.*.distinct' => $event, 'concern_events.*.in' => $event,
            'concern_type.required' => $type, 'concern_type.string' => $type, 'concern_type.in' => $type,
            'concern_description.required' => 'Please describe what happened.',
            'concern_description.string' => 'Please describe what happened.',
            'concern_description.max' => $long,
            'concern_event_other.max' => $long, 'concern_event_other.string' => $long,
            'concern_type_other.max' => $long, 'concern_type_other.string' => $long,
            'concern_more.max' => $long, 'concern_more.string' => $long,
            'concern_first.max' => $long, 'concern_first.string' => $long,
            'concern_last.max' => $long, 'concern_last.string' => $long,
            'concern_email.email' => $mail, 'concern_email.string' => $mail, 'concern_email.max' => $mail,
        ];
    }
}
