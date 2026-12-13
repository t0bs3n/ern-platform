<?php

namespace App\Console\Commands;

use App\Conference\MemberAgenda;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/** Deletes members' agenda rows 90 days after the conference's last day (R4-14). Reports only the number, never who or what. */
#[Signature('ern:delete-old-agendas')]
#[Description("Delete members' conference agenda rows 90 days after the conference's last day")]
class DeleteOldAgendas extends Command
{
    public function handle(): int
    {
        $deleted = MemberAgenda::deleteOld();

        $this->info("Deleted {$deleted} old agenda row(s).");

        return self::SUCCESS;
    }
}
