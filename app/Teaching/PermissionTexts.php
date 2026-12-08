<?php

namespace App\Teaching;

/**
 * The wording of the speaker's three permissions (open question 2, answered 7 December 2026) and the
 * version of that wording. The version is stored with every permission that is recorded. The board
 * approves the exact text before the platform goes live (R3-27), and changes the version then.
 * The speaker's page (R3-22) uses the same texts.
 */
final class PermissionTexts
{
    /** At most 16 characters (the column `permissions_text_version`). */
    public const VERSION = 'q2-2026-12-07';

    public const RECORDING = 'The recording and its transcript may be shown and linked';

    public const SLIDES_SHARE = 'The slides may be shared in the teaching package';

    public const SLIDES_ADAPT = 'Teachers may adapt the slides';

    /** The three columns, each with its label. */
    public const LABELS = [
        'permission_recording' => self::RECORDING,
        'permission_slides_share' => self::SLIDES_SHARE,
        'permission_slides_adapt' => self::SLIDES_ADAPT,
    ];
}
