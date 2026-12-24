<?php

namespace App\Database;

use App\Atlas\Topics;
use App\Http\Requests\Admin\DatabaseEntryRequest;
use App\Models\DatabaseLog;
use App\Models\Publication;
use App\Models\User;
use App\Support\Like;
use App\Support\SeenStamp;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/**
 * The review list (R9-12): a person decides for each work of the literature database whether it belongs. Every rule is
 * here; the controller only passes on.
 *
 * `added_at` is never touched, so no decision brings a work into a feed, the "New" filter or an e-mail.
 */
final class ReviewList
{
    /** A decision can be undone for this many days. */
    public const UNDO_DAYS = 7;

    public const PER_PAGE = 20;

    /** The two lists: review and status of the works that wait. */
    public const LISTS = [
        'unclear' => [Publication::UNCLEAR, Publication::HIDDEN],
        'open' => [Publication::OPEN, Publication::PUBLISHED],
    ];

    /** The three decisions: review, status and the word of the log. */
    public const DECISIONS = [
        'belongs' => [Publication::REVIEWED, Publication::PUBLISHED, DatabaseLog::REVIEWED],
        'out' => [Publication::OUT, Publication::HIDDEN, DatabaseLog::REVIEW_OUT],
        'unclear' => [Publication::UNCLEAR, Publication::HIDDEN, DatabaseLog::REVIEW_UNCLEAR],
    ];

    /** The filter value for works without a topic. */
    public const NO_TOPIC = 'none';

    public const SEEN_TOPICS = 'seen_topics';

    /** The mark of the review in the editor, whose own mark covers the fields. */
    public const SEEN_REVIEW = 'seen_review';

    private const STAMP = ['review', 'status', 'reviewed_at'];

    private const MESSAGES = [
        'belongs' => 'Belongs. The work is public and counts as reviewed.',
        'out' => 'Does not belong. The work is hidden.',
        'unclear' => 'Unclear. The work is hidden and stays in the review list.',
    ];

    private const ALREADY_DECIDED = 'Nothing changed: somebody else decided this work.';

    /**
     * What the address asks for. Unknown values are left out.
     *
     * @return array{list: string, q: string, topic: ?string, type: ?string, year: ?int}
     */
    public static function filters(Request $request): array
    {
        $text = fn (string $key): string => is_string($request->query($key)) ? mb_substr(trim($request->query($key)), 0, 200) : '';
        $year = $text('year');

        return [
            'list' => array_key_exists($text('list'), self::LISTS) ? $text('list') : 'unclear',
            'q' => $text('q'),
            'topic' => in_array($text('topic'), [...Topics::keys(), self::NO_TOPIC], true) ? $text('topic') : null,
            'type' => array_key_exists($text('type'), Publication::TYPES) ? $text('type') : null,
            'year' => preg_match('/\A[1-9]\d{3}\z/', $year) === 1 ? (int) $year : null,
        ];
    }

    /** @return array{unclear: int, open: int} how many works wait in each list, without the filters */
    public static function counts(): array
    {
        $counts = Publication::query()->toBase()->whereIn('review', [Publication::UNCLEAR, Publication::OPEN])
            ->groupBy('review', 'status')->selectRaw('review, status, COUNT(*) AS number')->get()
            ->mapWithKeys(fn (object $row) => [$row->review.' '.$row->status => (int) $row->number]);

        return array_map(fn (array $list): int => $counts[implode(' ', $list)] ?? 0, self::LISTS);
    }

    /**
     * One page of a list. The ids are sorted first and the rows read afterwards, so the texts are not sorted along.
     *
     * @param  array{list: string, q: string, topic: ?string, type: ?string, year: ?int}  $filters
     * @return LengthAwarePaginator<int, Publication>
     */
    public static function works(array $filters): LengthAwarePaginator
    {
        [$review, $status] = self::LISTS[$filters['list']];
        $page = Publication::query()->where('review', $review)->where('status', $status)
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                foreach (preg_split('/\s+/u', $filters['q']) ?: [] as $word) {
                    $pattern = Like::contains($word);
                    $query->where(fn ($w) => $w->whereRaw("title LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("authors LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("venue LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("doi LIKE ? ESCAPE '!'", [$pattern]));
                }
            })
            ->when($filters['topic'] === self::NO_TOPIC, fn (Builder $query) => $query->whereDoesntHave('workTopics'))
            ->when($filters['topic'] !== null && $filters['topic'] !== self::NO_TOPIC, fn (Builder $query) => $query->whereHas('workTopics', fn ($topics) => $topics->where('topic', $filters['topic'])))
            ->when($filters['type'], fn (Builder $query, string $type) => $query->where('type', $type))
            ->when($filters['year'], fn (Builder $query, int $year) => $query->where('year', $year))
            // Works a person has looked at already and called unclear come last. Fixed text, no input.
            ->when($filters['list'] === 'unclear', fn (Builder $query) => $query->orderByRaw('CASE WHEN reviewed_at IS NULL THEN 0 ELSE 1 END'))
            ->orderBy('id')
            ->paginate(self::PER_PAGE, ['id'], 'page');

        return self::withRows($page);
    }

    /**
     * What was decided here in the last days, newest first.
     *
     * @return LengthAwarePaginator<int, Publication>
     */
    public static function decidedRecently(): LengthAwarePaginator
    {
        return self::withRows(Publication::query()->whereNotNull('review_before')->where('status', '!=', Publication::MERGED)
            ->where('reviewed_at', '>=', now()->subDays(self::UNDO_DAYS))
            ->orderByDesc('reviewed_at')->orderByDesc('id')->paginate(self::PER_PAGE, ['id'], 'decided'));
    }

    /**
     * @param  LengthAwarePaginator<int, Publication>  $page  of ids
     * @return LengthAwarePaginator<int, Publication>
     */
    private static function withRows(LengthAwarePaginator $page): LengthAwarePaginator
    {
        $ids = $page->getCollection()->modelKeys();
        $rows = Publication::query()->with('workTopics')->whereKey($ids)->get()->keyBy('id');

        return $page->setCollection(collect($ids)->map(fn (int $id) => $rows->get($id))->filter()->values());
    }

    /** Whether a person still has to decide this work. */
    public static function waits(Publication $work): bool
    {
        return in_array([$work->review, $work->status], self::LISTS, true);
    }

    /** Whether the mark of a page shows the review as it is now. */
    public static function seen(mixed $sent, Publication $work): bool
    {
        return self::same($sent, self::stamp($work));
    }

    /** The marks of a page: only one that showed the work as it is now can decide. */
    public static function stamp(Publication $work): string
    {
        return SeenStamp::of($work, self::STAMP);
    }

    public static function topicsStamp(Publication $work): string
    {
        return SeenStamp::of($work, [], [$work->topicKeys()]);
    }

    /**
     * A press in the list.
     *
     * @param  array<string, mixed>  $input  The marks, and for "belongs" the ticked topics.
     */
    public function decide(int $id, mixed $decision, array $input, User $user): QueueOutcome
    {
        if (! is_string($decision) || ! array_key_exists($decision, self::DECISIONS)) {
            return new QueueOutcome('Nothing changed: this decision does not exist.');
        }

        return DB::transaction(function () use ($id, $decision, $input, $user): QueueOutcome {
            $work = Publication::query()->whereKey($id)->lockForUpdate()->first();
            if ($work === null || ! self::waits($work) || ! self::same($input[SeenStamp::FIELD] ?? null, self::stamp($work))) {
                return new QueueOutcome(self::ALREADY_DECIDED);
            }

            $before = $work->topicKeys();
            if ($decision === 'belongs') {
                $data = DatabaseEntryRequest::cleanAtlas(['topics' => $input['topics'] ?? []]);
                $validator = Validator::make($data, ['topics' => DatabaseEntryRequest::fieldRules($id)['topics']], DatabaseEntryRequest::fieldMessages());
                if ($validator->fails()) {
                    return new QueueOutcome('Not saved: check the marked work first.', $validator->errors()->toArray(), ['topics' => $input['topics'] ?? []]);
                }
                if (! self::same($input[self::SEEN_TOPICS] ?? null, self::topicsStamp($work))) {
                    return new QueueOutcome('Nothing changed.', ['topics' => [SeenStamp::STALE]], ['topics' => $input['topics'] ?? []]);
                }
                $work->setTopics($data['topics']);
            }
            $this->decideLocked($work, $decision, $user, $before);

            return new QueueOutcome(self::MESSAGES[$decision]);
        }, 3);
    }

    /**
     * Writes a decision. The caller holds the lock, has checked that the work waits, and has saved its topics.
     *
     * @param  list<string>  $topicsBefore
     */
    public function decideLocked(Publication $work, string $decision, User $user, array $topicsBefore): void
    {
        if (! self::waits($work)) {
            throw new InvalidArgumentException('This work does not wait for a review.');
        }
        [$review, $status, $action] = self::DECISIONS[$decision];
        $work->forceFill([
            'review_before' => [
                'review' => $work->review, 'status' => $work->status, 'at' => $work->reviewed_at?->toDateTimeString(),
                'topics' => $topicsBefore, 'topics_after' => $work->topicKeys(), 'decision' => $decision,
            ],
            'review' => $review, 'status' => $status, 'reviewed_by' => $user->id, 'reviewed_at' => now(), 'checked_at' => now(),
        ])->save();
        DatabaseLog::write($action, $user->id, $work->id);
    }

    /**
     * Back to what the work was before the last decision in the list. Texts corrected since stay.
     *
     * @param  mixed  $seen  The mark of the page: an old one belongs to an earlier decision, not to the one a colleague made since.
     */
    public function undo(int $id, mixed $seen, User $user): QueueOutcome
    {
        return DB::transaction(function () use ($id, $seen, $user): QueueOutcome {
            $work = Publication::query()->whereKey($id)->lockForUpdate()->first();
            $before = $work?->review_before;
            // Hiding, showing and merging end the undo.
            if ($work === null || $before === null || ! self::same($seen, self::stamp($work)) || [$work->review, $work->status] !== array_slice(self::DECISIONS[$before['decision']], 0, 2)) {
                return new QueueOutcome('Not undone: the entry was changed since. Open it under Entries.');
            }
            if ($work->reviewed_at === null || $work->reviewed_at->lt(now()->subDays(self::UNDO_DAYS))) {
                return new QueueOutcome('Not undone: a decision can be undone for '.self::UNDO_DAYS.' days. Use Entries to hide or show the entry.');
            }

            // Who decided earlier is not kept anywhere, so nobody is named.
            $work->forceFill([
                'review' => $before['review'], 'status' => $before['status'], 'reviewed_at' => $before['at'], 'reviewed_by' => null,
                'review_before' => null, 'checked_at' => now(),
            ])->save();
            $changed = $work->topicKeys() !== $before['topics_after'];
            if (! $changed) {
                $work->setTopics($before['topics']);
            }
            DatabaseLog::write(DatabaseLog::UNDONE, $user->id, $work->id, null, self::DECISIONS[$before['decision']][2]);

            return new QueueOutcome($changed
                ? 'Undone. The topics stay, because somebody changed them since.'
                : 'Undone. The work is as it was before.');
        }, 3);
    }

    private static function same(mixed $sent, string $stamp): bool
    {
        return is_string($sent) && hash_equals($stamp, $sent);
    }
}
