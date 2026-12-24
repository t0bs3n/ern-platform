<?php

namespace App\Atlas;

use App\Database\ApaAuthors;
use App\Models\Researcher;
use App\Models\WorkCountry;
use App\Models\WorkTheme;
use App\Models\WorkTopic;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * What a publication and an ERN abstract have in common in the atlas (R9-03): topics, themes, countries and a method,
 * and the people who wrote it (R9-08).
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
            $people = DB::table('work_researchers')->where('work_type', $work->getMorphClass())->where('work_id', $work->getKey());
            self::noteLostWork((clone $people)->pluck('researcher_id')->all());
            $people->delete();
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

    /**
     * The people of this work in their order. This includes people who are held: a public page or file never reads it
     * directly, it asks App\Atlas\People who is public.
     *
     * @return MorphToMany<Researcher, $this>
     */
    public function researchers(): MorphToMany
    {
        return $this->morphToMany(Researcher::class, 'work', 'work_researchers')->withPivot('position')->orderByPivot('position');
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

    /**
     * The only way to connect people with a work. Somebody who objected is refused, always. The author line of the work
     * is not touched: citations never come from here.
     *
     * @param  array<mixed>  $ids  Researcher ids in their order. Not every author has one, so this is no place in the author line.
     */
    public function setPeople(array $ids): void
    {
        if (! $this->exists) {
            throw new LogicException('Save the work first.');
        }
        foreach ($ids as $id) {
            if (! is_int($id)) {
                throw new InvalidArgumentException('A person is named by a number.');
            }
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > ApaAuthors::MAX_AUTHORS) {
            throw new InvalidArgumentException('At most '.ApaAuthors::MAX_AUTHORS.' people per work.');
        }

        $work = ['work_type' => $this->getMorphClass(), 'work_id' => $this->getKey()];
        DB::transaction(function () use ($ids, $work): void {
            // First the people, new and leaving ones together and always by id, then their rows: an objection takes the
            // locks in the same order. So it comes either before (refused here) or after (removes the row).
            $before = DB::table('work_researchers')->where($work)->pluck('researcher_id')->all();
            $people = Researcher::query()->whereKey(array_unique([...$ids, ...$before]))->orderBy('id')->lockForUpdate()->get(['id', 'state', 'objected_at'])->keyBy('id');
            foreach ($ids as $id) {
                $person = $people->get($id) ?? throw new InvalidArgumentException('A person does not exist.');
                if ($person->state === Researcher::OBJECTED || $person->objected_at !== null) {
                    throw new InvalidArgumentException('A person does not want to be listed.');
                }
            }

            // Read under a lock: an earlier read of the same transaction can be old.
            $have = DB::table('work_researchers')->where($work)->lockForUpdate()->pluck('position', 'researcher_id')->map(fn ($position) => (int) $position)->all();
            $lost = array_values(array_diff(array_keys($have), $ids));
            if ($lost !== []) {
                self::noteLostWork($lost);
                DB::table('work_researchers')->where($work)->whereIn('researcher_id', $lost)->delete();
            }
            $new = [];
            foreach ($ids as $index => $id) {
                if (! array_key_exists($id, $have)) {
                    $new[] = $work + ['researcher_id' => $id, 'position' => $index + 1];
                } elseif ($have[$id] !== $index + 1) {
                    DB::table('work_researchers')->where($work)->where('researcher_id', $id)->update(['position' => $index + 1]);
                }
            }
            DB::table('work_researchers')->insert($new);
        }, 3);
        $this->unsetRelation('researchers');
    }

    /**
     * A person who lost a work: if it was the last one, the 90 days until the clean-up count from now.
     *
     * @param  array<mixed>  $ids
     */
    private static function noteLostWork(array $ids): void
    {
        if ($ids !== []) {
            Researcher::query()->whereKey($ids)->update(['updated_at' => now()]);
        }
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
