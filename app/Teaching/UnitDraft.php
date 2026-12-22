<?php

namespace App\Teaching;

use App\Models\TeachingUnit;

/**
 * The draft of a teaching unit (R3-02): a JSON copy of the content fields, saved without touching the
 * published columns. Later tasks add their own keys (readings, recording, slides). `merge()` keeps
 * every key it does not own, so a save of the editor never drops what another task put there.
 */
final class UnitDraft
{
    /** The content keys owned by R3-02. */
    public const FIELDS = [
        'title', 'speaker_line', 'topic', 'level', 'prerequisites', 'brief_start', 'brief_purpose',
        'brief_conclusion', 'outcomes', 'questions_before', 'questions_seminar', 'activity',
    ];

    /** The draft keys of the recording (R3-04). The columns have the same names. */
    public const RECORDING_KEYS = [
        'recording_provider', 'recording_id', 'recording_minutes', 'chapters', 'recorded_on', 'recorded_where',
        'transcript', 'transcript_checked',
    ];

    /** The fields that hold one item per line. */
    public const LINE_FIELDS = ['outcomes', 'questions_before', 'questions_seminar'];

    /** At most this many essential readings in a unit (R3-03). */
    public const READINGS_MAX = 10;

    /** Times in the Teaching tab are shown in the series' time zone. */
    public const TIMEZONE = 'Europe/Oslo';

    /**
     * The draft keys that publishing copies into the columns (R3-03): the content columns of the model.
     * Never the slug, the status, the permissions, the version, the slides or the draft's own columns.
     *
     * @return list<string>
     */
    public static function copyKeys(): array
    {
        return (new TeachingUnit)->getFillable();
    }

    /**
     * The essential readings as publication ids in order: the draft's list if the draft has one,
     * otherwise the published readings by position.
     *
     * @return list<int>
     */
    public static function readingIds(TeachingUnit $unit): array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        if (array_key_exists('publication_ids', $draft)) {
            $ids = [];
            foreach (is_array($draft['publication_ids']) ? $draft['publication_ids'] : [] as $id) {
                if (is_int($id) && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }

            return $ids;
        }

        return $unit->publications()->pluck('publications.id')->map(fn ($id) => (int) $id)->all();
    }

    /** The draft if there is one, otherwise the published columns (the keys of R3-02 and the recording). @return array<string, mixed> */
    public static function current(TeachingUnit $unit): array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        $out = [];
        foreach ([...self::FIELDS, ...self::RECORDING_KEYS] as $key) {
            $value = array_key_exists($key, $draft) ? $draft[$key] : $unit->getAttribute($key);
            $out[$key] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
        }

        return $out;
    }

    /**
     * The draft after a save: the existing draft, or every content column when there is none, with
     * only the validated keys of R3-02 written over it. A new draft also starts with the published readings.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $recording  the parsed recording values of the form (R3-04); only the keys the form sent
     * @return array<string, mixed>
     */
    public static function merge(TeachingUnit $unit, array $validated, array $recording = []): array
    {
        if (is_array($unit->draft)) {
            $draft = $unit->draft;
        } else {
            $draft = [];
            foreach ((new TeachingUnit)->getFillable() as $column) {
                $value = $unit->getAttribute($column);
                $draft[$column] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
            }
            $draft['publication_ids'] = self::readingIds($unit);
        }

        foreach (self::FIELDS as $key) {
            if (! array_key_exists($key, $validated)) {
                continue;
            }
            $value = $validated[$key];
            if (in_array($key, self::LINE_FIELDS, true)) {
                $value = Lines::join(Lines::split(is_string($value) ? $value : null));
            }
            $value = is_string($value) ? trim($value) : $value;
            if ($value === '' || $value === null) {
                $value = $key === 'prerequisites' ? 'None' : null;
            }
            $draft[$key] = $value;
        }

        foreach (self::RECORDING_KEYS as $key) {
            if (array_key_exists($key, $recording)) {
                $draft[$key] = $recording[$key];
            }
        }
        // A transcript that nobody has is never "checked by a person".
        if (array_key_exists('transcript_checked', $draft) && ! (is_string($draft['transcript'] ?? null) && $draft['transcript'] !== '')) {
            $draft['transcript_checked'] = false;
        }

        return $draft;
    }

    /**
     * What a form carries to be found out when it is old: the time of the last draft save as Unix seconds. Without a draft it is the
     * published version as a number below zero (R3-35), so that a page opened before "saved and published" is refused; null for a
     * unit that was never published.
     */
    public static function stamp(TeachingUnit $unit): ?int
    {
        return $unit->draft_saved_at?->getTimestamp() ?? ($unit->version_minor === null ? null : -1 - $unit->version_minor);
    }

    /** True when the title of the unit, or the title in its draft, is one of the two withheld talks. */
    public static function isWithheld(TeachingUnit $unit): bool
    {
        $title = self::current($unit)['title'] ?? null;

        return WithheldTalks::isWithheld($unit->title) || (is_string($title) && WithheldTalks::isWithheld($title));
    }

    /** The version number the next publishing would give: 1.0 for a unit never published, else one more. */
    public static function nextMinor(TeachingUnit $unit): int
    {
        return $unit->version_minor === null ? 0 : $unit->version_minor + 1;
    }
}
