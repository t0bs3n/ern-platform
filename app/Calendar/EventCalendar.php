<?php

namespace App\Calendar;

use App\Models\Conference;
use App\Models\Event;
use App\Models\SeriesLecture;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Events and deadlines in one list (R1-08): the events editors add, plus the days and
 * key dates of upcoming conferences, and the lectures of published series, which appear automatically.
 */
final class EventCalendar
{
    /**
     * Every entry that is not over yet, in order.
     *
     * @return Collection<int, CalendarEntry>
     */
    public function upcoming(?string $kind = null): Collection
    {
        $now = CarbonImmutable::now();

        // Only events that can still be coming are read, not every event ever entered. Two days of
        // margin cover the time zones; events that started earlier but end later come with ends_at.
        return $this->all($now->subDays(2))
            ->filter(fn (CalendarEntry $entry) => $entry->endsAt()->greaterThanOrEqualTo($now))
            ->when($kind !== null, fn (Collection $entries) => $entries->filter(fn (CalendarEntry $entry) => $entry->kind === $kind))
            ->values();
    }

    /**
     * Every entry, past ones included, in order.
     *
     * @return Collection<int, CalendarEntry>
     */
    public function all(?CarbonImmutable $from = null): Collection
    {
        return $this->fromEvents($from)
            ->concat($this->fromConferences())
            ->concat($this->fromLectures($from))
            // By the moment each entry begins. An all-day entry begins at midnight in its own zone.
            ->sortBy(fn (CalendarEntry $entry) => [$entry->start->getTimestamp(), $entry->title])
            ->values();
    }

    /** @return Collection<int, CalendarEntry> */
    private function fromEvents(?CarbonImmutable $from = null): Collection
    {
        return Event::query()
            ->when($from !== null, fn ($query) => $query->where(fn ($q) => $q->where('date', '>=', $from->toDateString())->orWhere('ends_at', '>=', $from)))
            ->get()->map(function (Event $event) {
                $allDay = $event->all_day || $event->starts_at === null;

                return new CalendarEntry(
                    uid: 'event-'.$event->id,
                    title: $event->title,
                    kind: $event->kind,
                    allDay: $allDay,
                    start: $allDay ? CarbonImmutable::parse($event->date->format('Y-m-d'), $event->timezone) : $event->starts_at->utc(),
                    end: $allDay ? null : $event->ends_at?->utc(),
                    timezone: $event->timezone,
                    place: $event->place,
                    link: $event->link,
                );
            });
    }

    /**
     * The lectures of published series (R3-13). A draft series never appears.
     *
     * @return Collection<int, CalendarEntry>
     */
    private function fromLectures(?CarbonImmutable $from = null): Collection
    {
        return SeriesLecture::query()->ofPublishedSeries()->with('series')
            ->when($from !== null, fn ($query) => $query->where('starts_at', '>=', $from))
            ->get()->map(fn (SeriesLecture $lecture) => $lecture->calendarEntry());
    }

    /** @return Collection<int, CalendarEntry> */
    private function fromConferences(): Collection
    {
        $timezone = (string) config('ern.event_timezone', 'Europe/Berlin');

        return Conference::upcoming()->get()->flatMap(function (Conference $conference) use ($timezone) {
            $link = route('conferences.show', $conference);
            $place = $conference->place;

            $entries = $conference->keyDates()->map(fn (array $date, int $n) => new CalendarEntry(
                uid: 'conference-'.$conference->slug.'-date-'.($n + 1),
                title: $conference->name.': '.Str::lcfirst($date['label']),
                kind: 'Deadline',
                allDay: true,
                start: CarbonImmutable::parse($date['date']->format('Y-m-d'), $timezone),
                end: null,
                timezone: $timezone,
                place: null,
                link: $link,
            ));

            return $entries->push(new CalendarEntry(
                uid: 'conference-'.$conference->slug,
                title: $conference->name.': '.$conference->theme,
                kind: 'Conference',
                allDay: true,
                start: CarbonImmutable::parse($conference->start_date->format('Y-m-d'), $timezone),
                end: CarbonImmutable::parse($conference->end_date->format('Y-m-d'), $timezone),
                timezone: $timezone,
                place: $place,
                link: $link,
            ));
        });
    }
}
