<?php

namespace App\Content;

use App\Assembly\VoteTopic;
use App\Members\MailingRecipients;
use App\Models\ContentLog;
use App\Models\TeamMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Links an About Us entry to a member account, and unlinks it (R8-18). One transaction each. The member's row is locked first and
 * the entry's row second, the same order as AnonymizeMember uses, so that the two cannot wait for each other.
 */
final class LinkTeamMember
{
    public const ALREADY_LINKED = 'Unlink the current member account first.';

    /** @return string|null The reason the member cannot be linked, or null when the link is made. */
    public function link(TeamMember $entry, ?int $memberId, User $editor): ?string
    {
        return DB::transaction(function () use ($entry, $memberId, $editor) {
            $member = $memberId === null ? null : (new MailingRecipients)->query()->whereKey($memberId)->lockForUpdate()->first();
            if ($member === null) {
                return VoteTopic::NOT_A_MEMBER;
            }

            $locked = TeamMember::query()->whereKey($entry->id)->lockForUpdate()->first();
            if ($locked === null) {
                return VoteTopic::NOT_A_MEMBER;
            }

            if ($locked->user_id !== null) {
                return self::ALREADY_LINKED;
            }

            // The institution is read live from the profile, never copied: a typed one would go stale (decided by Tobi).
            $locked->forceFill([
                'user_id' => $member->id,
                'name' => Str::limit($member->full_name, 120, ''),
                'affiliation' => null,
            ])->save();
            ContentLog::write(ContentLog::KIND_PERSON, ContentLog::LINKED, $editor->id, $locked->id);

            return null;
        });
    }

    public function unlink(TeamMember $entry, User $editor): void
    {
        DB::transaction(function () use ($entry, $editor) {
            $first = TeamMember::query()->whereKey($entry->id)->value('user_id');
            if ($first === null) {
                return;
            }

            // Same lock order as the link: the member first, then the entry.
            $member = User::query()->whereKey($first)->lockForUpdate()->first();
            $locked = TeamMember::query()->whereKey($entry->id)->lockForUpdate()->first();
            // A concurrent unlink or re-link changed the entry: do not act on a member who is no longer linked.
            if ($locked === null || $locked->user_id !== $first) {
                return;
            }

            $update = ['user_id' => null];
            if ($member !== null && trim($member->full_name) !== '') {
                $update['name'] = Str::limit($member->full_name, 120, '');
            }
            $locked->forceFill($update + ['affiliation' => null])->save();

            // A later link asks again: the photo switch goes off when no other entry is linked to the member (decided by Tobi).
            if ($member !== null && ! TeamMember::query()->where('user_id', $member->id)->exists()) {
                $member->forceFill(['show_photo_on_about' => false])->save();
            }
            ContentLog::write(ContentLog::KIND_PERSON, ContentLog::UNLINKED, $editor->id, $locked->id);
        });
    }
}
