<?php

namespace Tests\Feature;

use Database\Seeders\ContentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Page texts link to real pages, not to the mockup's "#name" addresses. */
class PageLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_page_texts_have_no_mockup_links(): void
    {
        $this->seed(ContentSeeder::class);

        foreach (DB::table('pages')->pluck('body', 'slug') as $slug => $body) {
            $this->assertDoesNotMatchRegularExpression('/\]\(#[a-z]/', $body, $slug);
        }
        $this->get('/conferences/ernc27/call')->assertSee('href="/code-of-conduct"', false);
    }

    public function test_the_migration_repairs_pages_loaded_before(): void
    {
        $this->seed(ContentSeeder::class);
        DB::table('pages')->where('slug', 'code-of-conduct')->update(['body' => 'Use [this anonymous form](#concern).']);
        DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->update(['body' => 'Follow the [ERN Code of Conduct](#conduct).']);

        $migration = require database_path('migrations/2026_12_04_100000_fix_mockup_links_in_pages.php');
        $migration->up();

        $this->assertSame('Use [this anonymous form](/report-a-concern).', DB::table('pages')->where('slug', 'code-of-conduct')->value('body'));
        $this->assertSame('Follow the [ERN Code of Conduct](/code-of-conduct).', DB::table('pages')->where('slug', 'ernc27-call-for-abstracts')->value('body'));
    }
}
