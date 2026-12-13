<?php

namespace App\Conference;

use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A member's personal agenda of a conference (R4-14, docs/DATA_MODEL.md "conference_agenda_items"): the one place for the rules.
 * Personal data: every method works on one member's own rows, nothing is logged, and only the member sees it.
 *
 * Which slots can be in an agenda (decided by Tobi on 13 December 2026): a talk whose abstract is published, and an item
 * without an abstract (a keynote, a panel, the assembly), in a published program; never a slot of a "break" session.
 * The agenda closes 90 days after the conference's last day, because the daily job deletes its rows then.
 */
final class MemberAgenda
{
    public const LIMIT = 200;

    public const KEEP_DAYS = 90;

    /** The last day (as a date, UTC) a conference may have ended on and still keep its agenda. */
    public static function cutoffDate(): string
    {
        return now()->subDays(self::KEEP_DAYS)->toDateString();
    }

    /** True when the conference's agenda is open: not a draft, program published, last day not more than 90 days ago. */
    public static function isOpen(Conference $conference): bool
    {
        return ! $conference->isDraft()
            && $conference->programIsPublished()
            && $conference->end_date->toDateString() >= self::cutoffDate();
    }

    /**
     * The slots of this conference that can be in an agenda (an empty query when the agenda is closed).
     *
     * @return Builder<ConferenceSlot>
     */
    public static function publicSlots(Conference $conference): Builder
    {
        $query = ConferenceSlot::query();
        if (! self::isOpen($conference)) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->whereHas('session', fn (Builder $session) => $session->where('conference_id', $conference->id)->where('kind', '!=', 'break'))
            ->where(fn (Builder $slot) => $slot->whereNull('conference_abstract_id')
                ->orWhereHas('conferenceAbstract', fn (Builder $abstract) => $abstract->where('status', ConferenceAbstract::PUBLISHED)));
    }

    /** One public slot of this conference; every miss is the same 404. */
    public static function findPublicSlot(Conference $conference, int $id): ConferenceSlot
    {
        return self::publicSlots($conference)->with(['conferenceAbstract:id,title', 'room:id,name'])->whereKey($id)->firstOrFail();
    }

    /** @return 'added'|'already'|'full' */
    public static function add(User $user, Conference $conference, ConferenceSlot $slot): string
    {
        return DB::transaction(function () use ($user, $conference, $slot) {
            // One member's changes run one after the other, so the limit cannot be passed by racing.
            User::whereKey($user->id)->lockForUpdate()->first();

            if (DB::table('conference_agenda_items')->where('user_id', $user->id)->where('conference_slot_id', $slot->id)->exists()) {
                return 'already';
            }
            // Only slots the member can see count: others cannot be removed from the page.
            if (self::count($user, $conference) >= self::LIMIT) {
                return 'full';
            }
            DB::table('conference_agenda_items')->insertOrIgnore(['user_id' => $user->id, 'conference_slot_id' => $slot->id, 'created_at' => now()]);

            return 'added';
        });
    }

    /**
     * The given slot ids that are public slots of this conference, in the order given, each once. Unknown ids, ids of
     * another conference, hidden or draft abstracts and breaks are all simply missing, so a caller cannot tell them apart.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function publicIdsAmong(Conference $conference, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $found = self::publicSlots($conference)->whereIn('conference_slots.id', $ids)->pluck('conference_slots.id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_unique(array_filter($ids, fn (int $id) => in_array($id, $found, true))));
    }

    /**
     * Moves the agenda a visitor kept in the browser into a member's account (R4-15). The ids must already be public slots of
     * this conference (publicIdsAmong). One transaction, the same lock and limit as add(); a second run changes nothing.
     * The first ids in the order given are taken while there is room; the rest are refused.
     *
     * @param  list<int>  $slotIds
     * @return array{added: int, already: int, full: int, refused: list<int>}
     */
    public static function addMany(User $user, Conference $conference, array $slotIds): array
    {
        return DB::transaction(function () use ($user, $conference, $slotIds) {
            User::whereKey($user->id)->lockForUpdate()->first();

            $ids = array_values(array_unique($slotIds));
            $have = $ids === [] ? [] : DB::table('conference_agenda_items')->where('user_id', $user->id)
                ->whereIn('conference_slot_id', $ids)->pluck('conference_slot_id')->map(fn ($id) => (int) $id)->all();
            $new = array_values(array_filter($ids, fn (int $id) => ! in_array($id, $have, true)));
            $room = max(0, self::LIMIT - self::count($user, $conference));
            $take = array_slice($new, 0, $room);
            $refused = array_slice($new, $room);

            if ($take !== []) {
                $now = now();
                DB::table('conference_agenda_items')->insertOrIgnore(array_map(
                    fn (int $id) => ['user_id' => $user->id, 'conference_slot_id' => $id, 'created_at' => $now],
                    $take,
                ));
            }

            return ['added' => count($take), 'already' => count($have), 'full' => count($refused), 'refused' => $refused];
        });
    }

    public static function remove(User $user, ConferenceSlot $slot): void
    {
        DB::table('conference_agenda_items')->where('user_id', $user->id)->where('conference_slot_id', $slot->id)->delete();
    }

    /**
     * The ids of the member's agenda slots of this conference (public ones only), as id => true.
     *
     * @return array<int, true>
     */
    public static function ids(User $user, Conference $conference): array
    {
        $ids = DB::table('conference_agenda_items')->where('user_id', $user->id)
            ->whereIn('conference_slot_id', self::publicSlots($conference)->select('conference_slots.id'))
            ->pluck('conference_slot_id');

        return $ids->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }

    public static function count(User $user, Conference $conference): int
    {
        return DB::table('conference_agenda_items')->where('user_id', $user->id)
            ->whereIn('conference_slot_id', self::publicSlots($conference)->select('conference_slots.id'))
            ->count();
    }

    /**
     * The member's agenda slots of this conference by start, with the abstract title and the room.
     *
     * @return Collection<int, ConferenceSlot>
     */
    public static function slots(User $user, Conference $conference): Collection
    {
        return self::publicSlots($conference)
            ->whereIn('conference_slots.id', DB::table('conference_agenda_items')->where('user_id', $user->id)->select('conference_slot_id'))
            ->with(['conferenceAbstract:id,title', 'room:id,name'])
            ->orderBy('starts_at')->orderBy('conference_slots.id')
            ->get();
    }

    /**
     * Every pair of slots that overlap, among those that start on the given day in the conference's zone. A slot that
     * ends when the next one starts does not overlap it; the room does not matter. Each pair once, ordered by start, then id.
     *
     * @param  Collection<int, ConferenceSlot>  $slots
     * @return list<array{0: ConferenceSlot, 1: ConferenceSlot}>
     */
    public static function clashes(Collection $slots, Conference $conference, string $day): array
    {
        $ofDay = $slots
            ->filter(fn (ConferenceSlot $slot) => $slot->startsIn($conference->timezone)->toDateString() === $day)
            ->sort(fn (ConferenceSlot $a, ConferenceSlot $b) => [$a->starts_at->getTimestamp(), $a->id] <=> [$b->starts_at->getTimestamp(), $b->id])
            ->values();

        $pairs = [];
        for ($i = 0; $i < $ofDay->count(); $i++) {
            for ($j = $i + 1; $j < $ofDay->count(); $j++) {
                $a = $ofDay[$i];
                $b = $ofDay[$j];
                if ($a->starts_at < $b->ends_at && $b->starts_at < $a->ends_at) {
                    $pairs[] = [$a, $b];
                }
            }
        }

        return $pairs;
    }

    /**
     * The member's own rows of all conferences for "Download my data", also of slots that are no longer public:
     * it is the member's own data. Never an id, never the room.
     *
     * @return list<array{conference: ?string, title: string, starts_at: ?string, added_at: ?string}>
     */
    public static function forDownload(User $user): array
    {
        $rows = DB::table('conference_agenda_items')->where('user_id', $user->id)->get(['conference_slot_id', 'created_at']);
        $added = $rows->pluck('created_at', 'conference_slot_id');
        $slots = ConferenceSlot::query()->whereIn('id', $rows->pluck('conference_slot_id'))
            ->with(['conferenceAbstract:id,title', 'session:id,conference_id'])->get();
        $conferences = Conference::query()->whereIn('id', $slots->map(fn (ConferenceSlot $slot) => $slot->session->conference_id)->unique())->get()->keyBy('id');

        $utc = fn ($value) => $value === null ? null : Carbon::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');

        return $slots
            ->sortBy(fn (ConferenceSlot $slot) => [
                $conferences[$slot->session->conference_id]?->start_date?->toDateString() ?? '',
                $slot->starts_at->getTimestamp(),
                $slot->id,
            ])
            ->map(fn (ConferenceSlot $slot) => [
                'conference' => $conferences[$slot->session->conference_id]?->name,
                'title' => $slot->label(),
                'starts_at' => $utc($slot->starts_at),
                'added_at' => $utc($added[$slot->id] ?? null),
            ])
            ->values()->all();
    }

    /**
     * The conference the member overview tile counts: the featured one when its agenda is open, else the newest conference
     * (upcoming or past, never a draft) with a published program whose agenda is open.
     */
    public static function overviewTarget(): ?Conference
    {
        $featured = Conference::featured();
        if ($featured !== null && self::isOpen($featured)) {
            return $featured;
        }
        $candidates = Conference::query()->whereIn('status', [Conference::UPCOMING, Conference::PAST])
            ->whereNotNull('program_published_at')->orderByDesc('start_date')->orderByDesc('id')->get();

        return $candidates->first(fn (Conference $conference) => self::isOpen($conference));
    }

    /** Deletes the rows of conferences whose last day is more than 90 days ago. Returns the number of rows. */
    public static function deleteOld(): int
    {
        $old = ConferenceSlot::query()->whereHas('session', fn (Builder $session) => $session
            ->whereHas('conference', fn (Builder $conference) => $conference->whereDate('end_date', '<', self::cutoffDate())))
            ->select('conference_slots.id');

        return DB::table('conference_agenda_items')->whereIn('conference_slot_id', $old)->delete();
    }

    /** Used by ConferenceSession (kind "break") so the rule has one name. */
    public static function isBreak(ConferenceSession $session): bool
    {
        return $session->kind === 'break';
    }
}
