<?php

namespace App\Database;

use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\Researcher;
use App\Models\TeachingUnit;
use App\Models\User;
use App\Teaching\WithheldTalks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Merges one duplicate entry into the entry that is kept (R2-20). All rules live here; the
 * controller only passes ids. One transaction, nothing is deleted except a member's second save
 * of the same publication and the second row of a reading list. There is no undo: which rows came
 * from which entry is not recorded.
 *
 * Personal data: saved rows stay personal data and move with their owner. Nothing here logs or
 * shows a member's id, name or count per member.
 */
final class PublicationMerger
{
    /** The fields of the kept entry that are filled from the other entry when empty, with their labels. */
    public const FILLED = [
        'doi' => 'DOI', 'topics' => 'Topics', 'themes' => 'Themes', 'method' => 'Method', 'countries' => 'Countries of the authors', 'people' => 'People in the atlas',
        'summary' => 'Summary', 'keywords' => 'Keywords', 'abstract' => 'Abstract', 'url' => 'Publisher link',
        'citations' => 'Number of citations', 'review' => 'Review', 'literature_id' => 'Connection to the literature database',
    ];

    public const DONE_MESSAGE = 'Merged. The address of the other entry now leads to the kept entry.';

    public const ALREADY_MERGED = 'Nothing changed: this entry was merged already.';

    /** The reason a merge is not allowed, or null. Both entries must be published and different. */
    public function refusal(?Publication $duplicate, ?Publication $kept): ?string
    {
        if ($duplicate === null || $kept === null) {
            return 'Not merged: an entry was not found.';
        }
        if ($duplicate->id === $kept->id) {
            return 'Not merged: an entry cannot be merged with itself.';
        }
        if ($kept->status === Publication::HIDDEN) {
            return 'Not merged: the entry to keep is hidden. Show it again under Entries first.';
        }
        if ($kept->status === Publication::MERGED) {
            return 'Not merged: the entry to keep was merged into another entry.';
        }
        if ($duplicate->status === Publication::HIDDEN) {
            return 'Not merged: the other entry is hidden. Show it again under Entries first.';
        }
        if ($duplicate->status === Publication::MERGED) {
            return self::ALREADY_MERGED;
        }

        return null;
    }

    /**
     * What a merge would move, as counts only.
     *
     * @return array{saved: int, savedBoth: int, lists: int, reports: int, units: int, found: int, filled: list<string>}
     */
    public function preview(Publication $duplicate, Publication $kept): array
    {
        $savedDup = DB::table('saved_publications')->where('publication_id', $duplicate->id)->pluck('user_id')->all();
        $savedKept = array_flip(DB::table('saved_publications')->where('publication_id', $kept->id)->pluck('user_id')->all());

        return [
            'saved' => count($savedDup),
            'savedBoth' => count(array_filter($savedDup, fn ($id) => isset($savedKept[$id]))),
            'lists' => DB::table('reading_list_publication')->where('publication_id', $duplicate->id)->count(),
            'reports' => DB::table('publication_reports')->where('publication_id', $duplicate->id)->count(),
            'units' => count($this->unitIds($duplicate->id)),
            'found' => PublicationCandidate::where('publication_id', $duplicate->id)->where('status', PublicationCandidate::DUPLICATE)->count(),
            'filled' => array_values(array_intersect_key(self::FILLED, $this->filledFields($duplicate, $kept) + $this->filledRows($duplicate, $kept) + array_filter(['people' => $this->filledPeople($duplicate, $kept)]))),
        ];
    }

    /** @return int how many members have this publication saved */
    public function savedBy(Publication $publication): int
    {
        return DB::table('saved_publications')->where('publication_id', $publication->id)->count();
    }

    public function inLists(Publication $publication): int
    {
        return DB::table('reading_list_publication')->where('publication_id', $publication->id)->count();
    }

    /** @return string|null null when merged, otherwise the text to show (a refusal or "nothing changed") */
    public function merge(int $duplicateId, int $keptId, User $actor): ?string
    {
        try {
            return DB::transaction(fn () => $this->run($duplicateId, $keptId, $actor), 3);
        } catch (UniqueConstraintViolationException $e) {
            // Only the class: the message holds the entries' titles.
            Log::warning('A merge of two entries was refused by the database: '.$e::class);

            return 'Not merged: the database refused the change. Nothing was changed.';
        }
    }

    private function run(int $duplicateId, int $keptId, User $actor): ?string
    {
        // 1. Lock both entries, lower id first, so two merges never wait for each other in a circle.
        $locked = Publication::query()->whereIn('id', [$duplicateId, $keptId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $duplicate = $locked->get($duplicateId);
        $kept = $locked->get($keptId);
        $refusal = $this->refusal($duplicate, $kept);
        if ($refusal !== null) {
            return $refusal;
        }

        // 2. Lock the teaching units that hold the duplicate, lower id first.
        $units = TeachingUnit::query()->whereIn('id', $this->unitIds($duplicateId))->orderBy('id')->lockForUpdate()->get();

        // 3. Saved library and reading lists.
        MoveRows::move('saved_publications', 'user_id', $duplicateId, $keptId);
        MoveRows::move('reading_list_publication', 'reading_list_id', $duplicateId, $keptId);

        // 4. Problem reports, open and done.
        DB::table('publication_reports')->where('publication_id', $duplicateId)->update(['publication_id' => $keptId]);

        // 5. Found articles that were marked "already in the database" follow. Published ones stay on purpose:
        //    the queue's undo then says "merged into another entry" and never hides the kept entry.
        PublicationCandidate::query()->where('publication_id', $duplicateId)->where('status', PublicationCandidate::DUPLICATE)
            ->update(['publication_id' => $keptId]);

        // 6. Older merges into the duplicate now lead straight to the kept entry (one hop).
        Publication::query()->where('merged_into_id', $duplicateId)->update(['merged_into_id' => $keptId]);

        // 7 and 8. Teaching readings and drafts.
        foreach ($units as $unit) {
            $this->moveReadings($unit, $duplicateId, $keptId);
            $this->moveDraft($unit, $duplicateId, $keptId);
        }

        // 9 and 10. Fields of the kept entry, then the duplicate becomes "merged". The duplicate gives up
        // its DOI and its id in the literature database first, because both are unique. Topics, themes and countries are copied (R9-05), and the people (R9-08).
        $fill = $this->filledFields($duplicate, $kept);
        $rows = $this->filledRows($duplicate, $kept);
        $duplicate->forceFill(array_fill_keys(array_keys(array_intersect_key($fill, ['doi' => true, 'literature_id' => true])), null) + ['status' => Publication::MERGED, 'merged_into_id' => $keptId, 'checked_at' => now(), 'review_before' => null])->save();
        $people = $this->filledPeople($duplicate, $kept, lock: true); // Before the mark is set on the kept entry.
        // Undoing a decision of the review list would hide an entry that has just taken over saves and lists (R9-12).
        $kept->forceFill($fill + ['checked_at' => now(), 'review_before' => null])->save();
        $kept->setAtlasRows($rows);
        if ($people !== []) {
            $kept->setPeople($people);
        }

        // 11. One line, ids only.
        DatabaseLog::write(DatabaseLog::MERGED, $actor->id, $duplicateId, null, 'into entry '.$keptId);

        return null;
    }

    /**
     * The empty fields of the kept entry that the duplicate can fill. Kept values always survive.
     *
     * @return array<string, mixed>
     */
    private function filledFields(Publication $duplicate, Publication $kept): array
    {
        $fill = [];
        // The earlier topic follows too, without a word in the preview: an old saved search still finds the work.
        foreach (['doi', 'topic', 'method', 'summary', 'keywords', 'literature_id'] as $field) {
            if (blank($kept->{$field}) && filled($duplicate->{$field})) {
                $fill[$field] = $duplicate->{$field};
            }
        }
        // The abstract comes with its source and date. One that the team emptied on purpose stays empty (R2-27).
        if (blank($kept->abstract) && $kept->abstract_source !== 'editor' && filled($duplicate->abstract)) {
            $fill += ['abstract' => $duplicate->abstract, 'abstract_source' => $duplicate->abstract_source, 'abstract_loaded_at' => $duplicate->abstract_loaded_at];
        }
        // The link is only filled when the kept entry has no DOI (a DOI is the better link).
        if (blank($kept->url) && filled($duplicate->url) && blank($kept->doi) && ! array_key_exists('doi', $fill)) {
            $fill['url'] = $duplicate->url;
        }
        // The number of citations comes with its day. 0 is a number.
        if ($kept->citations === null && $duplicate->citations !== null) {
            $fill += ['citations' => $duplicate->citations, 'citations_on' => $duplicate->citations_on];
        }
        // A list of people that the team has set comes with its mark, also when it is empty (R9-09).
        if ($duplicate->people_by_hand && ! $kept->people_by_hand && ! $kept->researchers()->exists()) {
            $fill['people_by_hand'] = true;
        }
        // A person has said that this work belongs here, and it is the same work.
        if ($kept->review !== Publication::REVIEWED && $duplicate->review === Publication::REVIEWED) {
            $fill += ['review' => Publication::REVIEWED, 'reviewed_by' => $duplicate->reviewed_by, 'reviewed_at' => $duplicate->reviewed_at];
        }

        return $fill;
    }

    /**
     * Topics, themes and countries: each kind is taken over whole when the kept entry has none, and never mixed.
     *
     * @return array{topics?: list<string>, themes?: list<string>, countries?: string}
     */
    private function filledRows(Publication $duplicate, Publication $kept): array
    {
        return array_filter([
            'topics' => $kept->topicKeys() === [] ? $duplicate->topicKeys() : [],
            'themes' => $kept->themeKeys() === [] ? $duplicate->themeKeys() : [],
            'countries' => $kept->countryCodes() === [] ? implode(',', $duplicate->countryCodes()) : '',
        ]);
    }

    /**
     * The people of the duplicate in their order when the kept entry has none, never mixed. Without anybody who objected.
     *
     * @return list<int>
     */
    private function filledPeople(Publication $duplicate, Publication $kept, bool $lock = false): array
    {
        if ($kept->people_by_hand || $kept->researchers()->exists()) {
            return [];
        }

        // The merge reads under a lock: a person who objected a moment ago must not be offered to setPeople(), which refuses them.
        return $duplicate->researchers()->where('researchers.state', '<>', Researcher::OBJECTED)->whereNull('researchers.objected_at')
            ->when($lock, fn ($query) => $query->lockForUpdate())->pluck('researchers.id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> units with the duplicate as a published reading or in the draft, by id */
    private function unitIds(int $duplicateId): array
    {
        $ids = DB::table('teaching_unit_publication')->where('publication_id', $duplicateId)->pluck('teaching_unit_id')->map(fn ($id) => (int) $id)->all();
        // Drafts are scanned in PHP: JSON queries differ between SQLite and MySQL.
        foreach (TeachingUnit::query()->whereNotNull('draft')->select(['id', 'draft'])->lazyById(200) as $unit) {
            if (in_array($duplicateId, $this->draftIds($unit), true)) {
                $ids[] = (int) $unit->id;
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        return $ids;
    }

    /** @return list<int> */
    private function draftIds(TeachingUnit $unit): array
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];

        return is_array($draft['publication_ids'] ?? null) ? array_values(array_filter($draft['publication_ids'], 'is_int')) : [];
    }

    private function moveReadings(TeachingUnit $unit, int $duplicateId, int $keptId): void
    {
        $rows = DB::table('teaching_unit_publication')->where('teaching_unit_id', $unit->id)->orderBy('position')->orderBy('publication_id')->pluck('publication_id')->map(fn ($id) => (int) $id)->all();
        if (! in_array($duplicateId, $rows, true)) {
            return;
        }
        $ids = array_values(array_unique(array_map(fn ($id) => $id === $duplicateId ? $keptId : $id, $rows)));
        $sync = [];
        foreach ($ids as $index => $id) {
            $sync[$id] = ['position' => $index + 1];
        }
        $unit->publications()->sync($sync);
    }

    private function moveDraft(TeachingUnit $unit, int $duplicateId, int $keptId): void
    {
        $draft = is_array($unit->draft) ? $unit->draft : [];
        if (! in_array($duplicateId, $this->draftIds($unit), true)) {
            return;
        }
        // The unit's own save check refuses a withheld talk and would roll the whole merge back: leave that draft alone.
        $draftTitle = isset($draft['title']) && is_string($draft['title']) ? $draft['title'] : null;
        if (WithheldTalks::isWithheld($unit->title) || WithheldTalks::isWithheld($draftTitle)) {
            return;
        }
        $ids = array_values(array_unique(array_map(fn ($id) => $id === $duplicateId ? $keptId : $id, $this->draftIds($unit))));
        // Removing doubles never makes the list longer, so nothing is cut here.
        $draft['publication_ids'] = $ids;
        // Not an editor's save: draft_saved_at and draft_saved_by stay as they are.
        $unit->forceFill(['draft' => $draft])->save();
    }
}
