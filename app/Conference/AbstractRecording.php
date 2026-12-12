<?php

namespace App\Conference;

use App\Models\ConferenceAbstract;

/**
 * The recording part of the abstract editor (R4-09): the words, the two field lists that decide which log line is
 * written, and the fingerprint that tells a save made from an old page from a current one.
 */
final class AbstractRecording
{
    public const STALE_MESSAGE = 'The recording changed in the meantime. Reload the page.';

    public const SAVED_MESSAGE = 'Saved.';

    public const WITHDRAWN_MESSAGE = 'The recording is no longer shown.';

    public const CHOOSE_ONE = 'Please choose one.';

    public const SOURCE_MESSAGE = 'Choose where the presenters agreed.';

    public const DATE_REQUIRED_MESSAGE = 'Enter the date of the agreement.';

    public const DATE_INVALID_MESSAGE = 'Enter a valid date.';

    public const DATE_FUTURE_MESSAGE = 'The date of the agreement cannot be in the future.';

    public const MINUTES_MESSAGE = 'Enter a number of minutes from 1 to 180.';

    public const PLAIN_TEXT_MESSAGE = 'Use plain text.';

    /** A change in one of these writes the content log line `edited`. */
    public const RECORDING_PART = [
        'recording_provider', 'recording_id', 'recording_minutes', 'recording_soon', 'transcript', 'transcript_checked',
    ];

    /** A change in one of these writes the line `agreement` and a row of the history. */
    public const AGREEMENT_PART = ['recording_agreed', 'recording_agreed_source', 'recording_agreed_on'];

    /**
     * A hash of everything this form shows and saves. The page carries it; a save made from a page that no longer
     * matches the stored row is refused, so an old page can never tick again what a colleague unticked.
     */
    public static function fingerprint(ConferenceAbstract $abstract): string
    {
        return hash('sha256', (string) json_encode([
            $abstract->recording_provider,
            $abstract->recording_id,
            $abstract->recording_minutes,
            (bool) $abstract->recording_soon,
            $abstract->transcript === null ? null : hash('sha256', $abstract->transcript),
            (bool) $abstract->transcript_checked,
            (bool) $abstract->recording_agreed,
            $abstract->recording_agreed_source,
            $abstract->recording_agreed_on?->format('Y-m-d'),
        ]));
    }
}
