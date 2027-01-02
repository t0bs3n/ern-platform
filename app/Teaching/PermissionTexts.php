<?php

namespace App\Teaching;

/**
 * The wording of the speaker's three permissions (open question 2, answered 7 December 2026), the sentences around the
 * boxes (R3-22, R3-34) and the version of the wording, which is stored with every permission that is recorded. The board
 * approved the texts in R3-27. A new wording needs a new version. The speaker's page (R3-22) uses the same texts.
 *
 * Each of the four sentences about what the permissions mean (EFFECTS, R3-34) was checked against the code: the recording
 * permission is read on every request (R3-07), the platform never touches the video on YouTube or Twitch (R3-04),
 * withdrawing the share permission deletes the slides and the adapt permission cannot stand without it (R3-05, R3-22),
 * the program copies name and title (R3-21).
 */
final class PermissionTexts
{
    /**
     * At most 16 characters (the column `permissions_text_version`). The texts were approved by the board in R3-27
     * (Tobi, 21 December 2026), with the longer adapt permission; earlier permissions keep their version `q2-2026-12-07`.
     */
    public const VERSION = 'b-2026-12-21';

    public const RECORDING = 'The recording and its transcript may be shown and linked';

    public const SLIDES_SHARE = 'The slides may be shared in the teaching package';

    public const SLIDES_ADAPT = 'Teachers may adapt the slides for their teaching, with credit to me';

    /** The line above the boxes on the speaker's page (R3-22, new wording). */
    public const NOT_CALLED_BACK = 'Packages that teachers have already downloaded cannot be called back.';

    /** What the permissions mean, in plain words (R3-34, new wording). Shown under NOT_CALLED_BACK. */
    public const PUBLIC_PROGRAM = 'Your name and the title of your lecture appear in the public program.';

    public const RECORDING_OFFLINE = 'If you withdraw the permission for the recording, the teaching unit goes offline at once.';

    public const VIDEO_STAYS = 'A video on YouTube or Twitch stays there until it is taken down there.';

    public const SLIDES_DELETED = 'If you withdraw both slide permissions, the slides are deleted.';

    public const EFFECTS = [
        self::PUBLIC_PROGRAM,
        self::RECORDING_OFFLINE,
        self::VIDEO_STAYS,
        self::SLIDES_DELETED,
    ];

    /** The three columns, each with its label. */
    public const LABELS = [
        'permission_recording' => self::RECORDING,
        'permission_slides_share' => self::SLIDES_SHARE,
        'permission_slides_adapt' => self::SLIDES_ADAPT,
    ];
}
