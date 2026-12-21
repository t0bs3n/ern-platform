<?php

namespace App\Models;

use App\Calendar\CalendarEntry;
use App\Teaching\Lines;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\SeriesLectureFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * One lecture date of a series (R3-11). `starts_at` is stored in UTC and shown in the series' time
 * zone. `proposal_id` is the draft speaker; the public_* columns hold the published copy and are written only
 * by "Publish the program" (R3-21), and cleared at once when a listed speaker withdraws or the lecture is canceled.
 */
class SeriesLecture extends Model
{
    /** @use HasFactory<SeriesLectureFactory> */
    use HasFactory;

    protected $table = 'series_lectures';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'minutes' => 'integer',
            'starts_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<LectureSeries, $this> */
    public function series(): BelongsTo
    {
        return $this->belongsTo(LectureSeries::class, 'lecture_series_id');
    }

    /** The draft speaker of this date (R3-21). @return BelongsTo<LectureProposal, $this> */
    public function proposal(): BelongsTo
    {
        return $this->belongsTo(LectureProposal::class, 'proposal_id');
    }

    /** @return BelongsTo<TeachingUnit, $this> */
    public function teachingUnit(): BelongsTo
    {
        return $this->belongsTo(TeachingUnit::class);
    }

    /**
     * Lectures of published series only: the one rule for every public list, file and overview.
     *
     * @param  Builder<SeriesLecture>  $query
     */
    public function scopeOfPublishedSeries(Builder $query): void
    {
        $query->whereHas('series', fn ($series) => $series->published());
    }

    /**
     * Lectures that have not started yet (R3-21): the only ones the draft program and publishing touch.
     *
     * @param  Builder<SeriesLecture>  $query
     */
    public function scopeAhead(Builder $query, CarbonInterface $now): void
    {
        $query->where('starts_at', '>', $now->copy()->utc()->format('Y-m-d H:i:s'));
    }

    public function hasStarted(CarbonInterface $now): bool
    {
        return $this->starts_at->lessThanOrEqualTo($now);
    }

    /**
     * The one mapping to the calendar (events list, /events.ics and the single file). The speaker is left out
     * on purpose: a downloaded file cannot be changed later. The end is the length plus 30 minutes for questions.
     * The UID is stable and is never reused.
     */
    public function calendarEntry(): CalendarEntry
    {
        return new CalendarEntry(
            uid: 'series-lecture-'.$this->id,
            title: 'Lecture '.$this->number.': '.$this->shownTitle(),
            kind: 'Lecture',
            allDay: false,
            start: $this->starts_at->utc(),
            end: $this->liveUntil()->utc(),
            timezone: $this->series->timezone,
            place: 'Live on ERN Live',
            link: route('teaching.series.lecture', [$this->series->year, $this->number]),
            file: route('teaching.series.calendar', [$this->series->year, $this->number]),
        );
    }

    /** The next lecture of a published series that has not started yet. */
    public static function nextUpcoming(CarbonInterface $now): ?self
    {
        return self::query()->ofPublishedSeries()->with('series')
            ->where('starts_at', '>', $now)
            ->orderBy('starts_at')->orderBy('id')
            ->first();
    }

    public function startsLocal(?string $zone = null): CarbonImmutable
    {
        return $this->starts_at->setTimezone($zone ?? $this->series->timezone);
    }

    /** "Wednesday 8 September 2027, 16:00 (Oslo time)" */
    public function whenText(?string $zone = null): string
    {
        $zone ??= $this->series->timezone;

        return $this->startsLocal($zone)->format('l j F Y, H:i').' ('.CalendarEntry::zoneName($zone).')';
    }

    /** @return list<string> */
    public function questionLines(): array
    {
        return Lines::split($this->questions);
    }

    /** The public title if there is one, otherwise the topic. */
    public function shownTitle(): string
    {
        return filled($this->public_title) ? (string) $this->public_title : (string) $this->topic;
    }

    /** "Wednesday 8 September 2027", the day in the series' zone. */
    public function dayText(?string $zone = null): string
    {
        return $this->startsLocal($zone)->format('l j F Y');
    }

    /** The end of the live stage: start, the length and 30 minutes more. */
    public function liveUntil(): CarbonImmutable
    {
        return $this->starts_at->addMinutes((int) $this->minutes + 30);
    }

    public function hasPublicSpeaker(): bool
    {
        return filled($this->public_speaker);
    }

    /**
     * The UTC moment of a local date and time, or null when the input is not a real local time: a time
     * that does not exist because the clocks jump forward is refused, never moved. The one conversion
     * of the series.
     */
    public static function utcFrom(string $date, string $time, string $zone): ?CarbonImmutable
    {
        try {
            $local = CarbonImmutable::createFromFormat('Y-m-d H:i', $date.' '.$time, $zone);
        } catch (Throwable) {
            return null;
        }
        if ($local === false || $local->format('Y-m-d H:i') !== $date.' '.$time) {
            return null;
        }

        return $local->utc();
    }
}
