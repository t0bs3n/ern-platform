<?php

namespace App\Teaching;

use App\Models\TeachingUnit;
use Carbon\CarbonImmutable;

/**
 * The rules for recording the speaker's permissions in the editor (R3-05). Every decision is made
 * against the locked row, never against the form: the form only says what is wanted. Nothing here
 * writes a log line or deletes a file: the controller does that, in the transaction and after it.
 */
final class UnitPermissions
{
    public const NOTHING_CHANGED = 'Nothing changed.';

    public const ADAPT_NEEDS_SHARE = 'Teachers may adapt the slides only when the slides may be shared.';

    public const NEEDS_DATE = 'Enter the date on the paper.';

    public const FUTURE_DATE = 'The date cannot be in the future.';

    public const WITHDRAWN = 'The speaker withdrew a permission in My lectures. Only the speaker, or an admin with a paper permission dated later, can give it back.';

    public const STALE = 'The permissions changed in the meantime. Reload the page.';

    public const RECORDING_OFFLINE = 'The unit is offline until the recording may be shown again.';

    public const SAVED = 'The permissions are saved. They apply at once.';

    /** A fingerprint of what is stored, sent with the form to find a form that was loaded before another change. */
    public static function fingerprint(TeachingUnit $unit): string
    {
        return hash('sha256', json_encode([
            (bool) $unit->permission_recording,
            (bool) $unit->permission_slides_share,
            (bool) $unit->permission_slides_adapt,
            $unit->permissions_source,
            $unit->permissions_at?->getTimestamp(),
            $unit->permissions_text_version,
            $unit->permission_withdrawn_at?->getTimestamp(),
        ], JSON_THROW_ON_ERROR));
    }

    /** The calendar day (Oslo) of a stored time. */
    public static function dayOf(\DateTimeInterface $time): string
    {
        return CarbonImmutable::instance($time)->setTimezone(UnitDraft::TIMEZONE)->format('Y-m-d');
    }

    /**
     * Applies the wanted permissions to the locked row (it is saved here) or says why not.
     *
     * @param  array<string, bool>  $wanted  the three columns of PermissionTexts::LABELS
     * @return array{errors: array<string, string>, recordingTakenAway: bool, files: list<string>, detail: string, taken: list<string>}
     */
    public static function change(TeachingUnit $locked, array $wanted, ?string $paperDate, bool $isAdmin): array
    {
        $none = ['errors' => [], 'recordingTakenAway' => false, 'files' => [], 'detail' => '', 'taken' => []];
        $fail = fn (string $field, string $message): array => ['errors' => [$field => $message]] + $none;

        $current = [];
        foreach (array_keys(PermissionTexts::LABELS) as $key) {
            $current[$key] = $locked->getAttribute($key) === true;
            $wanted[$key] = ($wanted[$key] ?? false) === true;
        }

        if ($wanted['permission_slides_adapt'] && ! $wanted['permission_slides_share']) {
            return $fail('permission_slides_adapt', self::ADAPT_NEEDS_SHARE);
        }
        if ($wanted === $current) {
            return $fail('permissions', self::NOTHING_CHANGED);
        }

        $gives = false;
        foreach ($wanted as $key => $on) {
            $gives = $gives || ($on && ! $current[$key]);
        }

        if ($gives) {
            $withdrawn = $locked->permission_withdrawn_at;
            if ($withdrawn !== null && ! $isAdmin) {
                return $fail('permissions', self::WITHDRAWN);
            }
            if ($paperDate === null || $paperDate === '') {
                return $fail('permissions_paper_date', self::NEEDS_DATE);
            }
            $paper = CarbonImmutable::createFromFormat('!Y-m-d', $paperDate, UnitDraft::TIMEZONE);
            if ($paper === false || $paper->format('Y-m-d') !== $paperDate) {
                return $fail('permissions_paper_date', self::NEEDS_DATE);
            }
            if ($paperDate > now(UnitDraft::TIMEZONE)->format('Y-m-d')) {
                return $fail('permissions_paper_date', self::FUTURE_DATE);
            }
            if ($withdrawn !== null && $paperDate <= self::dayOf($withdrawn)) {
                $day = CarbonImmutable::instance($withdrawn)->setTimezone(UnitDraft::TIMEZONE)->format('j F Y');

                return $fail('permissions_paper_date', "The paper must be dated after the speaker's withdrawal on ".$day.'.');
            }
            $locked->forceFill([
                'permissions_source' => TeachingUnit::SOURCE_PAPER,
                'permissions_at' => $paper->utc(),
                'permissions_text_version' => PermissionTexts::VERSION,
            ]);
        }

        // Taking a permission away keeps the source, the date and the version: they prove what is left.
        $files = [];
        if (! $wanted['permission_slides_share']) {
            $files = self::dropSlides($locked);
        }
        $locked->forceFill($wanted)->save();

        return [
            'errors' => [],
            'recordingTakenAway' => $current['permission_recording'] && ! $wanted['permission_recording'],
            'files' => $files,
            'detail' => self::detail($locked),
            // The permissions that were on and are off now (for the record of withdrawals, R3-32).
            'taken' => array_values(array_filter(array_keys(PermissionTexts::LABELS), fn (string $key) => $current[$key] && ! $wanted[$key])),
        ];
    }

    /**
     * Clears the unit's slides (the published columns and the draft's keys) on the locked row, without saving, and
     * returns every file they pointed to, so that the caller deletes them after the commit. Used by the lecture team
     * (R3-05) and by the speaker (R3-22).
     *
     * @return list<string>
     */
    public static function dropSlides(TeachingUnit $unit): array
    {
        $files = UnitSlides::paths($unit);
        $draft = is_array($unit->draft) ? $unit->draft : null;
        if ($draft !== null) {
            unset($draft['slides_path'], $draft['slides_ext']);
            $unit->forceFill(['draft' => $draft]);
        }
        $unit->forceFill(['slides_path' => null, 'slides_ext' => null]);

        return $files;
    }

    /** The values for the log line: only flags, a source word, a date and a version. At most 60 characters. */
    public static function detail(TeachingUnit $unit): string
    {
        $text = 'rec='.(int) $unit->permission_recording.' share='.(int) $unit->permission_slides_share.' adapt='.(int) $unit->permission_slides_adapt;
        if ($unit->permissions_source !== null) {
            $text .= ' '.$unit->permissions_source;
            if ($unit->permissions_at !== null) {
                $text .= ' '.self::dayOf($unit->permissions_at);
            }
        }
        if ($unit->permissions_text_version !== null) {
            $text .= ' '.$unit->permissions_text_version;
        }

        return mb_substr($text, 0, 60);
    }
}
