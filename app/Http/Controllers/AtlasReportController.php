<?php

namespace App\Http\Controllers;

use App\Atlas\People;
use App\Atlas\PublicWorks;
use App\Models\Publication;
use App\Models\PublicationReport;
use App\Models\Researcher;
use App\Support\Input;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * "Report a problem" and "I do not want to be listed" in the atlas (R9-24). Public on purpose, without an account.
 *
 * What a change here must not break:
 * - Nothing about the sender is stored: not in the row, not in the session (the row of a session holds the IP address, so it must
 *   hold neither the text nor the person nor the kind), not in the log. The form is shown again as plain view data, as in
 *   ConcernController, and the thanks come from the address, not from a flash.
 * - No answer says whether a person objected, is held or is unknown. The checks look only at what was sent. What the database
 *   knows decides what is stored, never what the sender reads.
 * - Nothing happens to a person by itself: the Database Lead takes somebody out (App\Atlas\Objection).
 */
class AtlasReportController extends Controller
{
    /** Kept out of the session also when another part of the site refuses the request (bootstrap/app.php). */
    public const FIELDS = ['report_about', 'report_note', 'report_person', 'report_work'];

    private const MAX = 1000;

    public function show(Request $request): Response
    {
        $sent = Input::text($request->query('sent'));

        return self::render(200, [
            'about' => Input::text($request->query('about')), 'note' => '',
            'person' => Input::text($request->query('person')), 'work' => Input::text($request->query('work')),
        ], sent: in_array($sent, ['objection', 'note'], true) ? $sent : null);
    }

    public function send(Request $request): RedirectResponse|Response
    {
        $typed = self::typed($request);
        $objection = $typed['about'] === PublicationReport::OBJECTION;
        $validator = Validator::make($typed, [
            'about' => ['required', Rule::in(array_keys(PublicationReport::CHOICES))],
            // A chosen person is enough for an objection. Without one, nobody would know who objects.
            'note' => [$objection && $typed['person'] !== '' ? 'nullable' : 'required', 'string', 'min:'.($objection ? 2 : 5), 'max:'.self::MAX],
        ], [
            'about.*' => 'Choose what it is about.',
            'note.max' => 'This is too long.',
            'note.*' => $objection ? 'Write the name as it stands in the atlas.' : 'Say in a few words what is wrong.',
        ]);
        if ($validator->fails()) {
            return self::render(422, $typed, new MessageBag(array_filter([
                'report_about' => $validator->errors()->get('about'), 'report_note' => $validator->errors()->get('note'),
            ])));
        }

        // A robot filled the hidden field: the same answer, nothing stored.
        if (blank($request->post('website'))) {
            try {
                self::store($typed);
            } catch (Throwable $e) {
                // Never the message: it holds the note.
                Log::warning('A note about the atlas could not be stored.', ['error' => $e::class]);

                return self::render(503, $typed, new MessageBag(['notice' => ['Your note could not be sent. Your text is still here. Try again later, or write to board@esportsresearch.net.']]));
            }
        }

        return redirect()->route('atlas.report', ['sent' => $objection ? 'objection' : 'note']);
    }

    /** The limiter's answer (AppServiceProvider): the form again, with the text. */
    public static function tooMany(Request $request): Response
    {
        return self::again($request, 429, 'Too many notes were sent from your network. Your text is still here. Try again in an hour, or write to board@esportsresearch.net.');
    }

    /** The session ran out while the form was open (419, bootstrap/app.php). */
    public static function expired(Request $request): Response
    {
        return self::again($request, 419, 'The page was open for a long time. Your text is still here: please send it again.');
    }

    private static function again(Request $request, int $status, string $notice): Response
    {
        // Another site must not be able to put words into this form.
        return ConcernController::isSameSite($request)
            ? self::render($status, self::typed($request), new MessageBag(['notice' => [$notice]]))
            : self::render($status, ['about' => '', 'note' => '', 'person' => '', 'work' => ''], new MessageBag(['notice' => [str_replace(' Your text is still here.', '', $notice)]]));
    }

    /** @return array{about: string, note: string, person: string, work: string} */
    private static function typed(Request $request): array
    {
        $typed = [];
        foreach (self::FIELDS as $field) {
            $typed[substr($field, 7)] = trim(Input::text($request->post($field)));
        }

        return $typed;
    }

    /** @param  array{about: string, note: string, person: string, work: string}  $typed */
    private static function store(array $typed): void
    {
        DB::transaction(function () use ($typed): void {
            $objection = $typed['about'] === PublicationReport::OBJECTION;
            // The person first, then the rows, as in App\Atlas\Objection. Whatever the state: somebody who is held can object too.
            $person = $typed['person'] === '' ? null : Researcher::query()->where('slug', $typed['person'])->lockForUpdate()->first();
            // The database does not tell capitals and accents apart.
            if ($person !== null && ($person->slug !== $typed['person'] || $person->objected_at !== null)) {
                $person = null;
            }
            if ($person === null && $typed['note'] === '') {
                return;
            }
            // The same objection a second time says nothing new.
            if ($objection && $person !== null && $typed['note'] === '' && PublicationReport::open()->where('about', PublicationReport::OBJECTION)->where('researcher_id', $person->id)->exists()) {
                return;
            }
            (new PublicationReport)->forceFill([
                'about' => $typed['about'],
                'researcher_id' => $person?->id,
                'publication_id' => $person === null ? self::work($typed['work'])?->id : null,
                'note' => $typed['note'] === '' ? null : $typed['note'],
                'status' => PublicationReport::OPEN,
            ])->save();
        }, 3);
    }

    private static function work(string $slug): ?Publication
    {
        $work = $slug === '' ? null : PublicWorks::publications()->where('slug', $slug)->first();

        return $work?->slug === $slug ? $work : null;
    }

    /** @param  array{about: string, note: string, person: string, work: string}  $typed */
    private static function render(int $status, array $typed, ?MessageBag $errors = null, ?string $sent = null): Response
    {
        // Only somebody who is public is named. Everybody else gives the general form, without a word.
        $person = $typed['person'] === '' ? null : People::find($typed['person']);
        $work = $person === null ? self::work($typed['work']) : null;

        // Shared, so that the fields of the page see them too.
        view()->share('errors', (new ViewErrorBag)->put('default', $errors ?? new MessageBag));

        return response()->view('atlas.report', [
            'sent' => $sent, 'typed' => $typed, 'person' => $person, 'work' => $work, 'max' => self::MAX,
        ], $status);
    }
}
