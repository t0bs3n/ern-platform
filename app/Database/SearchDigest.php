<?php

namespace App\Database;

use App\Enums\Role;
use App\Members\MailingRecipients;
use App\Models\Publication;
use App\Models\SavedSearch;
use App\Models\User;
use App\Search\PublicationSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The saved-search e-mail, reading only (R6-08): who is due and what is new. SearchDigestSender does the writing and the sending.
 * All times are UTC. Nothing here changes a row.
 */
final class SearchDigest
{
    /** The most entries one search lists in the e-mail; the rest is "and k more". */
    public const PER_SEARCH = 10;

    /**
     * The run's start minus this many minutes is where a run looks up to and what the marker is set to. An entry is published with
     * `added_at = now()` inside the queue's transaction, so one that commits a few seconds after a run read the table would otherwise
     * fall behind the marker and never be mailed. With the margin it comes in the next e-mail.
     */
    public const MARGIN_MINUTES = 5;

    public function __construct(private readonly PublicationSearch $search) {}

    public static function cutOff(CarbonImmutable $start): CarbonImmutable
    {
        return $start->subMinutes(self::MARGIN_MINUTES);
    }

    /**
     * Saved searches whose e-mails are on and that are due at `$start`: "Every week" 168 hours after the last look, "Every month" one
     * calendar month after it (counted back from the start, never overflowing: checked on 31 January is due on 1 March, checked on
     * 28 February on 28 March). A search with e-mails on and no time (should not exist) is due, with nothing new.
     *
     * @return Builder<SavedSearch>
     */
    public function due(CarbonImmutable $start): Builder
    {
        $week = $start->subDays(7);
        $month = $start->subMonthNoOverflow();

        return SavedSearch::query()->emailsOn()->where(function (Builder $q) use ($week, $month) {
            $q->where(fn (Builder $w) => $w->where('email_frequency', SavedSearch::WEEK)->where(fn (Builder $c) => $c->whereNull('digest_checked_at')->orWhere('digest_checked_at', '<=', $week)))
                ->orWhere(fn (Builder $m) => $m->where('email_frequency', SavedSearch::MONTH)->where(fn (Builder $c) => $c->whereNull('digest_checked_at')->orWhere('digest_checked_at', '<=', $month)));
        });
    }

    /**
     * The searches of one member that go into one e-mail: none while none is due, otherwise also those that would be due within a day.
     * Somebody who saves two searches one after the other gets one e-mail a week, not two a few minutes apart (R1-97).
     *
     * @return Builder<SavedSearch>
     */
    public function dueTogether(int $userId, CarbonImmutable $start): Builder
    {
        $isDue = $this->due($start)->where('user_id', $userId)->exists();

        return $this->due($isDue ? $start->addDay() : $start)->where('user_id', $userId);
    }

    /**
     * The members who have a due search and may get the e-mail, the one waiting longest first (so the batch limit is fair).
     *
     * @return Collection<int, int>
     */
    public function candidates(CarbonImmutable $start, int $limit): Collection
    {
        return $this->due($start)
            ->whereIn('user_id', $this->recipients()->select('users.id'))
            ->groupBy('user_id')
            ->orderByRaw('min(digest_checked_at)')
            ->orderBy('user_id')
            ->limit($limit)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id);
    }

    /**
     * Who may get it: members whose membership goes on (the e-mails to all members' rule) with the member role, because without the
     * role the member cannot open the saved library to change the choice.
     *
     * @return Builder<User>
     */
    public function recipients(): Builder
    {
        return (new MailingRecipients)->query()->whereHas('roles', fn (Builder $r) => $r->where('role', Role::Member->value));
    }

    /**
     * The new entries of one search: up to PER_SEARCH to list, and the ids of all. They are asked for only when the list is full and
     * one more exists.
     *
     * @return array{entries: Collection<int, Publication>, ids: list<int>}
     */
    public function newFor(SavedSearch $search, CarbonImmutable $until): array
    {
        if ($search->digest_checked_at === null) {
            return ['entries' => new Collection, 'ids' => []];
        }
        $query = $search->toQuery();
        $from = $search->digest_checked_at;
        $found = $this->search->addedBetween($query, $from, $until, self::PER_SEARCH + 1);
        $ids = $found->count() > self::PER_SEARCH ? $this->search->idsAddedBetween($query, $from, $until) : $found->modelKeys();

        return ['entries' => $found->take(self::PER_SEARCH)->values(), 'ids' => $ids];
    }
}
