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
 */
#[Fillable(['group', 'name', 'affiliation', 'role_title', 'position'])]
class TeamMember extends Model
{
    public const GROUPS = [
        'board' => 'Board Members',
        'governance' => 'Governance & Volunteers',
    ];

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
            'approved_at', 'membership_ended_at', 'listed_in_directory',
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

    /** The photo shows only while linked, with the member's own switch on and a stored file. */
    public function showsPhoto(): bool
    {
        return $this->isLinked() && $this->account->show_photo_on_about && $this->account->hasPhoto();
    }

    /** The researcher page address, only for a linked account that is listed in the directory. */
    public function researcherSlug(): ?string
    {
        return $this->isLinked() && $this->account->listed_in_directory && filled($this->account->slug) ? $this->account->slug : null;
    }

    /**
     * Whether the member holds a board entry: matched on the account link only, never on the name. R8-19 narrows this to
     * entries whose term is open.
     */
    public static function boardEntryOf(User $member): bool
    {
        return static::query()->where('group', 'board')->where('user_id', $member->id)->exists();
    }

    public function initials(): string
    {
        return Str::upper(collect(preg_split('/\s+/', trim($this->shownName())))->map(fn ($word) => Str::substr($word, 0, 1))->take(2)->implode(''));
    }
}
