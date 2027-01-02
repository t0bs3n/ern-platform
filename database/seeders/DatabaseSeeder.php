<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Fills a local or test database with invented content: `php artisan migrate:fresh --seed`.
 * Runs only locally and in tests: never in production or on staging.
 */
class DatabaseSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $this->call([
            TestUserSeeder::class,
            MemberSeeder::class,
            ContentSeeder::class,
            EventSeeder::class,
            ApplicationSeeder::class,
            NoticeSeeder::class,
            PublicationSeeder::class,
            PublicationCandidateSeeder::class,
            ReadingListSeeder::class,
            TeachingSeeder::class,
            LectureSeriesSeeder::class,
            ConferenceSeeder::class,
            AtlasWorkSeeder::class,
            ResearcherSeeder::class,
            ConferenceSponsorSeeder::class,
            SubmissionSeeder::class,
            PressSourceSeeder::class,
        ]);
    }
}
