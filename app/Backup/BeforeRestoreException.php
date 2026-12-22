<?php

namespace App\Backup;

use RuntimeException;

/** Its message is a fixed sentence without a path or a value: the restore prints it (R1-65). */
class BeforeRestoreException extends RuntimeException {}
