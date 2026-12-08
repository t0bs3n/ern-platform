<?php

namespace App\Http\Controllers\Admin;

use RuntimeException;

/** A rule of the autumn program found under a lock: the message goes to one field of the form (R3-11). */
class SeriesRefused extends RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
