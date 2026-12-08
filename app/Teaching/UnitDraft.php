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

    /** The fields that hold one item per line. */
    public const LINE_FIELDS = ['outcomes', 'questions_before', 'questions_seminar'];

    /** Times in the Teaching tab are shown in the series' time zone. */
    public const TIMEZONE = 'Europe/Oslo';

    /** The draft if there is one, otherwise the published columns (the keys of R3-02 only). @return array<string, mixed> */
    public static function current(TeachingUnit $unit): array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        $out = [];
        foreach (self::FIELDS as $key) {
            $out[$key] = array_key_exists($key, $draft) ? $draft[$key] : $unit->getAttribute($key);
        }

        return $out;
    }

    /**
     * The draft after a save: the existing draft, or every content column when there is none, with
     * only the validated keys of R3-02 written over it.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function merge(TeachingUnit $unit, array $validated): array
    {
        if (is_array($unit->draft)) {
            $draft = $unit->draft;
        } else {
            $draft = [];
            foreach ((new TeachingUnit)->getFillable() as $column) {
                $value = $unit->getAttribute($column);
                $draft[$column] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
            }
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

        return $draft;
    }

    /** The time of the last draft save as Unix seconds, or null when there is no draft. */
    public static function stamp(TeachingUnit $unit): ?int
    {
        return $unit->draft_saved_at?->getTimestamp();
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
