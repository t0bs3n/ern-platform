<?php

namespace App\Teaching;

use App\Calendar\CalendarEntry;
use App\Models\LectureProposal;
use App\Models\TeachingLog;
use App\Providers\AppServiceProvider;
use App\Support\LimitKey;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * The speaker's teaching materials (R3-23), in one place for the private link and the member route: the slides file,
 * three texts, and "Submit changes for review". Every decision is made on the locked row, never on the form.
 *
 * Slides need "The slides may be shared" (R3-22 empties the file whenever that permission is off). The file is
 * stored as in R3-05: type from the content, random private path, the original name never stored, a new file deleted
 * when the save fails, the replaced file deleted after the commit. Only the submit is written to the teaching log
 * (ids and item words, never a text or a name). Accepting the changes into the unit is R3-24 (MaterialsAcceptance).
 */
final class SpeakerMaterials
{
    public const SLIDES = 'slides';

    /** The four items in the order of the mockup, with their labels. */
    public const ITEMS = [
        'slides' => 'Slides',
        'reading' => 'Reading list',
        'questions' => 'Two questions to prepare',
        'activity' => 'An idea for the activity',
    ];

    /** The text items: the form field, which is also the proposal's column, and the column of its "saved at" time. */
    public const TEXTS = [
        'mat_reading' => 'mat_reading_at',
        'mat_questions' => 'mat_questions_at',
        'mat_activity' => 'mat_activity_at',
    ];

    public const ITEM_OF = ['mat_reading' => 'reading', 'mat_questions' => 'questions', 'mat_activity' => 'activity'];

    public const TEXT_MAX = 3000;

    public const UPLOADS_PER_HOUR = 20;

    public const CANNOT_CHANGE = 'Materials can be sent once your lecture is scheduled.';

    public const SHARE_FIRST = 'Slides can be uploaded once you give "The slides may be shared" under Permissions.';

    public const NOTHING_TO_SEND = 'Upload a file or save a text first.';

    public const UPLOADED = 'Uploaded. Submit your changes for review when you are ready.';

    public const SAVED = 'Saved. Submit your changes for review when you are ready.';

    public const NOT_SAVED = 'The file could not be saved. Please try again.';

    public const SENT = 'Sent for review. The lecture team checks your changes before they go public.';

    /** "Scheduled" or later, and no outcome (the same rule as for the permissions). */
    public static function canChange(LectureProposal $proposal): bool
    {
        return ProposalStatus::outcome($proposal) === null && (int) $proposal->step >= 3;
    }

    public static function hasSlides(LectureProposal $proposal): bool
    {
        return ProposalFiles::isSlidesPath($proposal->slides_path);
    }

    /** True when anything of the materials is stored: the team's card is shown then, or from "Scheduled". */
    public static function hasAnything(LectureProposal $proposal): bool
    {
        return self::hasSlides($proposal)
            || filled($proposal->mat_reading) || filled($proposal->mat_questions) || filled($proposal->mat_activity);
    }

    /**
     * The state of each item: "missing", "pending" (stored, not sent for review yet), "sent" or, since R3-24,
     * "accepted" (sent, and not changed since the lecture team accepted the changes).
     *
     * @return array<string, array{state: 'missing'|'pending'|'sent'|'accepted', at: ?CarbonImmutable}>
     */
    public static function states(LectureProposal $proposal): array
    {
        $sentAt = $proposal->materials_sent_at;
        $acceptedAt = $proposal->materials_accepted_at;
        $out = [];
        foreach (self::ITEMS as $item => $label) {
            if ($item === self::SLIDES) {
                $has = self::hasSlides($proposal);
                $at = $proposal->slides_uploaded_at;
            } else {
                $column = array_search($item, self::ITEM_OF, true);
                $has = filled($proposal->{$column});
                $at = $proposal->{self::TEXTS[$column]};
            }
            $pending = $at !== null && ($sentAt === null || $at > $sentAt);
            $accepted = $at !== null && $acceptedAt !== null && $at <= $acceptedAt;
            $out[$item] = [
                'state' => ! $has ? 'missing' : ($pending ? 'pending' : ($accepted ? 'accepted' : 'sent')),
                'at' => $at !== null ? CarbonImmutable::instance($at) : null,
            ];
        }

        return $out;
    }

    /**
     * The items changed since the last submit (a cleared text counts), as the words of the log line.
     *
     * @return list<string>
     */
    public static function pendingItems(LectureProposal $proposal): array
    {
        return self::changedSince($proposal, $proposal->materials_sent_at);
    }

    /**
     * The items changed after a time, or ever when there is no time. Slides only while a file is stored.
     *
     * @return list<string>
     */
    public static function changedSince(LectureProposal $proposal, ?CarbonInterface $since): array
    {
        $items = [];
        foreach (self::ITEMS as $item => $label) {
            $at = $item === self::SLIDES
                ? (self::hasSlides($proposal) ? $proposal->slides_uploaded_at : null)
                : $proposal->{self::TEXTS[array_search($item, self::ITEM_OF, true)]};
            if ($at !== null && ($since === null || $at > $since)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** "8 December 2026, 14:30 (Oslo time)" in the zone of the series. */
    public static function when(?CarbonImmutable $time, string $zone): string
    {
        if ($time === null) {
            return '';
        }

        return $time->setTimezone($zone)->format('j F Y, H:i').' ('.CalendarEntry::zoneName($zone).')';
    }

    /**
     * Uploads or replaces the slides. The limit counts every post, before anything is checked or stored.
     *
     * @return array{result: 'invalid'|'refused'|'same'|'saved', errors: array<string, string>, status: ?string}
     */
    public static function uploadSlides(int $proposalId, mixed $file): array
    {
        $key = LimitKey::for('proposal-slides', (string) $proposalId);
        if (! RateLimiter::attempt($key, self::UPLOADS_PER_HOUR, fn (): bool => true, 3600)) {
            return self::fail('invalid', ['slides' => AppServiceProvider::tooMany(['Retry-After' => RateLimiter::availableIn($key)])]);
        }

        $validator = Validator::make(['slides' => $file], [
            'slides' => ['bail', 'required', 'file', 'extensions:pdf,pptx,odp', 'mimes:pdf,pptx,odp', 'max:'.UnitSlides::MAX_KILOBYTES],
        ], [
            'slides.required' => 'Choose a file.',
            'slides.file' => UnitSlides::WRONG_TYPE,
            'slides.uploaded' => UnitSlides::TOO_LARGE,
            'slides.max' => UnitSlides::TOO_LARGE,
            'slides.extensions' => UnitSlides::WRONG_TYPE,
            'slides.mimes' => UnitSlides::WRONG_TYPE,
        ]);
        if ($validator->fails()) {
            return self::fail('invalid', ['slides' => (string) $validator->errors()->first('slides')]);
        }

        // A quick look before anything is stored; the decision is made again on the locked row below.
        $proposal = LectureProposal::query()->findOrFail($proposalId);
        if (($error = self::slidesError($proposal)) !== null) {
            return self::fail('refused', ['slides' => $error]);
        }

        $path = ProposalFiles::storeSlides($file, $proposalId);
        if ($path === false) {
            return self::fail('invalid', ['slides' => self::NOT_SAVED]);
        }
        if ($path === null) {
            return self::fail('invalid', ['slides' => UnitSlides::WRONG_TYPE]);
        }
        $extension = (string) pathinfo($path, PATHINFO_EXTENSION);

        try {
            $done = DB::transaction(function () use ($proposalId, $path, $extension): array {
                $locked = LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();
                if (($error = self::slidesError($locked)) !== null) {
                    return ['error' => $error, 'old' => null];
                }
                $old = is_string($locked->slides_path) ? $locked->slides_path : null;
                $moment = self::momentAfterSend($locked);
                $locked->forceFill([
                    'slides_path' => $path, 'slides_ext' => $extension,
                    'slides_uploaded_at' => $moment, 'materials_changed_at' => $moment,
                ])->save();

                return ['error' => null, 'old' => $old];
            });
        } catch (Throwable $e) {
            // Whatever went wrong, the new file belongs to no proposal: never leave it behind.
            ProposalFiles::deleteFiles([$path]);
            throw $e;
        }

        if ($done['error'] !== null) {
            ProposalFiles::deleteFiles([$path]);

            return self::fail('refused', ['slides' => $done['error']]);
        }
        // After the commit, so that the old file is never deleted for a change that was rolled back.
        if ($done['old'] !== $path) {
            ProposalFiles::deleteFiles([$done['old']]);
        }

        return ['result' => 'saved', 'errors' => [], 'status' => self::UPLOADED];
    }

    /**
     * Saves the three texts. A text that is not in the post stays as it is; an empty one is cleared.
     *
     * @param  array<string, mixed>  $input
     * @return array{result: 'invalid'|'refused'|'same'|'saved', errors: array<string, string>, status: ?string}
     */
    public static function saveTexts(int $proposalId, array $input): array
    {
        $given = [];
        foreach (array_keys(self::TEXTS) as $field) {
            if (array_key_exists($field, $input)) {
                $value = $input[$field];
                $given[$field] = is_string($value) ? str_replace(["\r\n", "\r"], "\n", $value) : $value;
            }
        }
        $rules = [];
        $messages = [];
        foreach (array_keys(self::TEXTS) as $field) {
            $rules[$field] = ['nullable', 'string', 'max:'.self::TEXT_MAX];
            $messages[$field.'.*'] = 'This is too long.';
        }
        $validator = Validator::make($given, $rules, $messages);
        if ($validator->fails()) {
            return self::fail('invalid', collect($validator->errors()->messages())->map(fn (array $m): string => (string) $m[0])->all());
        }

        return DB::transaction(function () use ($proposalId, $validator): array {
            $locked = LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();
            if (! self::canChange($locked)) {
                return self::fail('refused', ['materials' => self::CANNOT_CHANGE]);
            }
            $moment = self::momentAfterSend($locked);
            $values = [];
            foreach ($validator->validated() as $field => $text) {
                $new = is_string($text) && trim($text) !== '' ? trim($text) : null;
                $old = is_string($locked->{$field}) && trim($locked->{$field}) !== '' ? trim(str_replace(["\r\n", "\r"], "\n", $locked->{$field})) : null;
                if ($new === $old) {
                    continue;
                }
                $values[$field] = $new;
                $values[self::TEXTS[$field]] = $moment;
            }
            if ($values === []) {
                return ['result' => 'same', 'errors' => [], 'status' => UnitPermissions::NOTHING_CHANGED];
            }
            $locked->forceFill($values + ['materials_changed_at' => $moment])->save();

            return ['result' => 'saved', 'errors' => [], 'status' => self::SAVED];
        });
    }

    /**
     * "Submit changes for review": records the time and one log line. Nothing is copied anywhere (accepting is R3-24).
     *
     * @return array{result: 'invalid'|'refused'|'same'|'saved', errors: array<string, string>, status: ?string}
     */
    public static function send(int $proposalId, ?int $actorId): array
    {
        return DB::transaction(function () use ($proposalId, $actorId): array {
            $locked = LectureProposal::query()->whereKey($proposalId)->lockForUpdate()->firstOrFail();
            if (! self::canChange($locked)) {
                return self::fail('refused', ['materials' => self::CANNOT_CHANGE]);
            }
            $pending = self::pendingItems($locked);
            if ($pending === []) {
                return ['result' => 'same', 'errors' => [], 'status' => self::NOTHING_TO_SEND];
            }
            // At least one second after the acceptance, so that a send in the same second still counts as new (R3-24).
            $moment = CarbonImmutable::instance(now()->startOfSecond());
            $accepted = $locked->materials_accepted_at;
            if ($accepted !== null && $moment <= $accepted) {
                $moment = CarbonImmutable::instance($accepted)->addSecond();
            }
            $locked->forceFill(['materials_sent_at' => $moment])->save();
            TeachingLog::write(TeachingLog::MATERIALS_SENT, $actorId, null, $locked->id, implode(' ', $pending));

            return ['result' => 'saved', 'errors' => [], 'status' => self::SENT];
        });
    }

    /**
     * The time of a change: whole seconds, and never at or before the last send or the last acceptance (R3-24), so
     * that a change in the same second as one of them still counts as new.
     */
    private static function momentAfterSend(LectureProposal $locked): CarbonImmutable
    {
        $moment = CarbonImmutable::instance(now()->startOfSecond());
        foreach ([$locked->materials_sent_at, $locked->materials_accepted_at] as $floor) {
            if ($floor !== null && $moment <= $floor) {
                $moment = CarbonImmutable::instance($floor)->addSecond();
            }
        }

        return $moment;
    }

    private static function slidesError(LectureProposal $proposal): ?string
    {
        if (! self::canChange($proposal)) {
            return self::CANNOT_CHANGE;
        }

        return $proposal->perm_slides_share ? null : self::SHARE_FIRST;
    }

    /**
     * @param  'invalid'|'refused'  $result
     * @param  array<string, string>  $errors
     * @return array{result: 'invalid'|'refused'|'same'|'saved', errors: array<string, string>, status: ?string}
     */
    private static function fail(string $result, array $errors): array
    {
        return ['result' => $result, 'errors' => $errors, 'status' => null];
    }
}
