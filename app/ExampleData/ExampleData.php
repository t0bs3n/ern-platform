<?php

namespace App\ExampleData;

use App\Atlas\BuildStatus;
use App\Conference\BookPdf;
use App\Conference\SponsorLogo;
use App\Members\MembershipKind;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ConferenceRoom;
use App\Models\ConferenceSession;
use App\Models\ConferenceSlot;
use App\Models\ConferenceSponsor;
use App\Models\Event;
use App\Models\SystemValue;
use App\Models\TeachingUnit;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\InventedAbstracts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Invented content for the testers on staging (R1-96, docs/DECISIONS.md section 4), in four groups that are loaded and removed on their
 * own. What the button made is remembered in `system_values`: the ids and the time of loading. Removing takes a record only when its
 * id and a second mark fit and nobody changed it or added to it since, so that nothing a tester made goes with it. Whether it may run at all is decided by App\Console\Commands\ExampleData.
 */
final class ExampleData
{
    /** The groups in the order of loading, with the words of the report. */
    public const GROUPS = [
        SystemValue::EXAMPLE_CONFERENCE => 'Conference EXAMPLE26 with its abstracts and program',
        SystemValue::EXAMPLE_UNITS => 'Teaching units',
        SystemValue::EXAMPLE_EVENTS => 'Events',
        SystemValue::EXAMPLE_MEMBERS => 'Members',
    ];

    public const FREE = 'free';

    public const THERE = 'there';

    public const TAKEN = 'taken';

    private const ZONE = 'Europe/Berlin';

    /** Who has a row here stays: the votes and the attendance list of an assembly must go on fitting together, the button gives nobody a role, and the last one blocks the deletion. */
    public const MEMBER_STAYS = [
        'assembly_voters' => 'user_id', 'assembly_vote_exclusions' => 'user_id', 'assembly_attendance' => 'user_id',
        'assembly_candidates' => 'user_id', 'assembly_votes' => 'subject_user_id', 'team_members' => 'user_id',
        'user_roles' => 'user_id', 'submission_editor_conflicts' => 'user_id',
    ];

    /** Free, there already, or the place is taken by something the button did not make. */
    public function state(string $group): string
    {
        if (SystemValue::query()->whereKey($group)->exists()) {
            return self::THERE;
        }

        return $this->isTaken($group) ? self::TAKEN : self::FREE;
    }

    /** Something with the name or address of the example data is in the database, loaded by the button or left over. */
    public function isTaken(string $group): bool
    {
        return match ($group) {
            SystemValue::EXAMPLE_CONFERENCE => Conference::where('slug', ExampleContent::CONFERENCE_SLUG)->exists(),
            SystemValue::EXAMPLE_UNITS => TeachingUnit::whereIn('slug', array_column(ExampleContent::units(), 'slug'))->exists(),
            SystemValue::EXAMPLE_EVENTS => Event::whereIn('title', array_column(ExampleContent::EVENTS, 0))->exists(),
            SystemValue::EXAMPLE_MEMBERS => User::whereIn('email', $this->emails())->exists(),
        };
    }

    /** How much a group brings, for the report. */
    public function size(string $group): string
    {
        return match ($group) {
            SystemValue::EXAMPLE_CONFERENCE => ExampleContent::ABSTRACTS.' abstracts',
            SystemValue::EXAMPLE_UNITS => (string) count(ExampleContent::units()),
            SystemValue::EXAMPLE_EVENTS => (string) count(ExampleContent::EVENTS),
            SystemValue::EXAMPLE_MEMBERS => (string) count(ExampleContent::MEMBERS),
        };
    }

    /** Only for a group that is free. */
    public function load(string $group): void
    {
        $ids = match ($group) {
            SystemValue::EXAMPLE_CONFERENCE => [$this->conference()],
            SystemValue::EXAMPLE_UNITS => array_map($this->unit(...), ExampleContent::units()),
            SystemValue::EXAMPLE_EVENTS => array_map($this->event(...), ExampleContent::EVENTS),
            SystemValue::EXAMPLE_MEMBERS => array_map($this->member(...), range(1, count(ExampleContent::MEMBERS))),
        };
        SystemValue::put($group, implode(',', $ids).'@'.now()->getTimestamp());
    }

    /**
     * What removing takes and what it leaves.
     *
     * @return array{go: Collection<int, Conference|TeachingUnit|Event|User>, stay: int}
     */
    public function removable(string $group): array
    {
        [$list, $time] = explode('@', SystemValue::query()->find($group)?->value.'@');
        $ids = array_map(intval(...), explode(',', $list));
        $loaded = CarbonImmutable::createFromTimestampUTC((int) $time);
        $found = match ($group) {
            SystemValue::EXAMPLE_CONFERENCE => Conference::whereKey($ids)->where('slug', ExampleContent::CONFERENCE_SLUG)->get(),
            SystemValue::EXAMPLE_UNITS => TeachingUnit::whereKey($ids)->whereIn('slug', array_column(ExampleContent::units(), 'slug'))->get(),
            SystemValue::EXAMPLE_EVENTS => Event::whereKey($ids)->whereIn('title', array_column(ExampleContent::EVENTS, 0))->get(),
            SystemValue::EXAMPLE_MEMBERS => User::whereKey($ids)->whereIn('email', $this->emails())->get(),
        };
        $go = $found->reject(fn ($record) => match (true) {
            $record->updated_at > $loaded => true,
            $record instanceof User => $this->isNeeded($record),
            $record instanceof Conference => $this->isUsed($record, $loaded),
            $record instanceof TeachingUnit => $record->publications()->exists() || DB::table('series_lectures')->where('teaching_unit_id', $record->id)->exists(),
            default => false,
        })->values();

        return ['go' => $go, 'stay' => count(array_filter($ids)) - $go->count()];
    }

    /** @return array{gone: int, stay: int} */
    public function remove(string $group): array
    {
        ['go' => $go, 'stay' => $stay] = $this->removable($group);
        foreach ($go as $record) {
            $record instanceof Conference ? $this->removeConference($record) : $record->delete();
        }
        // What stays belongs to the testers from now on. The button no longer knows it, so a second "remove" cannot take it either.
        SystemValue::forget($group);

        return ['gone' => $go->count(), 'stay' => $stay];
    }

    /** A tester submitted to it, added or changed something in it, or an abstract belongs to somebody now. */
    private function isUsed(Conference $conference, CarbonImmutable $loaded): bool
    {
        $abstracts = $conference->abstracts()->select('id');
        $sessions = $conference->sessions()->select('id');

        return $conference->submissions()->exists()
            || $conference->abstracts()->where('updated_at', '>', $loaded)->exists()
            || $conference->sessions()->where('updated_at', '>', $loaded)->exists()
            || ConferenceSlot::query()->whereIn('conference_session_id', $sessions)->where('updated_at', '>', $loaded)->exists()
            || $conference->rooms()->where('updated_at', '>', $loaded)->exists()
            || $conference->sponsors()->where('updated_at', '>', $loaded)->exists()
            || DB::table('conference_abstract_claims')->whereIn('conference_abstract_id', $abstracts)->exists()
            || DB::table('conference_abstract_agreements')->whereIn('conference_abstract_id', $abstracts)->exists()
            || TeachingUnit::query()->whereIn('conference_abstract_id', $abstracts)->exists();
    }

    private function isNeeded(User $member): bool
    {
        foreach (self::MEMBER_STAYS as $table => $column) {
            if (DB::table($table)->where($column, $member->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** Each abstract through its model: that closes the files of the atlas that hold it. Talks go before the rooms, which they block. */
    private function removeConference(Conference $conference): void
    {
        $conference->sessions()->get()->each->delete();
        $conference->abstracts()->get()->each->delete();
        $conference->rooms()->get()->each->delete();
        $logos = $conference->sponsors()->pluck('logo_path')->filter();
        $book = $conference->book_pdf_path;
        $conference->delete();
        DB::afterCommit(function () use ($logos, $book, $conference): void {
            $logos->each(fn (string $path) => SponsorLogo::deleteFile($path, $conference->id));
            if (BookPdf::belongsTo($book, $conference->id)) {
                BookPdf::deleteFile($book);
            }
        });
    }

    private function conference(): int
    {
        $conference = (new Conference)->forceFill(ExampleContent::conference());
        $conference->save();

        foreach (ExampleContent::SPONSORS as $i => [$name, $level, $link, $agreed]) {
            (new ConferenceSponsor)->forceFill(['conference_id' => $conference->id, 'name' => $name, 'level' => $level, 'link' => $link, 'agreed_on' => $agreed, 'shown' => true, 'position' => $i])->save();
        }

        $abstracts = [];
        foreach (range(1, ExampleContent::ABSTRACTS) as $number) {
            $authors = InventedAbstracts::authors($number);
            $abstract = (new ConferenceAbstract)->forceFill([
                'conference_id' => $conference->id,
                'ref' => sprintf('%s%02d', ExampleContent::ABSTRACT_PREFIX, $number),
                'position' => $number,
                'title' => InventedAbstracts::title($number - 1).' (example)',
                'byline' => InventedAbstracts::byline($authors, InventedAbstracts::institution($number * 5)),
                'authors' => $authors,
                'sections' => InventedAbstracts::sections($number, false, false),
                'keywords' => InventedAbstracts::keywords($number),
                // No real publication is ever cited: that would show on its own page as "Cited in".
                'references' => InventedAbstracts::references($number, []),
                'format' => ExampleContent::FORMATS[$number] ?? 'talk',
                'status' => ConferenceAbstract::PUBLISHED,
            ]);
            $abstract->save();
            $abstracts[$number] = $abstract->id;
        }

        $rooms = [];
        foreach (ExampleContent::ROOMS as $i => $name) {
            $room = (new ConferenceRoom)->forceFill(['conference_id' => $conference->id, 'name' => $name, 'position' => $i]);
            $room->save();
            $rooms[] = $room->id;
        }

        foreach (ExampleContent::SESSIONS as [$date, $start, $end, $kind, $title, $content]) {
            $session = (new ConferenceSession)->forceFill(['conference_id' => $conference->id, 'title' => $title, 'kind' => $kind, 'starts_at' => $this->utc($date, $start), 'ends_at' => $this->utc($date, $end)]);
            $session->save();
            if ($content === null) {
                continue;
            }
            $slot = ['conference_session_id' => $session->id, 'conference_room_id' => $content['room'] === null ? null : $rooms[$content['room']]];
            if (isset($content['item'])) {
                (new ConferenceSlot)->forceFill($slot + ['title' => $content['item'][0], 'speaker_line' => $content['item'][1], 'starts_at' => $session->starts_at, 'ends_at' => $session->ends_at])->save();
            }
            foreach ($content['talks'] ?? [] as $i => $number) {
                $from = $this->utc($date, $start)->addMinutes($i * $content['minutes']);
                (new ConferenceSlot)->forceFill($slot + ['conference_abstract_id' => $abstracts[$number], 'starts_at' => $from, 'ends_at' => $from->addMinutes($content['minutes'])])->save();
            }
        }
        // The atlas counts the abstracts of past conferences, too.
        BuildStatus::stale();

        return $conference->id;
    }

    /** @param  array<string, string>  $content */
    private function unit(array $content): int
    {
        $unit = (new TeachingUnit)->forceFill($content + [
            // Without this permission a unit is not public. There is no recording and no speaker: nobody real gave it.
            'permission_recording' => true,
            'permissions_source' => TeachingUnit::SOURCE_PAPER,
            'permissions_at' => now(),
            'status' => TeachingUnit::READY,
            'version_minor' => 0,
            'published_at' => now(),
        ]);
        $unit->save();

        return $unit->id;
    }

    /** @param  array{string, string, int, ?string, ?string, string, ?string}  $content */
    private function event(array $content): int
    {
        [$title, $kind, $days, $start, $end, $place, $link] = $content;
        $date = CarbonImmutable::now(self::ZONE)->addDays($days)->toDateString();
        $event = (new Event)->forceFill([
            'title' => $title,
            'kind' => $kind,
            'all_day' => $start === null,
            'date' => $date,
            'starts_at' => $start === null ? null : $this->utc($date, $start),
            'ends_at' => $end === null ? null : $this->utc($date, $end),
            'timezone' => self::ZONE,
            'place' => $place,
            'link' => $link,
        ]);
        $event->save();

        return $event->id;
    }

    /** No role, a password nobody ever sees, and an address no e-mail can be sent to. */
    private function member(int $number): int
    {
        $member = (new User)->forceFill(ExampleContent::memberFields($number) + [
            'password' => Hash::make(Str::random(64)),
            'approved_at' => now(),
            'membership_kind' => ExampleContent::MEMBERS[$number - 1][6] ? MembershipKind::Ordinary : MembershipKind::Extraordinary,
        ]);
        $member->save();

        return $member->id;
    }

    /** @return list<string> */
    private function emails(): array
    {
        return array_map(ExampleContent::email(...), range(1, count(ExampleContent::MEMBERS)));
    }

    private function utc(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($date.' '.$time, self::ZONE)->utc();
    }
}
