<?php

namespace App\Console\Commands;

use App\Backup\UnfinishedRestore;
use App\ExampleData\ExampleData as Groups;
use App\Models\SystemValue;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fills the staging site with invented content for the testers and takes it away again (R1-96, docs/DEPLOY.md "Example data").
 * Never on live: the workflow and the script know staging only, and the command looks at the environment, at the address of the
 * site and for imported members itself. The output can be read by anybody: fixed words and counts.
 */
#[Signature('ern:example-data {step : trial, load or remove}')]
#[Description('Load or remove the invented example data, on staging only')]
class ExampleData extends Command
{
    public function handle(Groups $data): int
    {
        $step = $this->argument('step');
        if (! in_array($step, ['trial', 'load', 'remove'], true)) {
            $this->error('This step does not exist. Use trial, load or remove.');

            return self::FAILURE;
        }
        // Before anything is opened or asked: is this the staging site?
        if (! $this->isStaging()) {
            return self::FAILURE;
        }
        if ($step === 'trial') {
            return $this->guarded(fn () => $this->trial($data));
        }

        // The lock of the restore, of an upload and of the imports.
        $lock = @fopen((string) config('ern.restore_lock'), 'c');
        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error($lock === false
                ? 'The lock file of the restore could not be opened. Nothing was changed.'
                : 'A restore, an upload or an import is still running on the server. Wait ten minutes, then start again. Nothing was changed.');

            return self::FAILURE;
        }
        try {
            return $this->guarded(fn () => DB::transaction(fn () => $step === 'load' ? $this->load($data) : $this->remove($data)));
        } finally {
            fclose($lock);
        }
    }

    private function isStaging(): bool
    {
        $problem = match (true) {
            ! app()->environment('staging') || config('app.env') !== 'staging' => 'The example data is for the staging site only.',
            strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST)) !== CheckLaunch::STAGING_HOST => 'The address of this site is not the address of the staging site.',
            default => null,
        };
        if ($problem !== null) {
            $this->error($problem.' Nothing was changed.');
        }

        return $problem === null;
    }

    /** Asked under the lock, so that a restore that starts at the same moment is seen. */
    private function refusal(): ?string
    {
        if (app(UnfinishedRestore::class)->exists()) {
            return 'A restore has not finished. Finish it first, see docs/DEPLOY.md.';
        }
        if (SystemValue::query()->whereKey(SystemValue::MEMBERS_IMPORTED_AT)->exists() || User::query()->whereNotNull('imported_at')->exists()) {
            return 'Real members were imported into this database.';
        }

        return null;
    }

    /** A database error would print the values of the query, so only the class name is shown. */
    private function guarded(callable $run): int
    {
        try {
            $refusal = $this->refusal();
            if ($refusal !== null) {
                $this->error($refusal.' Nothing was changed.');

                return self::FAILURE;
            }
            $run();
        } catch (Throwable $e) {
            $this->error('The run broke off ('.class_basename($e).'). Nothing was changed.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function trial(Groups $data): void
    {
        $this->line('Trial run: nothing was written.');
        foreach (Groups::GROUPS as $group => $name) {
            $state = $data->state($group);
            if ($state !== Groups::THERE) {
                $this->line($name.': '.($state === Groups::FREE ? 'would be loaded ('.$data->size($group).').' : 'would not be loaded. Something with the same name or address is there already.'));

                continue;
            }
            ['go' => $go, 'stay' => $stay] = $data->removable($group);
            $this->line($name.': loaded already. "remove" would delete '.$go->count().' and leave '.$stay.'.');
        }
    }

    private function load(Groups $data): void
    {
        foreach (Groups::GROUPS as $group => $name) {
            $state = $data->state($group);
            if ($state === Groups::FREE) {
                $data->load($group);
            }
            $this->line($name.': '.match ($state) {
                Groups::FREE => 'loaded ('.$data->size($group).').',
                Groups::THERE => 'was loaded before, left as it is.',
                Groups::TAKEN => 'not loaded. Something with the same name or address is there already.',
            });
        }
    }

    private function remove(Groups $data): void
    {
        foreach (array_reverse(Groups::GROUPS) as $group => $name) {
            if ($data->state($group) !== Groups::THERE) {
                $this->line($name.': was not loaded by the button, nothing removed.');

                continue;
            }
            ['gone' => $gone, 'stay' => $stay] = $data->remove($group);
            $this->line($name.': removed '.$gone.($stay > 0 ? ', left '.$stay.' (changed, deleted before, or in use by a tester).' : '.'));
        }
    }
}
