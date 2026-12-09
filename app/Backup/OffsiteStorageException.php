<?php

namespace App\Backup;

/**
 * The off-site storage refused or failed (R1-34). It carries a fixed word and the status number only: never the
 * address, the user, the password, a response body or the original exception (Laravel would print the address of a
 * connection error). `cause` is the class name of the original exception, for the technical log.
 */
class OffsiteStorageException extends \RuntimeException
{
    public function __construct(public readonly string $problem, public readonly ?int $status = null, public readonly ?string $cause = null)
    {
        parent::__construct('The off-site storage could not be used.');
    }
}
