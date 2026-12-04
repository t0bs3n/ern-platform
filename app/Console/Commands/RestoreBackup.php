<?php

namespace App\Console\Commands;

use App\Backup\SqlDumper;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;

/**
 * Puts a backup back into the database (R0-12). On live it refuses unless confirmed with --force.
 * It first saves the current state, so a wrong restore can be undone. Afterwards it runs the
 * clean-up jobs again, so a restore does not bring back data the platform had already deleted.
 */
#[Signature('ern:restore-backup {file=latest : The file name in storage/app/backups, or "latest"} {--force : Needed on the live site}')]
#[Description('Replace the database with a backup (refuses on live without --force)')]
class RestoreBackup extends Command
{
    use ConfirmableTrait;

    private const NAME = '/^db-\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$/';

    public function handle(): int
    {
        $disk = Storage::disk('backups');
        $file = (string) $this->argument('file');
        if ($file === 'latest') {
            $file = collect($disk->files())->filter(fn ($f) => preg_match(self::NAME, $f))->sort()->last() ?? '';
        }
        if (! preg_match(self::NAME, $file) || ! $disk->exists($file)) {
            $this->error('There is no such backup. Nothing was changed.');

            return self::FAILURE;
        }

        // The whole file is read once before anything changes: a cut-off backup would otherwise
        // load part of the database and open the site on it.
        $in = gzopen($disk->path($file), 'rb');
        try {
            app(SqlDumper::class)->verify($in);
        } catch (\Throwable) {
            $this->error('The backup '.$file.' is incomplete or damaged. Nothing was changed.');

            return self::FAILURE;
        } finally {
            if ($in !== false) {
                gzclose($in);
            }
        }

        if (! $this->confirmToProceed('This replaces the whole database of the LIVE site with '.$file.'.')) {
            $this->error('Not confirmed. Nothing was changed.');

            return self::FAILURE;
        }

        // The maintenance page first, so nothing is written between the safety copy and the restore.
        Artisan::call('down', ['--retry' => 60]);
        $this->info('Saving the current state first.');
        // Without the clean-up: it could delete the old backup that is about to be restored.
        try {
            Artisan::call('ern:backup-database', ['--no-prune' => true]);
        } catch (\Throwable $e) {
            Artisan::call('up');
            $this->error('The safety copy could not be saved ('.class_basename($e).'). Nothing was changed.');

            return self::FAILURE;
        }
        $safety = collect($disk->files())->filter(fn ($f) => preg_match(self::NAME, $f))->sort()->last();

        try {
            Artisan::call('db:wipe', ['--force' => true]);
            $in = gzopen($disk->path($file), 'rb');
            try {
                app(SqlDumper::class)->restore($in);
            } finally {
                gzclose($in);
            }
            Artisan::call('migrate', ['--force' => true]);
            Artisan::call('ern:delete-declined-applications');
            Artisan::call('ern:clear-expired-email-changes');
            Artisan::call('ern:delete-closed-reports');
            Artisan::call('auth:clear-resets');
        } catch (\Throwable $e) {
            // Never open the site on a half-filled database.
            $this->error('The restore failed ('.class_basename($e).'). The site stays on the maintenance page.');
            $this->error('To go back to the state before, restore '.$safety.'.');

            return self::FAILURE;
        }

        Artisan::call('up');
        $this->info('Restored '.$file.'. The state before the restore is saved as '.$safety.'.');

        return self::SUCCESS;
    }
}
