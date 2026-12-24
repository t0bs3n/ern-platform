<?php

namespace App\Console\Commands;

use App\Database\Classifier;
use App\Database\ClassifierStatus;
use App\Models\PublicationCandidate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Every hour: asks Claude Haiku for a suggestion for found articles that have none yet (R2-18).
 * Off without a key. Writes only the suggestion columns, never the status.
 */
#[Signature('ern:classify-candidates')]
#[Description('Suggest esports or not, and up to three topics, for found articles (off without a key)')]
class ClassifyCandidates extends Command
{
    public const PER_RUN = 20;

    public const MAX_ATTEMPTS = 3;

    public const RUN_MINUTES = 3;

    public function handle(Classifier $classifier): int
    {
        if (! Classifier::enabled()) {
            $this->line('The article check is off: no key is configured.');

            return self::SUCCESS;
        }

        $limit = Classifier::dailyLimit();
        $budget = min(self::PER_RUN, $limit - ClassifierStatus::callsToday());
        if ($budget <= 0) {
            $this->line('The daily limit of '.$limit.' checks is reached.');

            return self::SUCCESS;
        }

        $deadline = CarbonImmutable::now()->addMinutes(self::RUN_MINUTES);
        $candidates = PublicationCandidate::query()
            ->where('status', PublicationCandidate::NEW)->whereNull('classified_at')->where('classify_attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('found_at')->orderBy('id')->limit($budget)->get();

        $esports = $not = $failed = $sent = 0;
        $error = null;
        foreach ($candidates as $candidate) {
            if (CarbonImmutable::now()->greaterThanOrEqualTo($deadline)) {
                break;
            }
            ClassifierStatus::countCall();
            $sent++;
            $result = $classifier->classify($candidate);

            if ($result->ok) {
                PublicationCandidate::query()->whereKey($candidate->id)->where('status', PublicationCandidate::NEW)->update([
                    'esports' => $result->esports,
                    'suggested_topics' => $result->topics === [] ? null : implode(';', $result->topics),
                    'classifier_note' => $result->reason,
                    'classified_at' => now(),
                    'classify_attempts' => $candidate->classify_attempts + 1,
                ]);
                $error = null;
                $result->esports ? $esports++ : $not++;

                continue;
            }

            $failed++;
            $error = $result->error;
            if ($result->countsAsAttempt) {
                PublicationCandidate::query()->whereKey($candidate->id)->where('status', PublicationCandidate::NEW)
                    ->update(['classify_attempts' => $candidate->classify_attempts + 1]);
            }
            if ($result->stopRun) {
                break;
            }
        }

        // A run that sent nothing proves nothing: the last problem stays until a request is answered.
        if ($sent > 0) {
            ClassifierStatus::setError($error);
        }
        ClassifierStatus::markRun();
        if ($error !== null) {
            $this->warn($error);
        }
        $this->info('Checked '.($esports + $not + $failed).' articles: '.$esports.' esports, '.$not.' probably not, '.$failed.' failed.');

        return self::SUCCESS;
    }
}
