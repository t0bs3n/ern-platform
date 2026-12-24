<?php

namespace App\Console\Commands;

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
 * coming back. A person whose works are all hidden still has works and stays. A count only, never a name.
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
