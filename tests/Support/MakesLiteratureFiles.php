<?php

namespace Tests\Support;

use App\Atlas\LiteratureAbstractsFile;
use App\Atlas\LiteratureLinksFile;
use App\Atlas\LiteraturePeopleFile;
use App\Atlas\LiteratureWorksFile;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Invented files for the import of the literature database (R9-09). */
trait MakesLiteratureFiles
{
    use HadATrialRun;

    /**
     * @param  array<string, string>  $change
     * @return array<string, string>
     */
    private function person(array $change = []): array
    {
        return $change + ['person' => 'p1001', 'name' => 'Alex Example', 'family_name' => 'Example', 'institution' => 'University of Example (example)', 'orcid' => '', 'objected' => ''];
    }

    /**
     * @param  array<string, string>  $change
     * @return array<string, string>
     */
    private function work(array $change = []): array
    {
        return $change + [
            'literature_id' => 'w00001', 'title' => 'An invented study of tired players', 'authors' => 'Example, A., & Sample, S. B.', 'year' => '2025',
            'type' => 'article', 'venue' => 'Journal of Invented Studies (example), 3(1)', 'doi' => '', 'url' => '', 'language' => 'en', 'open_access' => 'yes',
            'keywords' => 'sleep; fatigue', 'topics' => 'health-and-exercise; is-it-a-sport', 'themes' => 'physical-activity; sportification',
            'method' => 'survey', 'countries' => 'DE; SE', 'people' => '', 'citations' => '12', 'citations_on' => '2026-12-20', 'review' => 'open',
        ];
    }

    /**
     * @param  array<string, string>  $change
     * @return array<string, string>
     */
    private function abstractRow(array $change = []): array
    {
        return $change + ['literature_id' => 'a00001', 'conference' => 'ernc91', 'title' => 'An invented talk about coaches', 'topics' => 'teams-and-coaching',
            'themes' => 'coaching', 'method' => 'qualitative', 'countries' => 'DE', 'people' => ''];
    }

    /** @param  list<array<string, string>>  $rows */
    private function csv(array $rows, ?array $header = null): string
    {
        $header ??= array_keys($rows[0]);
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, $header, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, array_map(fn (string $column) => $row[$column] ?? '', $header), ',', '"', '');
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * Places the file, runs the import and gives the exit code and the output.
     *
     * @param  list<array<string, string>>  $rows
     * @return array{int, string}
     */
    private function import(string $part, array $rows, bool $dry = false): array
    {
        $columns = $this->reader($part)::COLUMNS;
        Storage::disk('local')->put($this->path($part), $this->csv($rows, $columns));

        return $this->start($part, $dry);
    }

    /** @return array{int, string} */
    private function start(string $part, bool $dry = false): array
    {
        if (! $dry) {
            $this->hadATrialRun($this->path($part));
        }
        $code = Artisan::call('ern:import-literature', ['part' => $part, '--dry-run' => $dry]);

        return [$code, Artisan::output()];
    }

    /** @param  list<array<string, string>>  $rows */
    private function imported(string $part, array $rows): string
    {
        [$code, $output] = $this->import($part, $rows);
        $this->assertSame(0, $code, $output);

        return $output;
    }

    private function path(string $part): string
    {
        return $this->reader($part)::PATH;
    }

    /** @return class-string */
    private function reader(string $part): string
    {
        return match ($part) {
            'people' => LiteraturePeopleFile::class,
            'works' => LiteratureWorksFile::class,
            'abstracts' => LiteratureAbstractsFile::class,
            'links' => LiteratureLinksFile::class,
        };
    }

    /** @return array<string, list<mixed>> every row the import could touch */
    private function everything(): array
    {
        $tables = ['publications', 'conference_abstracts', 'researchers', 'work_researchers', 'work_topics', 'work_themes', 'work_countries', 'work_links', 'database_log'];

        return array_map(fn (string $table) => DB::table($table)->get()->map(fn ($row) => json_encode($row))->sort()->values()->all(), array_combine($tables, $tables));
    }

    private function p(string $key): Researcher
    {
        return Researcher::query()->where('literature_key', $key)->sole();
    }

    private function w(string $id): Publication
    {
        return Publication::query()->where('literature_id', $id)->sole();
    }

    private function logged(): ?string
    {
        return DatabaseLog::query()->where('action', DatabaseLog::LITERATURE_IMPORTED)->latest('id')->value('detail');
    }
}
