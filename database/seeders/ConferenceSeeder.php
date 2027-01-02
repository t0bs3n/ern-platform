<?php

namespace Database\Seeders;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\Publication;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Database\Seeders\Concerns\LocalOnly;
use Illuminate\Database\Seeder;

/**
 * Invented abstracts for local copies and tests (R4-03): 24 for ERNC26 and 12 for ERNC27. Everything is written
 * by hand from the fixed lists of InventedAbstracts, never with Faker, so the result is the same on every run and can be
 * checked. No title, name or text comes from a real Book of Abstracts, and every institution ends in "(example)".
 * The real ERNC26 book reaches the live site only through the import (R4-08, SEC-04), never staging.
 *
 * Two ERNC26 rows carry exactly the two withheld titles of docs/DECISIONS.md section 3, so the guard can be
 * seen working: they are published and have no recording, transcript, "in preparation" or agreement. No row
 * has any recording field: an example video id could be a real video. Called by DatabaseSeeder only, never
 * by ContentSeeder. Seeding twice adds nothing: a `ref` that exists is skipped.
 */
class ConferenceSeeder extends Seeder
{
    use LocalOnly;

    public function run(): void
    {
        $this->ensureLocal();

        $this->seed('ernc26', 'EX26', 24, true);
        $this->seed('ernc27', 'EX27', 12, false);
        $this->claims();
    }

    /**
     * Two invented author claims (R4-35), only when the invented members of MemberSeeder are there: one confirmed (the
     * link shows on the abstract page and the researcher page) and one that waits for the conference team. Both
     * members and both abstracts are invented. A claim that exists is skipped.
     */
    private function claims(): void
    {
        $rows = [['Rafael', 'Monteiro', 'EX26-02', ConferenceAbstractClaim::CONFIRMED], ['Ji-ho', 'Baek', 'EX26-06', ConferenceAbstractClaim::OPEN]];
        foreach ($rows as [$first, $last, $ref, $status]) {
            $member = User::where('first_name', $first)->where('last_name', $last)->first();
            $abstract = ConferenceAbstract::where('ref', $ref)->first();
            if ($member === null || $abstract === null || ! is_array($abstract->authors) || $abstract->authors === []) {
                continue;
            }
            if (ConferenceAbstractClaim::where('user_id', $member->id)->where('conference_abstract_id', $abstract->id)->exists()) {
                continue;
            }
            $confirmed = $status === ConferenceAbstractClaim::CONFIRMED;
            (new ConferenceAbstractClaim)->forceFill([
                'conference_abstract_id' => $abstract->id,
                'user_id' => $member->id,
                'author_position' => 0,
                'author_name' => (string) $abstract->authors[0],
                'note' => $confirmed ? null : 'An invented note: I presented this talk with my team.',
                'status' => $status,
                'confirmed_position' => $confirmed ? 0 : null,
                'decided_at' => $confirmed ? now() : null,
            ])->save();
        }
    }

    private function seed(string $slug, string $prefix, int $count, bool $withBook): void
    {
        $conference = Conference::where('slug', $slug)->first();
        if ($conference === null) {
            return;
        }

        $dois = Publication::published()->whereNotNull('doi')->orderBy('id')->get(['title', 'year', 'doi'])->all();
        $subjects = $withBook ? 0 : 22;

        for ($i = 0; $i < $count; $i++) {
            $ref = sprintf('%s-%02d', $prefix, $i + 1);
            if (ConferenceAbstract::where('conference_id', $conference->id)->where('ref', $ref)->exists()) {
                continue;
            }

            // The two withheld talks of ERNC26, at fixed places in the book.
            $withheld = $withBook ? [3 => 0, 10 => 1][$i] ?? null : null;
            $title = $withheld !== null ? WithheldTalks::TITLES[$withheld] : InventedAbstracts::title($subjects++);
            $offset = $withBook ? 0 : 30;
            $authors = InventedAbstracts::authors($i + $offset);

            $abstract = new ConferenceAbstract([
                'ref' => $ref,
                'position' => $i + 1,
                'title' => $title,
                'byline' => InventedAbstracts::byline($authors, InventedAbstracts::institution($i * 5 + $offset)),
                'authors' => $authors,
                'sections' => InventedAbstracts::sections($i + $offset, $withBook && $i === 5, $withBook && $i === 9),
                'keywords' => InventedAbstracts::keywords($i + $offset),
                'references' => InventedAbstracts::references($i + $offset, $dois),
                'format' => $this->format($i, $withBook),
                'book_page' => $withBook ? 7 + $i * 2 : null,
            ]);
            $abstract->forceFill(['status' => $this->status($i, $withBook)]);
            $abstract->conference()->associate($conference);
            $abstract->save();
        }
    }

    private function format(int $i, bool $withBook): string
    {
        if ($withBook) {
            return match (true) {
                in_array($i, [4, 12, 18], true) => 'online',
                $i === 7 => 'panel',
                default => 'talk',
            };
        }

        return match ($i) {
            5 => 'online',
            9 => 'poster',
            default => 'talk',
        };
    }

    private function status(int $i, bool $withBook): string
    {
        if ($withBook) {
            return match ($i) {
                22 => ConferenceAbstract::DRAFT,
                23 => ConferenceAbstract::HIDDEN,
                default => ConferenceAbstract::PUBLISHED,
            };
        }

        return $i >= 8 ? ConferenceAbstract::DRAFT : ConferenceAbstract::PUBLISHED;
    }
}
