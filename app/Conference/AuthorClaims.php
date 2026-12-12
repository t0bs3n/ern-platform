<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceAbstractClaim;
use App\Models\ContentLog;
use App\Models\User;
use App\Support\Input;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rules of author claims (R4-35): a member says which listed author of an abstract they are, the conference team
 * confirms or refuses it by hand, and only a confirmed claim of a member who is listed in the directory makes a link.
 *
 * No name is ever compared with a member name, here or anywhere. The author name stored with a claim is a copy of the
 * abstract's own list, made by the server, and serves one purpose: to see that the list was not reordered since the claim.
 * Every link is worked out on every read, so unlisting a profile or hiding an abstract takes effect at once.
 */
final class AuthorClaims
{
    public const NAME_MAX = 120;

    public const CHOOSE = 'Choose which author you are.';

    public const NO_AUTHORS = 'This abstract has no list of authors to choose from.';

    public const ALREADY = 'You have already claimed this abstract.';

    public const NOTE_TOO_LONG = 'The note can be at most 500 characters.';

    public const TOO_MANY_OPEN = 'You have 20 claims waiting. Withdraw one or wait for the conference team.';

    public const DECIDED = 'This claim was decided already.';

    public const OWN_CLAIM = 'Another member of the conference team decides on your own claim.';

    public const LIST_CHANGED = 'The author list of this abstract changed since the claim. Refuse it and ask the member to claim again.';

    public const REASON_NEEDED = 'Write a reason. The member sees it.';

    public const REASON_TOO_LONG = 'The reason can be at most 500 characters.';

    /**
     * The authors a member can choose from: position (0-based) => name, only entries that hold text.
     *
     * @return array<int, string>
     */
    public static function offered(ConferenceAbstract $abstract): array
    {
        $out = [];
        foreach (is_array($abstract->authors) ? array_values($abstract->authors) : [] as $position => $name) {
            if (is_string($name) && trim($name) !== '') {
                $out[$position] = trim($name);
            }
        }

        return $out;
    }

    /** What is stored as the author's name: the printed name, cut to the column. */
    private static function stored(string $name): string
    {
        return mb_substr(trim($name), 0, self::NAME_MAX);
    }

    /** The name now at the claimed position, or null when the list no longer has one. */
    public static function nameNow(ConferenceAbstractClaim $claim, ConferenceAbstract $abstract): ?string
    {
        return self::offered($abstract)[$claim->author_position] ?? null;
    }

    /** True when the abstract's list still has the same name at the claimed position (the list was not reordered). */
    public static function unchanged(ConferenceAbstractClaim $claim, ConferenceAbstract $abstract): bool
    {
        $name = self::nameNow($claim, $abstract);

        return $name !== null && self::stored($name) === $claim->author_name;
    }

    /** A member's claim. The member is always the signed-in one, the author name always comes from the abstract. */
    public function claim(User $member, ConferenceAbstract $abstract, mixed $position, mixed $note): ConferenceAbstractClaim
    {
        $offered = self::offered($abstract);
        if ($offered === []) {
            throw new ClaimRefused(self::NO_AUTHORS, 'author');
        }
        $text = Input::text($position);
        if (preg_match('/^\d{1,4}$/', $text) !== 1 || ! array_key_exists((int) $text, $offered)) {
            throw new ClaimRefused(self::CHOOSE, 'author');
        }
        $position = (int) $text;
        $note = trim(str_replace(["\r\n", "\r"], "\n", Input::text($note)));
        if (mb_strlen($note) > ConferenceAbstractClaim::NOTE_MAX) {
            throw new ClaimRefused(self::NOTE_TOO_LONG, 'note');
        }

        try {
            return DB::transaction(function () use ($member, $abstract, $position, $offered, $note) {
                // One claim at a time per member, so that the count of open claims cannot be passed by two posts together.
                User::query()->whereKey($member->id)->lockForUpdate()->first();
                if (ConferenceAbstractClaim::query()->where('user_id', $member->id)->where('conference_abstract_id', $abstract->id)->exists()) {
                    throw new ClaimRefused(self::ALREADY, 'claim');
                }
                if (ConferenceAbstractClaim::query()->where('user_id', $member->id)->open()->count() >= ConferenceAbstractClaim::OPEN_MAX) {
                    throw new ClaimRefused(self::TOO_MANY_OPEN, 'claim');
                }

                $claim = new ConferenceAbstractClaim;
                $claim->forceFill([
                    'conference_abstract_id' => $abstract->id,
                    'user_id' => $member->id,
                    'author_position' => $position,
                    'author_name' => self::stored($offered[$position]),
                    'note' => $note === '' ? null : $note,
                    'status' => ConferenceAbstractClaim::OPEN,
                ])->save();

                return $claim;
            });
        } catch (UniqueConstraintViolationException) {
            // Two posts of the same member at the same moment.
            throw new ClaimRefused(self::ALREADY, 'claim');
        }
    }

    /** The member's own claim is deleted: "Withdraw my claim", "Remove the link", "Remove my claim". */
    public function remove(ConferenceAbstractClaim $claim): void
    {
        $claim->delete();
    }

    /** "Confirm" by the conference team. One transaction, the claim row locked. */
    public function confirm(int $claimId, Conference $conference, User $actor): void
    {
        try {
            DB::transaction(function () use ($claimId, $conference, $actor) {
                $claim = $this->lock($claimId, $conference);
                if (! $claim->isOpen()) {
                    throw new ClaimRefused(self::DECIDED);
                }
                if ($claim->user_id === $actor->id) {
                    throw new ClaimRefused(self::OWN_CLAIM);
                }
                if (! self::unchanged($claim, $claim->conferenceAbstract)) {
                    throw new ClaimRefused(self::LIST_CHANGED);
                }
                $claim->forceFill([
                    'status' => ConferenceAbstractClaim::CONFIRMED,
                    'confirmed_position' => $claim->author_position,
                    'refusal_reason' => null,
                    'note' => null,
                    'decided_at' => now(),
                ])->save();
                ContentLog::write(ContentLog::KIND_ABSTRACT_CLAIM, ContentLog::CONFIRMED, $actor->id, $claim->id);
            });
        } catch (UniqueConstraintViolationException) {
            $claim = ConferenceAbstractClaim::query()->find($claimId);
            $number = ($claim?->author_position ?? 0) + 1;
            throw new ClaimRefused('Author '.$number.' is already linked to another member. Refuse one of the two claims first.');
        }
    }

    /** "Refuse" by the conference team: an open claim, or a confirmed one whose link is to be undone. */
    public function refuse(int $claimId, Conference $conference, User $actor, mixed $reason): void
    {
        $reason = trim(Input::text($reason));

        DB::transaction(function () use ($claimId, $conference, $actor, $reason) {
            // The lookup comes first: a claim of another conference answers 404, whatever the reason says.
            $claim = $this->lock($claimId, $conference);
            if ($reason === '') {
                throw new ClaimRefused(self::REASON_NEEDED, 'reason');
            }
            if (mb_strlen($reason) > ConferenceAbstractClaim::REASON_MAX) {
                throw new ClaimRefused(self::REASON_TOO_LONG, 'reason');
            }
            if ($claim->isRefused()) {
                throw new ClaimRefused(self::DECIDED);
            }
            if ($claim->user_id === $actor->id) {
                throw new ClaimRefused(self::OWN_CLAIM);
            }
            $claim->forceFill([
                'status' => ConferenceAbstractClaim::REFUSED,
                'confirmed_position' => null,
                'refusal_reason' => $reason,
                'note' => null,
                'decided_at' => now(),
            ])->save();
            ContentLog::write(ContentLog::KIND_ABSTRACT_CLAIM, ContentLog::REFUSED, $actor->id, $claim->id);
        });
    }

    /** The claim, locked, only when its abstract belongs to the conference (otherwise 404). */
    private function lock(int $claimId, Conference $conference): ConferenceAbstractClaim
    {
        $claim = ConferenceAbstractClaim::query()
            ->whereKey($claimId)
            ->whereHas('conferenceAbstract', fn ($q) => $q->where('conference_id', $conference->id))
            ->lockForUpdate()
            ->firstOrFail();
        $claim->load('conferenceAbstract');

        return $claim;
    }

    /**
     * The links of an abstract page: position (0-based) => the researcher page address of the member. Only confirmed claims of
     * members who are listed in the directory, and only while the author list still has the same name at that position.
     * For signed-in members only: the caller checks `use-member-area`.
     *
     * @return array<int, string>
     */
    public static function links(ConferenceAbstract $abstract): array
    {
        $claims = ConferenceAbstractClaim::query()->confirmed()
            ->where('conference_abstract_id', $abstract->id)
            ->whereHas('member', fn ($q) => $q->inDirectory())
            ->with('member:id,slug')
            ->orderBy('author_position')
            ->get();

        $out = [];
        foreach ($claims as $claim) {
            if (self::unchanged($claim, $abstract) && $claim->member !== null) {
                $out[$claim->author_position] = route('members.show', $claim->member->slug);
            }
        }

        return $out;
    }

    /**
     * The confirmed claims of a listed member on public abstracts, newest conference first: the "Abstracts and talks" of the
     * researcher page.
     *
     * @return Collection<int, ConferenceAbstractClaim>
     */
    public static function confirmedFor(User $person): Collection
    {
        return ConferenceAbstractClaim::query()->confirmed()
            ->where('user_id', $person->id)
            ->whereHas('conferenceAbstract', fn ($q) => $q->public())
            ->with(['conferenceAbstract' => fn ($q) => $q->select(['id', 'conference_id', 'position', 'title', 'authors', 'format', 'status']), 'conferenceAbstract.conference'])
            ->get()
            ->filter(fn (ConferenceAbstractClaim $claim) => self::unchanged($claim, $claim->conferenceAbstract))
            ->sortBy([
                fn ($a, $b) => $b->conferenceAbstract->conference->start_date <=> $a->conferenceAbstract->conference->start_date,
                fn ($a, $b) => $a->conferenceAbstract->position <=> $b->conferenceAbstract->position,
                fn ($a, $b) => $a->id <=> $b->id,
            ])
            ->values();
    }

    /**
     * The member's own claims for "My details", newest first, each with its abstract and conference.
     *
     * @return Collection<int, ConferenceAbstractClaim>
     */
    public static function forMember(User $member): Collection
    {
        return $member->abstractClaims()
            ->with(['conferenceAbstract' => fn ($q) => $q->select(['id', 'conference_id', 'title', 'authors', 'status']), 'conferenceAbstract.conference'])
            ->orderByDesc('id')
            ->get();
    }

    /** The number of open claims in a conference: the chip and the conference list of the Conference tab. */
    public static function openCount(Conference $conference): int
    {
        return ConferenceAbstractClaim::query()->open()
            ->whereHas('conferenceAbstract', fn ($q) => $q->where('conference_id', $conference->id))
            ->count();
    }
}
