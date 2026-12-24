<?php

namespace App\Atlas;

use App\Models\DatabaseLog;
use App\Models\Researcher;
use App\Teaching\ReapplyWithdrawals;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Takes everybody out of the atlas again who objected after the backup (R9-14, following R6-10). The backup has the older state, so the
 * person would be named again.
 *
 * A line counts when it lies at or after the backup time minus the margin of the other records. A person is recognized by the id and
 * the creation time only, never by the name. One line with `objected` is enough, whatever came after it, because an objection cannot be
 * undone. A line with `shown` never shows anybody: it is only counted, and the Database Lead decides again. Nothing is written to the record.
 */
final class ReapplyObjections
{
    /**
     * @param  list<array{time: int, id: int, created: int, word: string}>  $entries  in record order
     * @return array{objected: int, missing: int, undecided: int} taken out again, objected but not in this backup, to be checked again
     */
    public function __invoke(array $entries, CarbonInterface $backupTime): array
    {
        $from = CarbonImmutable::instance($backupTime)->subMinutes(ReapplyWithdrawals::MARGIN_MINUTES)->getTimestamp();

        $groups = [];
        foreach ($entries as $entry) {
            if ($entry['time'] >= $from) {
                $group = &$groups[$entry['id'].'-'.$entry['created']];
                $group ??= ['id' => $entry['id'], 'created' => $entry['created'], 'objected' => null];
                if ($entry['word'] === 'objected') {
                    $group['objected'] = min($group['objected'] ?? $entry['time'], $entry['time']);
                }
                unset($group);
            }
        }

        $counts = ['objected' => 0, 'missing' => 0, 'undecided' => 0];
        foreach ($groups as $group) {
            $what = DB::transaction(function () use ($group): ?string {
                $person = Researcher::query()->whereKey($group['id'])->lockForUpdate()->first();
                $found = $person !== null && Objection::createdAt($person) === $group['created'];
                if ($group['objected'] === null) {
                    return $found && $person->state === Researcher::HELD ? 'undecided' : null;
                }
                if (! $found) {
                    return 'missing';
                }
                if (PeopleDesk::objected($person)) {
                    return null;
                }
                $works = DB::table('work_researchers')->where('researcher_id', $person->id)->count();
                Objection::store($person, CarbonImmutable::createFromTimestampUTC($group['objected']));
                DatabaseLog::write(DatabaseLog::PERSON_OBJECTED, null, detail: 'person '.$person->id.', '.PeopleDesk::number($works));

                return 'objected';
            });
            if ($what !== null) {
                $counts[$what]++;
            }
        }

        return $counts;
    }
}
