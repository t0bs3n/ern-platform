<?php

namespace App\Assembly;

use App\Members\MailingRecipients;
use App\Members\MembershipKind;
use App\Models\Assembly;
use App\Models\TeamMember;

/**
 * The topics of a vote (R8-12, statutes § 13 (5), § 15 (5)). The majority follows the topic and is never typed: three quarters of
 * the votes cast for the statutes, the dissolution, a merger or split and the legal form, more than half for the rest. A change of
 * purpose has no topic: it needs the consent of all members in writing and the platform cannot record it.
 */
enum VoteTopic: string
{
    case General = 'general';
    case Discharge = 'discharge';
    case Statutes = 'statutes';
    case Dissolution = 'dissolution';
    case Merger = 'merger';
    case LegalForm = 'legal_form';
    case Expulsion = 'expulsion';
    case Honorary = 'honorary';
    case MakeOrdinary = 'make_ordinary';
    case Election = 'election';

    public const SIMPLE = 'simple';

    public const THREE_QUARTERS = 'three_quarters';

    public const NOT_NAMED = 'The agenda does not name this topic, so the assembly cannot decide on it (statutes § 13 (5)).';

    public const ONLY_EXTRAORDINARY = 'Only an extraordinary member can be made ordinary.';

    public const NOT_A_MEMBER = 'Choose a current member.';

    public function label(): string
    {
        return match ($this) {
            self::General => 'General',
            self::Discharge => 'Discharge of the board',
            self::Statutes => 'Change of the statutes',
            self::Dissolution => 'Dissolution',
            self::Merger => 'Merger or split',
            self::LegalForm => 'Change of the legal form',
            self::Expulsion => 'Expulsion of a member',
            self::Honorary => 'Honorary membership',
            self::MakeOrdinary => 'Making an extraordinary member ordinary',
            self::Election => 'Election',
        };
    }

    public function majority(): string
    {
        return $this->agendaBox() !== null ? self::THREE_QUARTERS : self::SIMPLE;
    }

    /** The topics that name a member: the vote is about that member, who is left out of it by itself. */
    public function needsSubject(): bool
    {
        return in_array($this, [self::Expulsion, self::Honorary, self::MakeOrdinary], true);
    }

    /** The topic whose vote leaves out the board in office when it opens (R8-36, statutes § 13 (3)). */
    public function leavesOutBoard(): bool
    {
        return $this === self::Discharge;
    }

    /**
     * The accounts linked to a board entry in office today. Board entries without an account are not here.
     *
     * @return list<int>
     */
    public static function boardAccountIds(): array
    {
        return TeamMember::query()->currentBoard(TeamMember::today())->whereNotNull('user_id')->pluck('user_id')
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** The box "The agenda names" that must be ticked before this topic can be decided, or null. */
    public function agendaBox(): ?string
    {
        return match ($this) {
            self::Statutes => 'names_statutes',
            self::Dissolution => 'names_dissolution',
            self::Merger => 'names_merger',
            self::LegalForm => 'names_legal_form',
            default => null,
        };
    }

    public function namedBy(Assembly $assembly): bool
    {
        $box = $this->agendaBox();

        return $box === null || (bool) $assembly->{$box};
    }

    /**
     * The topics the question form offers: never the election, and the three-quarter topics only when the agenda names them.
     *
     * @return list<self>
     */
    public static function offeredFor(Assembly $assembly): array
    {
        return array_values(array_filter(self::cases(), fn (self $topic) => $topic !== self::Election && $topic->namedBy($assembly)));
    }

    /** @return list<string> Every topic a question can have, whatever the agenda says (for the first check of a form). */
    public static function questionValues(): array
    {
        return array_map(fn (self $topic) => $topic->value, array_values(array_filter(self::cases(), fn (self $topic) => $topic !== self::Election)));
    }

    /** The words of the refusal when this member cannot be the subject of this topic now, or null. Read from the account at this moment. */
    public function subjectError(int $memberId): ?string
    {
        $member = (new MailingRecipients)->query()->whereKey($memberId)->first();
        if ($member === null) {
            return self::NOT_A_MEMBER;
        }
        if ($this === self::MakeOrdinary && $member->membership_kind !== MembershipKind::Extraordinary) {
            return self::ONLY_EXTRAORDINARY;
        }

        return null;
    }

    public static function fromVote(?string $value): ?self
    {
        return $value === null ? null : self::tryFrom($value);
    }
}
