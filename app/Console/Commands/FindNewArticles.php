<?php

namespace App\Console\Commands;

use App\Database\ArticleSearch;
use App\Database\SearchStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Every night: looks for new esports articles in Crossref, OpenAlex and PubMed and puts them in
 * the queue (R2-16). A failing source is shown in the Database tab; the command still ends well,
 * so one source does not make the whole scheduler look broken.
 */
#[Signature('ern:find-new-articles')]
#[Description('Look for new esports articles in Crossref, OpenAlex and PubMed and put them in the queue')]
class FindNewArticles extends Command
{
    public function handle(ArticleSearch $search): int
    {
        $sources = [];
        foreach (SearchStatus::SOURCES as $key => $class) {
            $sources[$key] = app($class);
        }

        $results = $search->run($sources, CarbonImmutable::now()->addMinutes(ArticleSearch::RUN_MINUTES));

        foreach ($results as $key => $result) {
            $name = $sources[$key]->name();
            if ($result['error'] !== null) {
                // The messages already start with the name of the source.
                $this->warn($result['error']);
            } else {
                $this->info($name.': '.$result['new'].' new, '.$result['known'].' already known, '.$result['skipped'].' without a search word.');
            }
        }

        return self::SUCCESS;
    }
}
