<?php

namespace Tests\Support;

use App\Atlas\AtlasFiles;
use App\Atlas\BuildStatus;
use App\Models\Publication;
use App\Models\Researcher;
use Illuminate\Support\Facades\Artisan;

/** Makes the files of the atlas in a test and reads them (R9-15). */
trait MakesAtlas
{
    /** @return array{int, string} */
    private function build(bool $quick = false): array
    {
        $code = Artisan::call('ern:build-atlas', $quick ? ['--if-stale' => true] : []);

        return [$code, Artisan::output()];
    }

    /**
     * A run in the daytime, without the clean-up of the night that reads the same tables.
     *
     * @return array{int, string}
     */
    private function buildInTheDay(): array
    {
        BuildStatus::stale();
        $this->travel(BuildStatus::WAIT_MINUTES)->minutes();

        return $this->build(quick: true);
    }

    /** Builds, and says which build is open now. */
    private function built(): string
    {
        [$code, $output] = $this->build();
        $this->assertSame(0, $code, $output);
        $this->assertNotNull(BuildStatus::current(), $output);

        return BuildStatus::current();
    }

    /** @return array<mixed> */
    private function file(string $name): array
    {
        return json_decode((string) file_get_contents(AtlasFiles::path((string) BuildStatus::current(), $name.'.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** All that is stored now, open or not. */
    private function everyByte(): string
    {
        $all = '';
        foreach (AtlasFiles::folders() as $folder) {
            foreach (AtlasFiles::NAMES as $name) {
                $all .= @file_get_contents(AtlasFiles::path($folder, $name)).@file_get_contents('compress.zlib://'.AtlasFiles::path($folder, $name.'.gz'));
            }
        }

        return $all;
    }

    /** @param  array<string, mixed>  $fields */
    private function publication(array $fields = [], array $guarded = []): Publication
    {
        $work = Publication::factory()->create($fields);
        $work->forceFill($guarded)->save();

        return $work;
    }

    private function person(string $name, int $works = 4): Researcher
    {
        return Researcher::factory()->withWorks($works)->create(['name' => $name, 'family_name' => last(explode(' ', $name))]);
    }
}
