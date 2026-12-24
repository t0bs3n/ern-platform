<?php

namespace App\Atlas;

use RuntimeException;

/** Why the files of the atlas could not be made: one of the fixed words of BuildStatus::ERRORS, or `closed` when
 * the files were taken away while they were made (then it is no failure). */
final class BuildFailed extends RuntimeException {}
