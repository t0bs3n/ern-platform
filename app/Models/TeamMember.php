<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A person on About Us: a board member, or a volunteer under "Governance & Volunteers".
 * Election candidates are not shown here before the result is applied to the board list (docs/DECISIONS.md).
 * `user_id` links the entry to a member account (R8-18). It is not fillable: only the link actions set it.
 * `term_from` and `term_until` (R8-19) are the first and the last day in office of a board entry. "Today" is the date in the
 * event time zone (Europe/Berlin): a term that ends on day D shows as current on D and as former from D+1.
 */
#[Fillable(['group', 'name', 'affiliation', 'role_title', 'position', 'term_from', 'term_until'])]
class TeamMember extends Model
{
    public const GROUPS = [
        'board' => 'Board Members',
        'governance' => 'Governance & Volunteers',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['term_from' => 'immutable_date:Y-m-d', 'term_until' => 'immutable_date:Y-m-d'];
    }

    /** Today's date (Y-m-d) in the event time zone. The one place that decides when a term has ended. */
    public static function today(): string
    {
        return now(config('ern.event_timezone'))->toDateString();
    }

    /**
     * Board entries whose term has not ended: no end date, or an end today or later.
     *
     * @param  Builder<TeamMember>  $query
     */
    public function scopeCurrentBoard(Builder $query, string $today): void
    {
        $query->where('group', 'board')
            ->where(fn ($q) => $q->whereNull('term_until')->orWhere('term_until', '>=', $today))
            ->orderBy('position')->orderBy('id');
    }

    /**
     * Board entries whose term ended before today, newest end first.
     *
     * @param  Builder<TeamMember>  $query
     */
    public function scopeFormerBoard(Builder $query, string $today): void
    {
        $query->where('group', 'board')->where('term_until', '<', $today)
            ->orderByDesc('term_until')->orderByDesc('term_from')->orderByDesc('id');
    }

    /** The term has ended: the last day in office lies before today. */
    public function hasEnded(?string $today = null): bool
    {
        return $this->term_until !== null && $this->term_until->toDateString() < ($today ?? static::today());
    }

    /** "2024 to 2026", "2026" when both years are the same, "until 2026" without a start. Empty without an end. */
    public function termYears(): string
    {
        if ($this->term_until === null) {
            return '';
        }
        $until = $this->term_until->format('Y');
        if ($this->term_from === null) {
            return 'until '.$until;
        }
        $from = $this->term_from->format('Y');

        return $from === $until ? $until : $from.' to '.$until;
    }

    /**
     * @param  Builder<TeamMember>  $query
     */
    public function scopeInGroup(Builder $query, string $group): void
    {
        $query->where('group', $group)->orderBy('position')->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Loads the linked accounts with only the columns About Us may read (R8-18): no e-mail, country, career stage,
     * interests or ORCID iD ever reaches the page.
     *
     * @param  Builder<TeamMember>  $query
     */
    public function scopeWithAccount(Builder $query): void
    {
        $query->with(['account' => fn ($q) => $q->select([
            'id', 'first_name', 'last_name', 'institution', 'slug', 'photo_path', 'show_photo_on_about',
            'approved_at', 'membership_ended_at', 'membership_end_requested_at', 'listed_in_directory',
        ])]);
    }

    /** The entry follows a current member's profile: an account that is approved and whose membership has not ended. */
    public function isLinked(): bool
    {
        return $this->user_id !== null && $this->account !== null && $this->account->isApproved();
    }

    public function shownName(): string
    {
        return $this->isLinked() ? $this->account->full_name : $this->name;
    }

    /** The institution comes from the profile, live, while linked; the typed one is used only without a link. */
    public function shownAffiliation(): ?string
    {
        $value = $this->isLinked() ? $this->account->institution : $this->affiliation;

        return filled($value) ? $value : null;
    }

    /** The photo shows only while linked, not after "End my membership" was sent (R1-72), with the member's own switch on and a stored file, and not for an ended board term. */
    public function showsPhoto(): bool
    {
        return $this->isLinked() && ! ($this->group === 'board' && $this->hasEnded()) && $this->account->membership_end_requested_at === null
            && $this->account->show_photo_on_about && $this->account->hasPhoto();
    }

    /** The researcher page address, only for a linked account that is listed in the directory. */
    public function researcherSlug(): ?string
    {
        return $this->isLinked() && $this->account->isInDirectory() && filled($this->account->slug) ? $this->account->slug : null;
    }

    /** The member is linked to any About Us entry. The profile shows the photo switch on this (R8-18) and reads it only then. */
    public static function linkedTo(User $member): bool
    {
        return static::query()->where('user_id', $member->id)->exists();
    }

    /**
     * Whether About Us shows the member publicly right now (R8-32): linked to a volunteer entry, or to a board entry whose
     * term is open. Matched on the account link only, never on the name.
     */
    public static function shownPubliclyOf(User $member): bool
    {
        return static::query()->where('user_id', $member->id)
            ->where(fn ($q) => $q->where('group', '!=', 'board')->orWhere(fn ($b) => $b->currentBoard(static::today())))
            ->exists();
    }

    /**
     * Whether the member holds a board entry whose term is open: matched on the account link only, never on the name.
     */
    public static function boardEntryOf(User $member): bool
    {
        return static::query()->where('user_id', $member->id)->currentBoard(static::today())->exists();
    }

    public function initials(): string
    {
        return Str::upper(collect(preg_split('/\s+/', trim($this->shownName())))->map(fn ($word) => Str::substr($word, 0, 1))->take(2)->implode(''));
    }
}
