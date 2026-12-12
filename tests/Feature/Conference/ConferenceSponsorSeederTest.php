<?php

namespace Tests\Feature\Conference;

use App\Models\Conference;
use App\Models\ConferenceSponsor;
use Database\Seeders\ConferenceSponsorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** R4-18: the invented sponsors of the seeder. */
class ConferenceSponsorSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_sponsors_are_invented_and_have_no_files(): void
    {
        Storage::fake('local');
        Conference::factory()->upcoming()->create(['slug' => 'ernc27', 'name' => 'ERNC27']);

        $this->seed(ConferenceSponsorSeeder::class);
        $this->seed(ConferenceSponsorSeeder::class);

        $sponsors = ConferenceSponsor::orderBy('id')->get();
        $this->assertCount(4, $sponsors);
        foreach ($sponsors as $sponsor) {
            $this->assertStringEndsWith(' (example)', $sponsor->name);
            $this->assertStringStartsWith('https://example.org/', $sponsor->link);
            $this->assertNull($sponsor->logo_path);
            $this->assertTrue($sponsor->shown === false || $sponsor->agreed_on !== null, 'A shown sponsor has its agreement date.');
        }
        $this->assertSame(['host', 'main', 'sponsor', 'sponsor'], $sponsors->pluck('level')->all());
        $this->assertSame(1, $sponsors->where('shown', false)->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_without_ernc27_nothing_is_made(): void
    {
        $this->seed(ConferenceSponsorSeeder::class);

        $this->assertSame(0, ConferenceSponsor::count());
    }
}
