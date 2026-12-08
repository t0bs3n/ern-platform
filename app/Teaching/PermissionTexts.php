<?php

namespace App\Teaching;

/**
 * The wording of the speaker's three permissions (open question 2, answered 7 December 2026) and the
 * version of that wording. The version is stored with every permission that is recorded. The board
 * approves the exact text before the platform goes live (R3-27), and changes the version then.
 * The speaker's page (R3-22) uses the same texts.
 *
 * R3-22 added the sentence above the boxes. Like the three labels, it waits for the board's approval in R3-27, which
 * also sets the new version. VERSION stays as it is until then: nothing goes live before R3-27.
 */
final class PermissionTexts
{
    /** At most 16 characters (the column `permissions_text_version`). */
    public const VERSION = 'q2-2026-12-07';

    public const RECORDING = 'The recording and its transcript may be shown and linked';

    public const SLIDES_SHARE = 'The slides may be shared in the teaching package';

    public const SLIDES_ADAPT = 'Teachers may adapt the slides';

    /** The line above the boxes on the speaker's page (R3-22, new wording). */
    public const NOT_CALLED_BACK = 'Packages that teachers have already downloaded cannot be called back.';

    /** The three columns, each with its label. */
    public const LABELS = [
        'permission_recording' => self::RECORDING,
        'permission_slides_share' => self::SLIDES_SHARE,
        'permission_slides_adapt' => self::SLIDES_ADAPT,
    ];
}
