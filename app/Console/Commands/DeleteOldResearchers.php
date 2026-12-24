<?php

namespace App\Console\Commands;

use App\Models\PublicationReport;
use App\Models\Researcher;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes researchers who have had no work for 90 days (R9-08). Never one who objected: that row is what stops them from
 * coming back. A person whose works are all hidden still has works and stays, and so does one with an open note (R9-24). A count only, never a name.
 */
#[Signature('ern:delete-old-researchers')]
#[Description('Delete researchers without works after 90 days, never those who objected')]
class DeleteOldResearchers extends Command
{
    public function handle(): int
    {
        try {
            $deleted = DB::table('researchers')
                ->where('state', '<>', Researcher::OBJECTED)
                ->whereNull('objected_at')
                ->where('updated_at', '<=', now()->subDays(Researcher::KEEP_WITHOUT_WORKS_DAYS))
                ->whereNotExists(fn (Builder $works) => $works->selectRaw('1')->from('work_researchers')->whereColumn('work_researchers.researcher_id', 'researchers.id'))
                // An open objection must be read first: the next import could bring the person back.
                ->whereNotExists(fn (Builder $notes) => $notes->selectRaw('1')->from('publication_reports')->whereColumn('publication_reports.researcher_id', 'researchers.id')->where('publication_reports.status', PublicationReport::OPEN))
                ->delete();
        } catch (Throwable $e) {
            // Not report($e): the message could hold bound values.
            Log::warning('Deleting researchers without works failed.', ['error' => class_basename($e)]);
            $this->error('The researchers without works could not be deleted. The technical log names the error.');

            return self::FAILURE;
        }

        $this->info("Deleted {$deleted} researcher(s) without works.");

        return self::SUCCESS;
    }
}
