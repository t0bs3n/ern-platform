<?php

use App\Database\Sources\AbstractText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Abstracts loaded before R1-95 can begin with the heading "Abstract" or show codes such as "&amp;", and a loaded abstract is
 * never loaded again. Only texts from Crossref or OpenAlex: what the team wrote or the old database held stays as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('publications')->select(['id', 'abstract'])->whereIn('abstract_source', ['crossref', 'openalex'])
            ->where(fn ($query) => $query->where('abstract', 'like', 'abstract%')->orWhere('abstract', 'like', '%&%;%'))
            ->chunkById(200, function (Collection $rows) {
                foreach ($rows as $row) {
                    $tidy = AbstractText::tidyStored((string) $row->abstract);
                    if ($tidy !== $row->abstract) {
                        // updated_at stays: this is no edit by a person.
                        DB::table('publications')->where('id', $row->id)->update(['abstract' => $tidy]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Nothing to take back: the heading and the codes carried no information.
    }
};
