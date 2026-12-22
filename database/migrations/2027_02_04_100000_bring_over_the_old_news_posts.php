<?php

use Database\Seeders\NewsPosts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The full texts of the old website's news posts (R1-71). For servers that already loaded the content: a post that still holds
 * only its summary gets its text, and the posts that were never there are added. On a new server the news table is empty here,
 * and the content seeder loads everything. A post that an editor changed or deleted stays as it is.
 */
return new class extends Migration
{
    /** The ten posts that the content seeder loaded before R1-71, as summaries. */
    private const LOADED_BEFORE = [
        'get-involved-with-the-esports-research-network-ern-board',
        'best-selling-esports-textbook-releases-second-edition-esports-business-management-2nd-edition',
        'ideas-for-using-the-routledge-handbook-of-esports-in-your-academic-program-or-course-perspectives-from-three-universities',
        'worlds-largest-collegiate-esports-research-study-reveals-new-insights',
        'the-routledge-handbook-of-esports-is-available-now',
        'ernc24-conference-program',
        'ernc24-ticket-information',
        'ernc24-accommodation-information',
        'academic-esports-seminar-at-university-of-agder-paving-the-way-for-an-esports-research-cluster',
        'esports-research-network-endorses-esports-symposium-in-south-korea',
    ];

    public function up(): void
    {
        if (! DB::table('news')->whereIn('slug', self::LOADED_BEFORE)->exists()) {
            return;
        }

        // Oldest first, so that of two posts of one day the newer one has the higher number.
        foreach (array_reverse(NewsPosts::all()) as $post) {
            if (in_array($post['slug'], self::LOADED_BEFORE, true)) {
                // Compared here and not by the database, which takes "Example" and "example" for the same.
                $row = DB::table('news')->where('slug', $post['slug'])->first();
                if ($row !== null && $row->title === $post['title'] && $row->summary === $post['summary'] && $row->body === $post['summary']) {
                    DB::table('news')->where('id', $row->id)->update(['body' => $post['body'], 'updated_at' => now()]);
                }
            } elseif (DB::table('news')->where('slug', $post['slug'])->doesntExist()) {
                DB::table('news')->insert([
                    'title' => $post['title'], 'slug' => $post['slug'], 'category' => $post['category'], 'summary' => $post['summary'],
                    'body' => $post['body'], 'status' => 'published',
                    'published_at' => Carbon::parse($post['published_at'], 'UTC')->setTime(9, 0),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Nothing to undo: the texts are the right ones.
    }
};
