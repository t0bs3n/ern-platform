<?php

namespace App\Database;

use App\Models\Publication;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A member's saved library (R2-10). Personal data: every method works on one member's own rows,
 * nothing is logged, and only the member sees it.
 */
final class SavedLibrary
{
    public const LIMIT = 500;

    /** The most publications a visitor's browser keeps (R2-11). */
    public const BROWSER_LIMIT = 200;

    /** @return 'added'|'already'|'full' */
    public function add(User $user, Publication $publication): string
    {
        return DB::transaction(function () use ($user, $publication) {
            // One member's saves run one after the other, so the limit cannot be passed by racing.
            User::whereKey($user->id)->lockForUpdate()->first();
            $rows = DB::table('saved_publications')->where('user_id', $user->id);

            if ((clone $rows)->where('publication_id', $publication->id)->exists()) {
                return 'already';
            }
            // Only entries the member can see count: hidden or merged ones cannot be removed from the page.
            $visible = (clone $rows)->join('publications', 'publications.id', '=', 'saved_publications.publication_id')
                ->where('publications.status', Publication::PUBLISHED)->count();
            if ($visible >= self::LIMIT) {
                return 'full';
            }
            DB::table('saved_publications')->insertOrIgnore(['user_id' => $user->id, 'publication_id' => $publication->id, 'created_at' => now()]);
            unset($this->counts[$user->id], $this->savedIds[$user->id]);

            return 'added';
        });
    }

    /**
     * Moves the publications a visitor kept in the browser into a member's library (R2-11).
     * One transaction, the same lock and limit as add(). A second run changes nothing.
     *
     * @param  Collection<int, Publication>  $publications  published entries, one each
     * @return array{added: int, already: int, full: int, refused: array<int, int>} refused: ids the full library could not take
     */
    public function addMany(User $user, Collection $publications): array
    {
        return DB::transaction(function () use ($user, $publications) {
            User::whereKey($user->id)->lockForUpdate()->first();
            $rows = DB::table('saved_publications')->where('user_id', $user->id);
            $ids = $publications->pluck('id')->unique()->values();

            $have = (clone $rows)->whereIn('publication_id', $ids)->pluck('publication_id')->all();
            $new = $ids->reject(fn ($id) => in_array($id, $have, true))->values();
            $visible = (clone $rows)->join('publications', 'publications.id', '=', 'saved_publications.publication_id')
                ->where('publications.status', Publication::PUBLISHED)->count();
            $room = max(0, self::LIMIT - $visible);
            $take = $new->take($room);
            $refused = $new->slice($room)->values();

            $now = now();
            foreach ($take as $id) {
                DB::table('saved_publications')->insertOrIgnore(['user_id' => $user->id, 'publication_id' => $id, 'created_at' => $now]);
            }
            unset($this->counts[$user->id], $this->savedIds[$user->id]);

            return ['added' => $take->count(), 'already' => count($have), 'full' => $refused->count(), 'refused' => $refused->all()];
        });
    }

    public function remove(User $user, Publication $publication): void
    {
        DB::table('saved_publications')->where('user_id', $user->id)->where('publication_id', $publication->id)->delete();
        unset($this->counts[$user->id], $this->savedIds[$user->id]);
    }

    /** @var array<int, int> */
    private array $counts = [];

    /** Published entries only, as shown in the library and the header. Counted once per request. */
    public function count(User $user): int
    {
        return $this->counts[$user->id] ??= DB::table('saved_publications')
            ->join('publications', 'publications.id', '=', 'saved_publications.publication_id')
            ->where('saved_publications.user_id', $user->id)
            ->where('publications.status', Publication::PUBLISHED)
            ->count();
    }

    /** @var array<int, array<int, true>> */
    private array $savedIds = [];

    /** Whether the member saved this publication. All of one member's ids load once per request. */
    public function has(User $user, int $publicationId): bool
    {
        $this->savedIds[$user->id] ??= array_fill_keys(
            DB::table('saved_publications')->where('user_id', $user->id)->pluck('publication_id')->all(), true);

        return isset($this->savedIds[$user->id][$publicationId]);
    }

    /**
     * Which of these publications the member has saved.
     *
     * @param  iterable<int>  $ids
     * @return array<int, true>
     */
    public function savedAmong(User $user, iterable $ids): array
    {
        $ids = collect($ids)->all();

        return $ids === [] ? [] : array_fill_keys(
            DB::table('saved_publications')->where('user_id', $user->id)->whereIn('publication_id', $ids)->pluck('publication_id')->all(),
            true
        );
    }

    /** For merging duplicates (R2-20): every member who saved $from now has $kept saved instead. */
    public function moveTo(Publication $from, Publication $kept): void
    {
        DB::transaction(function () use ($from, $kept) {
            DB::table('saved_publications')->insertOrIgnoreUsing(
                ['user_id', 'publication_id', 'created_at'],
                DB::table('saved_publications')->where('publication_id', $from->id)->select('user_id', DB::raw((int) $kept->id), 'created_at')
            );
            DB::table('saved_publications')->where('publication_id', $from->id)->delete();
        });
    }
}
