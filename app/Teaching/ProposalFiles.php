<?php

namespace App\Teaching;

use Illuminate\Support\Facades\Storage;
use Throwable;

/** The files of a proposal on the private disk (R3-18). No file exists before R3-22 and R3-23; the folder name is fixed here. */
final class ProposalFiles
{
    private const DISK = 'local';

    public static function folder(int $proposalId): string
    {
        return 'teaching/proposals/'.$proposalId;
    }

    /** Removes the folder. A failure is reported and never stops the caller. */
    public static function deleteFolder(int $proposalId): void
    {
        try {
            Storage::disk(self::DISK)->deleteDirectory(self::folder($proposalId));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
