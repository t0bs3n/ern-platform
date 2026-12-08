<?php

namespace App\Teaching;

use App\Http\Requests\Admin\TeachingUnitDraftRequest;
use App\Models\Publication;
use App\Models\TeachingUnit;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Publishing a teaching unit (R3-03): the checks for the chosen level, and the copy of the saved
 * draft into the columns. Both run inside the controller's transaction, on the row that is locked.
 * The permissions and the address are never touched here. The slides are copied from the draft only when
 * the draft has the key (R3-05), and only while the speaker allows sharing them.
 */
final class UnitPublisher
{
    public const NEEDS_DRAFT = 'Save a draft first.';

    public const READING_GONE = 'A reading is no longer in the research database. Remove it before publishing.';

    public const TOO_MANY_READINGS = 'At most 10 essential readings.';

    public const RECORDING_NOT_ALLOWED = 'The speaker has not allowed the recording to be shown yet.';

    public const SLIDES_NOT_ALLOWED = 'The speaker has not allowed the slides to be shared.';

    public const SLIDES_BROKEN = 'The slides file of the draft is missing. Add the slides again.';

    /** The text columns that can never be empty: the publishing check refuses an empty value. */
    private const MUST_HAVE = ['title', 'speaker_line', 'topic', 'level'];

    /**
     * What stops this unit from going public at this level. The values are the draft's where the draft
     * has the key, else the columns. The permission is read from the locked row, never from a form.
     *
     * @return array<string, string> the first message for each field, empty when nothing stops it
     */
    public static function check(TeachingUnit $locked, string $status): array
    {
        $values = self::effective($locked);
        $rules = TeachingUnitDraftRequest::fieldRules();
        $messages = TeachingUnitDraftRequest::fieldMessages();

        array_unshift($rules['speaker_line'], 'required');
        array_unshift($rules['topic'], 'required');
        array_unshift($rules['level'], 'required');
        $messages += [
            'speaker_line.required' => 'Enter the speakers and institutions.',
            'topic.required' => 'Enter a topic.',
            'level.required' => 'Please choose one.',
        ];

        if ($status !== TeachingUnit::DRAFT) {
            $rules += [
                'recording_id' => ['required', 'string', 'max:32'],
                'recording_provider' => ['required', 'string', 'max:8'],
                'recording_minutes' => ['required', 'integer', 'between:1,180'],
            ];
            $messages += [
                'recording_id.*' => 'Add the link to the recording.',
                'recording_provider.*' => 'Add the link to the recording.',
                'recording_minutes.*' => 'Enter the length in minutes.',
            ];
        }
        if ($status === TeachingUnit::READY) {
            foreach (['outcomes', 'questions_before', 'questions_seminar', 'activity'] as $key) {
                array_unshift($rules[$key], 'required');
            }
            $messages += [
                'outcomes.required' => 'Enter at least one learning outcome.',
                'questions_before.required' => 'Enter at least one question.',
                'questions_seminar.required' => 'Enter at least one question.',
                'activity.required' => 'Describe the activity.',
            ];
        }

        $errors = [];
        foreach (Validator::make($values, $rules, $messages)->errors()->messages() as $key => $list) {
            $errors[$key] = $list[0];
        }

        if ($status !== TeachingUnit::DRAFT && $locked->permission_recording !== true) {
            $errors['permission_recording'] = self::RECORDING_NOT_ALLOWED;
        }

        $errors += self::checkRecordingShapes($values);
        $errors += self::checkSlides($locked);
        // The link field answers to the link errors of the three stored columns too.
        if (! isset($errors['recording_url']) && (isset($errors['recording_id']) || isset($errors['recording_provider']))) {
            $errors['recording_url'] = $errors['recording_id'] ?? $errors['recording_provider'];
        }

        $ids = UnitDraft::readingIds($locked);
        if (count($ids) > UnitDraft::READINGS_MAX) {
            $errors['publication_ids'] = self::TOO_MANY_READINGS;
        } elseif ($ids !== [] && Publication::published()->whereIn('id', $ids)->count() !== count($ids)) {
            $errors['publication_ids'] = self::READING_GONE;
        }

        return $errors;
    }

    /**
     * A new slides file in the draft needs the permission to share, read from the locked row, and a file that is there.
     * A value in the draft that UnitSlides never made is ignored here and by publish().
     *
     * @return array<string, string>
     */
    private static function checkSlides(TeachingUnit $locked): array
    {
        $draft = is_array($locked->draft) ? $locked->draft : [];
        $path = $draft['slides_path'] ?? null;
        // Null removes the slides, and a value that is not a path made by UnitSlides never counts (it is never copied).
        if (! UnitSlides::isStoredPath($path)) {
            return [];
        }
        if ($locked->permission_slides_share !== true) {
            return ['slides' => self::SLIDES_NOT_ALLOWED];
        }
        $extension = $draft['slides_ext'] ?? null;
        if (! in_array($extension, UnitSlides::TYPES, true) || ! str_ends_with($path, '.'.$extension)
            || ! Storage::disk('local')->exists($path)) {
            return ['slides' => self::SLIDES_BROKEN];
        }

        return [];
    }

    /**
     * The stored shape of the recording, the chapters and the transcript (R3-04), for every level: a hand-edited
     * draft with a bad id, bad chapters or a too long text never reaches the columns. The link errors sit on the
     * link field, which has the key recording_url.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    private static function checkRecordingShapes(array $values): array
    {
        $errors = [];
        $provider = is_string($values['recording_provider'] ?? null) ? $values['recording_provider'] : null;
        $id = is_string($values['recording_id'] ?? null) ? $values['recording_id'] : null;
        if ($id !== null && $id !== '' && Recording::fromStored($provider, $id) === null) {
            $errors['recording_url'] = Recording::MESSAGE;
        }

        $minutes = $values['recording_minutes'] ?? null;
        if (! Chapters::isValidStored($values['chapters'] ?? null, is_int($minutes) ? $minutes : null)) {
            $errors['chapters'] = 'The chapters do not fit the recording. Save them again.';
        }
        $transcript = $values['transcript'] ?? null;
        if ($transcript !== null && (! is_string($transcript) || mb_strlen($transcript) > Transcript::MAX)) {
            $errors['transcript'] = 'The transcript is too long: at most 150,000 characters.';
        }
        $where = $values['recorded_where'] ?? null;
        if ($where !== null && (! is_string($where) || mb_strlen($where) > 150)) {
            $errors['recorded_where'] = 'This is too long.';
        }
        $on = $values['recorded_on'] ?? null;
        if ($on !== null && (! is_string($on) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $on, $d) !== 1 || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1]))) {
            $errors['recorded_on'] = 'Enter a valid date.';
        }

        return $errors;
    }

    /**
     * Copies the draft into the columns, writes the readings with their positions, sets the version
     * and the time, and clears the draft. Returns the new minor version. The saving listener of the
     * model is the last guard against a withheld title (it throws WithheldTalkException).
     * When the draft has the slides key, the slides are swapped too, and the file they replace is put in
     * $replacedFile: the caller deletes it after the commit.
     */
    public static function publish(TeachingUnit $locked, string $status, int $actor, ?string &$replacedFile = null): int
    {
        $draft = is_array($locked->draft) ? $locked->draft : [];
        $minor = UnitDraft::nextMinor($locked);

        foreach (UnitDraft::copyKeys() as $key) {
            if (array_key_exists($key, $draft)) {
                $locked->forceFill([$key => self::column($key, $draft[$key])]);
            }
        }

        // Absent: the slides stay as they are. Null: they are removed. A path: the new file replaces the old one.
        if (array_key_exists('slides_path', $draft) && ($draft['slides_path'] === null || UnitSlides::isStoredPath($draft['slides_path']))) {
            $new = is_string($draft['slides_path']) ? $draft['slides_path'] : null;
            $old = $locked->slides_path;
            $replacedFile = is_string($old) && $old !== $new ? $old : null;
            $locked->forceFill(['slides_path' => $new, 'slides_ext' => $new === null ? null : $draft['slides_ext']]);
        }

        if (array_key_exists('publication_ids', $draft)) {
            $sync = [];
            foreach (UnitDraft::readingIds($locked) as $index => $id) {
                $sync[$id] = ['position' => $index + 1];
            }
            $locked->publications()->sync($sync);
        }

        $locked->forceFill([
            'status' => $status,
            'version_minor' => $minor,
            'published_at' => now(),
            'draft' => null,
            'draft_saved_at' => null,
            'draft_saved_by' => null,
        ])->save();

        return $minor;
    }

    /** @return array<string, mixed> */
    private static function effective(TeachingUnit $unit): array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        $values = [];
        foreach (UnitDraft::copyKeys() as $key) {
            $value = array_key_exists($key, $draft) ? $draft[$key] : $unit->getAttribute($key);
            $values[$key] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $values;
    }

    /** A draft value as it goes into its column: the columns that cannot be empty never get null. */
    private static function column(string $key, mixed $value): mixed
    {
        if ($key === 'prerequisites' && ($value === null || $value === '')) {
            return 'None';
        }
        if ($key === 'transcript_checked') {
            return (bool) $value;
        }
        if (in_array($key, self::MUST_HAVE, true) && ! is_string($value)) {
            return '';
        }

        return $value;
    }
}
