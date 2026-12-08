<?php

namespace App\Models;

use App\Calendar\CalendarEntry;
use App\Teaching\Lines;
use Carbon\CarbonImmutable;
use Database\Factories\SeriesLectureFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * One lecture date of a series (R3-11). `starts_at` is stored in UTC and shown in the series' time
 * zone. Dates and topics only: the public_* columns stay empty until R3-21.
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

    /** @return BelongsTo<TeachingUnit, $this> */
    public function teachingUnit(): BelongsTo
    {
        return $this->belongsTo(TeachingUnit::class);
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
