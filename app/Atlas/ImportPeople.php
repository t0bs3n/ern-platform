<?php

namespace App\Atlas;

use App\Models\Researcher;

/**
 * Brings the people of the literature database in (R9-09). plan() only reads, write() only writes, so the trial run and
 * the import decide the same.
 *
 * Whoever objected stays away: found by id or ORCID the row stays as it is, and a new person whose name could be theirs
 * is held until somebody has looked. The rows with an objection come first, wherever they stand in the file.
 */
final class ImportPeople
{
    private const CHUNK = 200;

    /** The rows of the file that are being written, for the message when the database refuses them. */
    public string $at = '';

    /**
     * @param  array<int, array{person: string, name: string, family_name: string, institution: ?string, orcid: ?string, objected: bool}>  $rows
     * @return array{problems: array<int, string>, new: array<int, array<string, mixed>>, known: array<int, int>, objectors: list<Researcher>, counts: array<string, int>, foreign: list<int>, fits: int}
     */
    public function plan(array $rows): array
    {
        $columns = ['id', 'literature_key', 'name', 'family_name', 'institution', 'orcid', 'state', 'objected_at', 'released_at'];
        $have = Researcher::query()->orderBy('id')->get($columns)->keyBy('id');
        $byKey = $have->whereNotNull('literature_key')->mapWithKeys(fn (Researcher $p) => ['k'.$p->literature_key => $p->id])->all();
        $byOrcid = $have->whereNotNull('orcid')->mapWithKeys(fn (Researcher $p) => [$p->orcid => $p->id])->all();

        $problems = [];
        $known = [];
        $new = [];
        foreach ($rows as $number => $row) {
            $key = $byKey['k'.$row['person']] ?? null;
            $orcid = $row['orcid'] === null ? null : ($byOrcid[$row['orcid']] ?? null);
            if ($key !== null && $orcid !== null && $key !== $orcid) {
                $problems[$number] = 'id and ORCID belong to two people';
            } elseif (($id = $key ?? $orcid) === null) {
                $new[$number] = $row;
            } elseif (in_array($id, $known, true)) {
                $problems[$number] = 'two rows are one person';
            } else {
                $known[$number] = $id;
            }
        }

        // Everybody a new name is compared with: who objected already, and who objects in this file. Somebody known can
        // have another name in the file (a marriage, a double name), so both names count.
        $objectors = $have->filter(fn (Researcher $p) => self::objected($p))->values()->all();
        $fresh = [];
        foreach ($rows as $number => $row) {
            $stored = isset($known[$number]) ? $have[$known[$number]] : null;
            if ($stored !== null && self::objected($stored)) {
                $objectors[] = self::person($row)->forceFill(['objected_at' => $stored->objected_at]);
            } elseif ($row['objected']) {
                array_push($fresh, self::person($row), ...array_filter([$stored]));
            }
        }
        $objectors = [...$objectors, ...$fresh];

        $counts = ['new' => 0, 'held' => 0, 'objected' => 0, 'updated' => 0, 'unchanged' => 0, 'held_again' => 0];
        foreach ($new as $number => $row) {
            $state = $row['objected'] ? Researcher::OBJECTED : (self::fits(self::person($row), $objectors) ? Researcher::HELD : Researcher::SHOWN);
            $new[$number]['state'] = $state;
            $counts[[Researcher::OBJECTED => 'objected', Researcher::HELD => 'held', Researcher::SHOWN => 'new'][$state]]++;
        }
        $foreign = [];
        foreach ($known as $number => $id) {
            [$changes, $objects, $isForeign] = self::changes($have[$id], $rows[$number]);
            if ($isForeign) {
                $foreign[] = $number;
            }
            $counts[$objects ? 'objected' : ($changes !== [] ? 'updated' : 'unchanged')]++;
            if (! $objects && self::nowFits($have[$id], $changes, $objectors)) {
                $counts['held_again']++;
            }
        }

        // Only new objections: an old one was looked at when it came in. The number is for the Database Lead.
        $own = array_flip(array_intersect_key($known, array_filter($rows, fn (array $row) => $row['objected'])));
        $fits = $fresh === [] ? 0 : $have->filter(fn (Researcher $p) => $p->state === Researcher::SHOWN && ! isset($own[$p->id]) && self::fits($p, $fresh))->count();

        return ['problems' => $problems, 'new' => $new, 'known' => $known, 'objectors' => $objectors, 'counts' => $counts, 'foreign' => $foreign, 'fits' => $fits, 'rows' => $rows];
    }

    /**
     * Which row leads to which person, and how each new person comes in, for the note of the trial run (R1-93).
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    public function decided(array $plan): array
    {
        return ['known' => $plan['known'], 'new' => array_map(fn (array $row) => $row['state'], $plan['new'])];
    }

    /**
     * Inside a transaction.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, int> what was written
     */
    public function write(array $plan): array
    {
        $counts = ['new' => 0, 'held' => 0, 'objected' => 0, 'updated' => 0, 'unchanged' => 0, 'held_again' => 0];

        // Known people, always by id, and read again under the lock: somebody may have objected since the plan.
        $rowOf = array_flip($plan['known']);
        ksort($rowOf);
        $objecting = [];
        $renamed = [];
        foreach (array_chunk($rowOf, self::CHUNK, true) as $chunk) {
            $this->at($chunk);
            foreach (Researcher::query()->whereKey(array_keys($chunk))->orderBy('id')->lockForUpdate()->get() as $person) {
                [$changes, $objects] = self::changes($person, $plan['rows'][$chunk[$person->id]]);
                if (! $objects && (isset($changes['name']) || isset($changes['family_name']))) {
                    $renamed[$person->id] = [clone $person, $changes];
                }
                if ($changes !== []) {
                    $person->forceFill($changes)->save();
                }
                if ($objects) {
                    $objecting[$rowOf[$person->id]] = $person;
                }
                $counts[$objects ? 'objected' : ($changes !== [] ? 'updated' : 'unchanged')]++;
            }
        }

        // Somebody who objected on the website while this ran is in no plan yet, also when the file has a row for them.
        // Only a locking read sees them.
        $seen = array_flip(array_filter(array_map(fn (Researcher $p) => self::objected($p) ? $p->id : null, $plan['objectors'])));
        $late = Researcher::query()->where('state', Researcher::OBJECTED)->orderBy('id')->lockForUpdate()->get(['id', 'name', 'family_name', 'objected_at'])
            ->concat($objecting)->reject(fn (Researcher $p) => isset($seen[$p->id]))->values()->all();

        // A known person whose name in this file fits somebody who objected (R1-83): the same person may be in the data twice.
        $all = [...$plan['objectors'], ...$late];
        foreach ($renamed as $id => [$before, $changes]) {
            if (self::nowFits($before, $changes, $all)) {
                $this->at([$rowOf[$id]]);
                Researcher::query()->whereKey($id)->firstOrFail()->forceFill(['state' => Researcher::HELD])->save();
                $counts['held_again']++;
            }
        }

        $slugs = array_flip(Researcher::query()->pluck('slug')->all());
        foreach (array_chunk($plan['new'], self::CHUNK, true) as $chunk) {
            $this->at(array_keys($chunk));
            $insert = [];
            foreach ($chunk as $row) {
                $state = $row['state'] === Researcher::SHOWN && $late !== [] && self::fits(self::person($row), $late) ? Researcher::HELD : $row['state'];
                $objected = $state === Researcher::OBJECTED;
                $person = self::person($row)->forceFill([
                    'state' => $state, 'objected_at' => $objected ? now() : null, 'institution' => $objected ? null : $row['institution'],
                    'slug' => Researcher::firstFree(Researcher::slugBase($row['name']), fn (string $slug) => isset($slugs[$slug])),
                ]);
                $person->prepare();
                $person->updateTimestamps();
                $slugs[$person->slug] = true;
                $insert[] = $person->getAttributes();
                $counts[[Researcher::OBJECTED => 'objected', Researcher::HELD => 'held', Researcher::SHOWN => 'new'][$state]]++;
            }
            // Whoever comes in as objected needs no line in the record of R9-14: a backup holds either this row, objected, or none.
            Researcher::query()->insert($insert);
        }

        // Last, because an objection closes the files of the atlas (R9-15): whoever hides an abstract meanwhile would wait
        // until this import has ended.
        foreach ($objecting as $row => $person) {
            $this->at([$row]);
            Objection::store($person);
        }
        if ($counts['held_again'] > 0) {
            // Shown until now: the files must not name them any longer.
            BuildStatus::close();
        }

        return $counts;
    }

    /**
     * What a row of the file changes in a known person.
     *
     * @param  array<string, mixed>  $row
     * @return array{array<string, mixed>, bool, bool} the changes, whether the person objects now, and whether the row looks like somebody else
     */
    private static function changes(Researcher $person, array $row): array
    {
        $changes = [];
        // Found by the ORCID: from now on the works file names them by this id.
        if ($person->literature_key !== $row['person']) {
            $changes['literature_key'] = $row['person'];
        }
        if ($person->orcid === null && $row['orcid'] !== null) {
            $changes['orcid'] = $row['orcid'];
        }
        if (self::objected($person)) {
            return [$changes, false, false];
        }

        $foreign = ($person->orcid !== null && $row['orcid'] !== null && $person->orcid !== $row['orcid'])
            || PersonMatch::compare((new Researcher)->forceFill(['name' => $person->name, 'family_name' => $person->family_name]),
                (new Researcher)->forceFill(['name' => $row['name'], 'family_name' => $row['family_name']])) === PersonMatch::DIFFERENT;
        if ($foreign) {
            // The ORCID of somebody else must not stick to this person.
            unset($changes['orcid']);
        } elseif (! $row['objected']) {
            foreach (['name', 'family_name', 'institution'] as $field) {
                // An institution that the file does not know empties nothing.
                if ($row[$field] !== null && $person->{$field} !== $row[$field]) {
                    $changes[$field] = $row[$field];
                }
            }
        }

        return [$changes, $row['objected'], $foreign];
    }

    private static function objected(Researcher $person): bool
    {
        return $person->state === Researcher::OBJECTED || $person->objected_at !== null;
    }

    /**
     * True when a shown person gets a name that fits somebody who objected. The name of before may have fitted too ("A. Example"
     * becomes "Alex Example", R1-84): it counts only for whoever was released by hand after that objection.
     *
     * @param  array<string, mixed>  $changes
     * @param  list<Researcher>  $objectors
     */
    private static function nowFits(Researcher $person, array $changes, array $objectors): bool
    {
        if ($person->state !== Researcher::SHOWN || ! (isset($changes['name']) || isset($changes['family_name']))) {
            return false;
        }
        $after = (new Researcher)->forceFill(array_intersect_key($changes, ['name' => 1, 'family_name' => 1, 'orcid' => 1]) + ['name' => $person->name, 'family_name' => $person->family_name, 'orcid' => $person->orcid]);

        return self::fits($after, array_values(array_filter($objectors, fn (Researcher $one) => ! self::releasedFrom($person, $one) || ! self::fits($person, [$one]))));
    }

    /** Has somebody decided by hand, after this objection, that the person is another one? In the same second nobody knows, so no. */
    private static function releasedFrom(Researcher $person, Researcher $objector): bool
    {
        return $person->released_at !== null && $objector->objected_at !== null && $person->released_at->gt($objector->objected_at);
    }

    /** @param  list<Researcher>  $objectors */
    private static function fits(Researcher $person, array $objectors): bool
    {
        foreach ($objectors as $objector) {
            if (PersonMatch::compare($person, $objector) !== PersonMatch::DIFFERENT) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $row */
    private static function person(array $row): Researcher
    {
        return (new Researcher)->forceFill(['name' => $row['name'], 'family_name' => $row['family_name'], 'literature_key' => $row['person'], 'orcid' => $row['orcid']]);
    }

    /** @param  array<int, int>  $rows */
    private function at(array $rows): void
    {
        $this->at = min($rows).' to '.max($rows);
    }
}
