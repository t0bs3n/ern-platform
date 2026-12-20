<?php

namespace App\Console\Commands;

use App\Models\PressSource;
use App\Press\CollectResult;
use App\Press\PressCollector;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

/**
 * Every day: reads the feed of each active press source and keeps its new headlines for the editor's check (R6-03).
 * Each source is collected on its own: one failing source never stops the others. The run stops after 2 minutes (sources
 * not reached wait for the next day). The output holds source ids, counts and fixed words only. The command always ends well,
 * as `ern:find-new-articles` does, so one feed does not make the whole scheduler look broken; a problem shows in the sources list.
 */
#[Signature('ern:fetch-press')]
#[Description('Read the feeds of the active press sources and keep their new headlines for the editors to check')]
class FetchPress extends Command
{
    public const RUN_MINUTES = 2;

    public function handle(PressCollector $collector): int
    {
        $deadline = CarbonImmutable::now()->addMinutes(self::RUN_MINUTES);

        foreach (PressSource::query()->where('status', PressSource::ACTIVE)->orderBy('id')->pluck('id') as $id) {
            if (CarbonImmutable::now() >= $deadline) {
                $this->line('Source '.$id.': not reached in this run.');

                continue;
            }
            try {
                $result = $collector->collect((int) $id);
            } catch (Throwable) {
                $result = CollectResult::problem('failed');
            }
            $this->line($this->describe($id, $result));
        }

        return self::SUCCESS;
    }

    private function describe(int $id, CollectResult $result): string
    {
        return match ($result->state) {
            CollectResult::COLLECTED => 'Source '.$id.': '.$result->new.' new, '.$result->known.' known, '.$result->skipped.' skipped.',
            CollectResult::PROBLEM => 'Source '.$id.': '.$result->problem,
            CollectResult::BUSY => 'Source '.$id.': busy.',
            default => 'Source '.$id.': not collected.',
        };
    }
}
