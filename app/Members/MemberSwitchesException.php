<?php

namespace App\Members;

use RuntimeException;

/** A list of switches that cannot be read (R1-63). The message is fixed text with the name of the file, so it may be printed. */
final class MemberSwitchesException extends RuntimeException {}
