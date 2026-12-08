<?php

namespace App\Models;

use Database\Factories\LectureSeriesFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One autumn series (R3-11, docs/DATA_MODEL.md): dates, topics, questions and call dates. No personal
 * data. Nothing is fillable: the actions of the Teaching tab set every field with forceFill().
 */
class LectureSeries extends Model
{
    /** @use HasFactory<LectureSeriesFactory> */
    use HasFactory;

    public const DRAFT = 'draft';

    public const PUBLISHED = 'published';

    public const DEFAULT_NOTE = 'Wednesdays, 16:00 (Oslo time), live on ERN Live';

    public const DEFAULT_TIMEZONE = 'Europe/Oslo';

    public const FIRST_YEAR = 2026;

    public const LAST_YEAR = 2099;

    protected $table = 'lecture_series';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'takes_proposals' => 'boolean',
            'call_closes_on' => 'immutable_date',
            'answer_by' => 'immutable_date',
            'published_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<SeriesLecture, $this> */
    public function lectures(): HasMany
    {
        return $this->hasMany(SeriesLecture::class)->orderBy('number');
    }

    /** @param  Builder<LectureSeries>  $query */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', self::PUBLISHED);
    }

    public function isPublished(): bool
    {
        return $this->status === self::PUBLISHED;
    }
}
