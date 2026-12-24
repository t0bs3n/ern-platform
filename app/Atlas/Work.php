<?php

namespace App\Atlas;

use App\Models\WorkCountry;
use App\Models\WorkTheme;
use App\Models\WorkTopic;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * What a publication and an ERN abstract have in common in the atlas (R9-03): topics, themes, countries and a method.
 *
 * The rows name their work by type and id. The type is `publication` or `abstract` (the morph map in AppServiceProvider),
 * never a class name. Mind the word: `abstract` is here an ERN conference abstract. It is also a kind of publication
 * (Publication::TYPES) and the name of a text column.
 *
 * The setters check everything first and write nothing when something is wrong. They do not lock and leave `updated_at`
 * alone: the caller holds the lock on the work.
 */
trait Work
{
    protected static function bootWork(): void
    {
        static::deleting(function (self $work): void {
            foreach (['work_topics', 'work_themes', 'work_countries'] as $table) {
                DB::table($table)->where('work_type', $work->getMorphClass())->where('work_id', $work->getKey())->delete();
            }
        });
    }

    /** @return MorphMany<WorkTopic, $this> */
    public function workTopics(): MorphMany
    {
        return $this->morphMany(WorkTopic::class, 'work');
    }

    /** @return MorphMany<WorkTheme, $this> */
    public function workThemes(): MorphMany
    {
        return $this->morphMany(WorkTheme::class, 'work');
    }

    /** @return MorphMany<WorkCountry, $this> */
    public function workCountries(): MorphMany
    {
        return $this->morphMany(WorkCountry::class, 'work');
    }

    /** @return list<string> In the order of the fixed list. A stored key that is not in the list is left out. */
    public function topicKeys(): array
    {
        return array_values(array_intersect(Topics::keys(), $this->workTopics->pluck('topic')->all()));
    }

    /** @return list<string> */
    public function themeKeys(): array
    {
        return array_values(array_intersect(Topics::themeKeys(), $this->workThemes->pluck('theme')->all()));
    }

    /** @return list<string> */
    public function countryCodes(): array
    {
        return array_values(array_intersect(Countries::codes(), $this->workCountries->pluck('country')->all()));
    }

    /** @param  array<mixed>  $keys */
    public function setTopics(array $keys): void
    {
        $this->replaceWorkRows('work_topics', 'topic', $keys, Topics::keys(), Topics::MAX_PER_WORK);
        $this->unsetRelation('workTopics');
    }

    /** @param  array<mixed>  $keys */
    public function setThemes(array $keys): void
    {
        $this->replaceWorkRows('work_themes', 'theme', $keys, Topics::themeKeys(), Topics::MAX_THEMES_PER_WORK);
        $this->unsetRelation('workThemes');
    }

    /** @param  array<mixed>  $codes */
    public function setCountries(array $codes): void
    {
        $this->replaceWorkRows('work_countries', 'country', $codes, Countries::codes(), Countries::MAX_PER_WORK);
        $this->unsetRelation('workCountries');
    }

    /** Sets the method and does not save. Null: not known. */
    public function setMethod(?string $key): void
    {
        if ($key !== null && ! Methods::exists($key)) {
            throw new InvalidArgumentException('This method is not in the list.');
        }
        $this->setAttribute('method', $key);
    }

    /**
     * @param  array<mixed>  $values
     * @param  list<string>  $allowed
     */
    private function replaceWorkRows(string $table, string $column, array $values, array $allowed, int $max): void
    {
        if (! $this->exists) {
            throw new LogicException('Save the work first.');
        }
        // Compared in PHP, letter for letter: the database of the server does not tell capitals and accents apart.
        foreach ($values as $value) {
            if (! is_string($value) || ! in_array($value, $allowed, true)) {
                throw new InvalidArgumentException('A '.$column.' is not in the list.');
            }
        }
        $values = array_values(array_unique($values));
        if (count($values) > $max) {
            throw new InvalidArgumentException('At most '.$max.' per work ('.$column.').');
        }

        $work = ['work_type' => $this->getMorphClass(), 'work_id' => $this->getKey()];
        DB::transaction(function () use ($table, $column, $values, $work): void {
            DB::table($table)->where($work)->whereNotIn($column, $values)->delete();
            $have = DB::table($table)->where($work)->pluck($column)->all();
            DB::table($table)->insert(array_map(fn (string $value) => $work + [$column => $value], array_values(array_diff($values, $have))));
        });
    }
}
