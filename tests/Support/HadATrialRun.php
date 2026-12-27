<?php

namespace Tests\Support;

use App\Atlas\ImportErnAbstracts;
use App\Atlas\ImportPeople;
use App\Atlas\ImportWorks;
use App\Atlas\LiteratureAbstractsFile;
use App\Atlas\LiteraturePeopleFile;
use App\Atlas\LiteratureWorksFile;
use App\Conference\AbstractImportFile;
use App\Database\PublicationImportFile;
use App\Members\MemberImportException;
use App\Members\MemberImportFile;
use App\Members\MembershipKindsFile;
use App\Members\TrialRun;
use App\Models\Conference;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** For tests of what an import does. Whether it asks for its trial run is tested with real trial runs (R1-92, R1-93). */
trait HadATrialRun
{
    /** The short name for the import of conference abstracts. */
    private string $trialConference = 'ernc27';

    /** Notes a green trial run for the file that lies there now. Written directly, so that what a test hooks into the run sees the import only. */
    private function hadATrialRun(string $path): void
    {
        $file = Storage::disk('local')->path($path);
        if (! is_file($file) || is_link($file)) {
            return;
        }
        $events = DB::connection()->getEventDispatcher();
        DB::connection()->unsetEventDispatcher();
        try {
            $plan = $this->planOf($path);
            DB::table('system_values')->updateOrInsert(['key' => 'trial_run.'.$path], ['value' => TrialRun::note((string) hash_file('sha256', $file), $plan)]);
        } catch (MemberImportException) {
            // A file that cannot be read has no green trial run.
        } finally {
            DB::connection()->setEventDispatcher($events);
        }
    }

    /** @return array<int|string, mixed> what the trial run of this file would note now */
    private function planOf(string $path): array
    {
        $literature = [
            LiteraturePeopleFile::PATH => [LiteraturePeopleFile::class, ImportPeople::class],
            LiteratureWorksFile::PATH => [LiteratureWorksFile::class, ImportWorks::class],
            LiteratureAbstractsFile::PATH => [LiteratureAbstractsFile::class, ImportErnAbstracts::class],
        ];
        if (isset($literature[$path])) {
            [$reader, $import] = [$literature[$path][0], new $literature[$path][1]];

            return $import->decided($import->plan($reader::read()['rows']));
        }
        if ($path === MembershipKindsFile::PATH) {
            $rows = MembershipKindsFile::read()['rows'];

            return MembershipKindsFile::plan($rows, array_map(fn (array $values) => User::find($values['id']), $rows));
        }
        if ($path === AbstractImportFile::PATH) {
            $conference = Conference::query()->where('slug', $this->trialConference)->first();

            return $conference === null ? [] : AbstractImportFile::plan($conference, AbstractImportFile::read($conference));
        }

        return match ($path) {
            MemberImportFile::PATH => MemberImportFile::plan(MemberImportFile::read()['rows']),
            PublicationImportFile::PATH => PublicationImportFile::plan(PublicationImportFile::read()),
            default => [],
        };
    }
}
