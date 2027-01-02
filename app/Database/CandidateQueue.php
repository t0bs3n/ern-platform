<?php

namespace App\Database;

use App\Atlas\Topics;
use App\Http\Requests\Admin\DatabaseEntryRequest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\PublicationCandidate;
use App\Models\User;
use App\Support\SeenStamp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * The queue of found articles (R2-17). Every rule is here; the controller only passes on. Nothing
 * is published without a call to publish(), and that is only made by a press of "Publish".
 */
final class CandidateQueue
{
    /** A decision can be undone for this many days. */
    public const UNDO_DAYS = 7;

    private const ALREADY_DECIDED = 'Nothing changed: this article was already decided.';

    /** The entry fields a candidate brings, and the ones the check page may change. */
    private const TEXT_FIELDS = ['type', 'title', 'authors', 'year', 'venue', 'doi', 'url', 'language'];

    private const HAS_TOPICS = 'This entry has topics already. Check them, then publish.';

    /** The columns of an entry that the check page shows and saves (R2-30). */
    public const FORM_COLUMNS = [...self::TEXT_FIELDS, 'method', 'open_access'];

    /** How many articles wait. Counted once per request: the overview, its tile and the tab bar all show it. */
    public static function openCount(): int
    {
        $attributes = request()->attributes;
        if (! $attributes->has('queue_open_count')) {
            $attributes->set('queue_open_count', PublicationCandidate::where('status', PublicationCandidate::NEW)->count());
        }

        return (int) $attributes->get('queue_open_count');
    }

    /**
     * The waiting articles: classified as esports first, then unclassified, then probably not,
     * each oldest first. Fixed SQL, no input.
     *
     * @return Builder<PublicationCandidate>
     */
    public static function waiting(): Builder
    {
        return PublicationCandidate::query()->where('status', PublicationCandidate::NEW)
            ->orderByRaw('CASE WHEN esports = 1 THEN 0 WHEN esports IS NULL THEN 1 ELSE 2 END')
            ->orderBy('found_at')->orderBy('id');
    }

    /**
     * What was decided in the last days, newest first.
     *
     * @return Builder<PublicationCandidate>
     */
    public static function decidedRecently(): Builder
    {
        return PublicationCandidate::query()->where('status', '!=', PublicationCandidate::NEW)
            ->where('decided_at', '>=', now()->subDays(self::UNDO_DAYS))
            ->orderByDesc('decided_at')->orderByDesc('id');
    }

    /**
     * The found articles that are a hidden work of the review list (R9-12): found before the literature database came in.
     *
     * @param  iterable<PublicationCandidate>  $candidates
     * @return array<string, true> by DOI
     */
    public static function waitingForReview(iterable $candidates): array
    {
        $dois = collect($candidates)->pluck('doi')->filter()->all();

        return $dois === [] ? [] : Publication::query()->whereIn('doi', $dois)->where('review', Publication::UNCLEAR)
            ->where('status', Publication::HIDDEN)->pluck('doi')->mapWithKeys(fn (string $doi) => [$doi => true])->all();
    }

    /**
     * Entries with the same title and year as a found article (R1-95). Only a hint for the person who decides: most entries of
     * the old database have no DOI, so publishing would not notice them. The titles are compared in PHP, folded as in the
     * import, and only the entries of the years shown are read.
     *
     * @param  iterable<PublicationCandidate>  $candidates
     * @return array<int, Publication> by the id of the article
     */
    public static function sameTitle(iterable $candidates): array
    {
        $candidates = collect($candidates);
        $years = $candidates->pluck('year')->filter()->unique()->values()->all();
        if ($years === []) {
            return [];
        }
        $byKey = [];
        foreach (Publication::query()->whereIn('year', $years)->where('status', '!=', Publication::MERGED)->orderBy('id')->get(['id', 'title', 'year']) as $entry) {
            $byKey[PublicationImportFile::titleKey(['title' => $entry->title, 'year' => $entry->year]) ?? ''][] = $entry;
        }
        unset($byKey['']);

        $found = [];
        foreach ($candidates as $candidate) {
            $key = PublicationImportFile::titleKey(['title' => $candidate->title, 'year' => $candidate->year]) ?? '';
            foreach ($byKey[$key] ?? [] as $entry) {
                // An article published once and undone has its own entry: that is no second one.
                if ($entry->id !== $candidate->publication_id) {
                    $found[$candidate->id] = $entry;
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * "Publish": makes the entry, or finds that the database has it already, or says what must be checked first.
     *
     * @param  array<string, mixed>  $input  What the form sent: any of the fields, and `topic` (the list) or `topics` (the check page).
     */
    public function publish(PublicationCandidate $candidate, array $input, User $user): QueueOutcome
    {
        try {
            return DB::transaction(fn () => $this->publishLocked($candidate->getKey(), $input, $user), 3);
        } catch (UniqueConstraintViolationException $e) {
            // "Add by DOI" took the same DOI at the same moment. The next press marks this one as a duplicate.
            // The index is named in the message: MySQL and MariaDB give its key name, SQLite the column.
            if (preg_match('/publications_doi_unique|publications\.doi\b/', $e->getMessage())) {
                return new QueueOutcome('Not published: the database has this DOI already.');
            }
            // Any other clash: a fixed text, and only the class is logged (the message holds article data).
            Log::warning('Queue publish stopped by a database clash.', ['exception' => $e::class]);

            return new QueueOutcome('Not published: the database refused the entry. Nothing was changed.');
        }
    }

    /** @param array<string, mixed> $input */
    private function publishLocked(mixed $id, array $input, User $user): QueueOutcome
    {
        $candidate = PublicationCandidate::whereKey($id)->lockForUpdate()->first();
        if ($candidate === null || $candidate->status !== PublicationCandidate::NEW) {
            return new QueueOutcome(self::ALREADY_DECIDED);
        }

        // Locked before anything is read: a colleague's change of the topics in between is then seen below.
        $entry = $candidate->publication_id ? Publication::query()->whereKey($candidate->publication_id)->lockForUpdate()->first() : null;
        $existing = $this->existingEntry($candidate);
        if ($existing !== null) {
            $candidate->forceFill(['status' => PublicationCandidate::DUPLICATE, 'publication_id' => $existing->id, 'decided_by' => $user->id, 'decided_at' => now()])->save();
            DatabaseLog::write(DatabaseLog::DUPLICATE, $user->id, $existing->id, $candidate->id);

            return new QueueOutcome($existing->review === Publication::UNCLEAR && $existing->status === Publication::HIDDEN
                ? 'Not published: this work waits in the review list.'
                : 'Not published: the database has this article already.');
        }

        $fields = $this->fields($candidate, $input) + array_intersect_key($input, [SeenStamp::FIELD => true]);
        $rules = DatabaseEntryRequest::fieldRules($candidate->publication_id, withSummary: false, venueMayBeEmpty: $entry?->venue === '');
        // The check page sends the whole form with `topics`. The short "Publish" in the list sends one `topic`, or none when the entry
        // has topics from its first publishing: those are never replaced by one press.
        $full = array_key_exists('title', $input);
        if (! $full) {
            $sent = in_array($input['topic'] ?? null, Topics::keys(), true) ? $input['topic'] : null;
            $has = $entry?->topicKeys() ?? [];
            if ($has !== [] && (! array_key_exists('topic', $input) || in_array($sent, $has, true))) {
                unset($rules['topics']);
            } elseif ($has !== [] && $sent !== null) {
                return new QueueOutcome('Not published: check the marked fields first.', ['topics' => [self::HAS_TOPICS]], []);
            } else {
                $fields['topics'] = $sent === null ? [] : [$sent];
            }
        }
        if (isset($rules['topics'])) {
            $rules['topics'] = ['required', ...array_filter($rules['topics'], fn (mixed $rule) => $rule !== 'nullable')];
        }
        $validator = Validator::make($fields, $rules, DatabaseEntryRequest::fieldMessages());
        if ($validator->fails()) {
            if ($candidate->publication_id !== null) {
                // The entry may have been corrected since: the short "Publish" leads to a page that shows it as it is now,
                // and a full form without a mark does not get a fresh one. Of the short form only the topic comes along, and only when
                // the entry has none: otherwise it would stand ticked in place of the topics of the entry. An empty choice comes along
                // too, so that the suggestion of the article check (R9-06) never stands in place of what the person chose.
                $fields = $full ? $fields + [SeenStamp::FIELD => 'none'] : ($has === [] ? ['topics' => $fields['topics']] : []);
            }

            return new QueueOutcome('Not published: check the marked fields first.', $validator->errors()->toArray(), $fields);
        }
        $data = $validator->validated();
        $data['venue'] = (string) ($data['venue'] ?? '');
        $columns = Arr::except($data, DatabaseEntryRequest::ATLAS_FIELDS);

        // Corrected under Entries while the check page was open (R2-30). A check page from before the first publishing has no mark;
        // the short "Publish" in the list sends the topic only and is not refused.
        if ($entry !== null && (isset($input[SeenStamp::FIELD]) || $full)
            && ($input[SeenStamp::FIELD] ?? null) !== SeenStamp::of($entry, self::FORM_COLUMNS, $entry->atlasStamp())) {
            return new QueueOutcome('Not published.', [SeenStamp::FIELD => [SeenStamp::STALE]], $fields + [SeenStamp::FIELD => 'none']);
        }
        if ($entry !== null) {
            // Published once, undone, and published again: the same entry comes back with the same address.
            // Only what the form sent is written, so corrections made under Entries in between stay.
            $entry->fill(array_intersect_key($columns, $input));
            if (array_key_exists('method', $input)) {
                $entry->setMethod($data['method'] ?? null);
            }
            // It is new again for readers (R2-29): with its old date, a saved search that looked in between would never find it.
            $entry->markReviewed($user->id);
            $again = $entry->status === Publication::PUBLISHED ? [] : ['added_at' => now()];
            $entry->forceFill($again + ['status' => Publication::PUBLISHED, 'checked_at' => now(), 'review_before' => null])->save();
        } else {
            $entry = Publication::createWithUniqueSlug($columns + [
                'source' => $candidate->source, 'source_id' => $candidate->source_id,
                'added_at' => now(), 'checked_at' => now(),
            ], ['method' => $data['method'] ?? null, 'review' => Publication::REVIEWED, 'reviewed_by' => $user->id, 'reviewed_at' => now()]);
        }

        $entry->setAtlasRows($data);

        $candidate->forceFill(['status' => PublicationCandidate::PUBLISHED, 'publication_id' => $entry->id, 'decided_by' => $user->id, 'decided_at' => now()])->save();
        DatabaseLog::write(DatabaseLog::PUBLISHED, $user->id, $entry->id, $candidate->id);

        return new QueueOutcome('Published in the database.');
    }

    public function reject(PublicationCandidate $candidate, User $user): QueueOutcome
    {
        return DB::transaction(function () use ($candidate, $user) {
            $locked = PublicationCandidate::whereKey($candidate->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status !== PublicationCandidate::NEW) {
                return new QueueOutcome(self::ALREADY_DECIDED);
            }
            $locked->forceFill(['status' => PublicationCandidate::REJECTED, 'decided_by' => $user->id, 'decided_at' => now()])->save();
            DatabaseLog::write(DatabaseLog::REJECTED, $user->id, null, $locked->id);

            return new QueueOutcome('Discarded.');
        });
    }

    /** Back to "waits for a check". A published entry is hidden, never deleted. The link to it stays, so publishing again shows the same entry. */
    public function undo(PublicationCandidate $candidate, User $user): QueueOutcome
    {
        return DB::transaction(function () use ($candidate, $user) {
            $locked = PublicationCandidate::whereKey($candidate->getKey())->lockForUpdate()->first();
            if ($locked === null || $locked->status === PublicationCandidate::NEW) {
                return new QueueOutcome('Nothing changed: this article waits for a check.');
            }
            if ($locked->decided_at !== null && $locked->decided_at->lt(now()->subDays(self::UNDO_DAYS))) {
                return new QueueOutcome('Not undone: a decision can be undone for '.self::UNDO_DAYS.' days. Use Entries to hide or show the entry.');
            }

            $was = $locked->status;
            $entry = $locked->publication_id ? Publication::find($locked->publication_id) : null;
            $hid = false;
            if ($was === PublicationCandidate::PUBLISHED && $entry !== null) {
                if ($entry->status === Publication::MERGED) {
                    return new QueueOutcome('Not undone: the entry was merged into another. Open it under Entries.');
                }
                if ($entry->status === Publication::PUBLISHED) {
                    $entry->forceFill(['status' => Publication::HIDDEN, 'checked_at' => now()])->save();
                    $hid = true;
                }
            }

            // The entry of a duplicate belongs to someone else's decision: the link is dropped, so a new press cannot rewrite it.
            $locked->forceFill([
                'status' => PublicationCandidate::NEW, 'decided_by' => null, 'decided_at' => null,
                'publication_id' => $was === PublicationCandidate::DUPLICATE ? null : $locked->publication_id,
            ])->save();
            DatabaseLog::write(DatabaseLog::UNDONE, $user->id, $entry?->id, $locked->id, $was);

            return new QueueOutcome($hid
                ? 'Undone. The entry is hidden and the article waits for a check again.'
                : 'Undone. The article waits for a check again.');
        });
    }

    /** An entry that is the same article: the DOI or the id at the source is taken, or the linked entry was merged. */
    private function existingEntry(PublicationCandidate $candidate): ?Publication
    {
        $linked = $candidate->publication_id ? Publication::find($candidate->publication_id) : null;
        if ($linked !== null && $linked->status === Publication::MERGED) {
            return $linked->mergedInto ?? $linked;
        }

        $found = Publication::query()
            ->when($candidate->publication_id, fn ($q) => $q->where('id', '!=', $candidate->publication_id))
            ->where(function ($q) use ($candidate) {
                $q->where(fn ($w) => $w->where('source', $candidate->source)->where('source_id', $candidate->source_id));
                if ($candidate->doi !== null) {
                    $q->orWhere('doi', $candidate->doi);
                }
            })
            ->orderBy('id')->first();

        // A merged entry still carries its DOI and source id: the same article is the kept entry now (R2-20).
        return $found?->status === Publication::MERGED ? ($found->mergedInto ?? $found) : $found;
    }

    /**
     * The candidate's own values, replaced by what the form sent.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function fields(PublicationCandidate $candidate, array $input): array
    {
        $url = (string) $candidate->url;
        $fields = [
            'type' => $candidate->type, 'title' => $candidate->title, 'authors' => $candidate->authors, 'year' => $candidate->year,
            'venue' => $candidate->venue, 'doi' => Publication::normalizeDoi($candidate->doi),
            // A found address that is not https is dropped, as the entry model does.
            'url' => preg_match('#^https://[^\s<>"]+$#i', $url) ? $url : null,
            'language' => $candidate->language, 'open_access' => (bool) $candidate->open_access,
        ];
        foreach ([...self::TEXT_FIELDS, 'method', 'countries'] as $key) {
            if (array_key_exists($key, $input)) {
                $value = is_scalar($input[$key]) ? trim((string) $input[$key]) : null;
                $fields[$key] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('open_access', $input)) {
            $fields['open_access'] = filter_var($input['open_access'], FILTER_VALIDATE_BOOLEAN);
        }
        $fields['doi'] = Publication::normalizeDoi($fields['doi']);

        return $fields + DatabaseEntryRequest::cleanAtlas($input);
    }
}
