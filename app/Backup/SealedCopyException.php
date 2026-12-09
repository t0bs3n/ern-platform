<?php

namespace App\Backup;

/** A sealed copy could not be made or opened (R1-34). The message is always one fixed sentence: never a path, key or error text. */
class SealedCopyException extends \RuntimeException {}
