<?php

namespace App\Conference;

use App\Auth\Permissions;
use App\Models\Conference;
use App\Models\ConferenceAbstract;
use App\Models\ContentLog;
use App\Models\Submission;
use App\Models\SubmissionDecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Accepted submissions become abstract drafts (R5-14). The one place of the copy: which submissions wait, which fields go over and
 * the transaction. An allow list: only the fields in `attributes()` are copied. Never the e-mail address, the account, a review, a
 * decision, its feedback, the strand, the days or any date.
 *
 * Each submission becomes an abstract once only (`abstract_made_at`, decided by Tobi on 20 December 2026): if an admin deletes the
 * abstract later, the database empties `conference_abstract_id`, but the time stays and the button never makes it again.
 *
 * The transaction takes the row locks on the submissions first, in id order (like "Send all"), then reads everything again. The
 * abstracts are written through the model only. A person's own submission is never counted or copied for them.
 */
final class AbstractFromSubmission
{
    /**
     * The accepted submissions of the conference that have no abstract yet, as the person may make them.
     *
     * @return Builder<Submission>
     */
    public static function waiting(Conference $conference, User $person): Builder
    {
        return self::withoutDraft($conference)->whereNotIn('id', SubmissionConflicts::ownedBy($person)->select('id'));
    }

    /**
     * Accepted, and the author knows it: the decision was sent. Also the rule of the export (R5-15).
     *
     * @return Builder<Submission>
     */
    public static function acceptedAndSent(Conference $conference): Builder
    {
        return Submission::query()
            ->where('conference_id', $conference->id)
            ->where('status', Submission::ACCEPTED)
            ->whereHas('decisions', fn (Builder $decisions) => $decisions->where('result', SubmissionDecision::ACCEPT)->whereNotNull('sent_at'));
    }

    /** @return Builder<Submission> */
    private static function withoutDraft(Conference $conference): Builder
    {
        return self::acceptedAndSent($conference)->whereNull('conference_abstract_id')->whereNull('abstract_made_at');
    }

    /** The person's own ones that wait: somebody else makes their drafts, so the page says that they are missing (R1-97). */
    public static function ownWaiting(Conference $conference, User $person): int
    {
        return self::withoutDraft($conference)->whereIn('id', SubmissionConflicts::ownedBy($person)->select('id'))->count();
    }

    public static function count(Conference $conference, User $person): int
    {
        return self::waiting($conference, $person)->count();
    }

    /**
     * The fields of the abstract, or null when a value is missing or does not fit (a row written past the form: the form's limits
     * make every copy fit, so this is only a defence). Nothing is ever cut.
     *
     * @return array<string, mixed>|null
     */
    public static function attributes(Submission $row): ?array
    {
        $title = trim((string) $row->title);
        $name = trim((string) $row->author_name);
        $ref = trim((string) $row->reference);
        $format = (string) $row->format;
        if ($title === '' || $name === '' || $ref === '' || mb_strlen($ref) > 40 || ! array_key_exists($format, ConferenceAbstract::FORMATS)) {
            return null;
        }

        $byline = SubmissionForm::byline($name, (string) $row->affiliation, (string) $row->coauthors);
        $names = [$name];
        foreach (SubmissionForm::lines((string) $row->coauthors) as $line) {
            $names[] = trim(explode(',', $line, 2)[0]);
        }
        $authors = AbstractLists::names($names);

        $sections = [];
        foreach (is_array($row->sections) ? $row->sections : [] as $section) {
            if (is_array($section)) {
                $sections[] = ['heading' => (string) ($section['heading'] ?? ''), 'text' => (string) ($section['text'] ?? '')];
            }
        }
        $sections = AbstractLists::sections($sections);
        $keywords = AbstractLists::keywords((string) $row->keywords);
        $references = AbstractLists::references((string) $row->reference_list);

        if (mb_strlen($title) > ConferenceAbstract::TITLE_MAX || mb_strlen($byline) > ConferenceAbstract::BYLINE_MAX
            || $sections === [] || ! AbstractLists::sectionsFit($sections) || ! AbstractLists::namesFit($authors)
            || ! AbstractLists::keywordsFit($keywords) || ! AbstractLists::referencesFit($references)) {
            return null;
        }

        return [
            'ref' => $ref,
            'title' => $title,
            'byline' => $byline,
            'authors' => $authors,
            'sections' => $sections,
            'keywords' => $keywords,
            'references' => $references,
            'format' => $format,
        ];
    }

    /**
     * Makes the drafts, all in one transaction (a failure leaves nothing half done). Returns the counts.
     *
     * @return array{created: int, existing: int, unfit: int}
     *
     * @throws AbstractFromSubmissionRefused when the person has lost the role
     */
    public function createAll(Conference $conference, User $by): array
    {
        $result = ['created' => 0, 'existing' => 0, 'unfit' => 0];
        $ids = self::waiting($conference, $by)->orderBy('id')->pluck('id')->all();
        if ($ids === []) {
            return $result;
        }

        return DB::transaction(function () use ($conference, $by, $ids, $result): array {
            // The first query of the transaction: the lock on the submission rows, in id order.
            $locked = Submission::query()->where('conference_id', $conference->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();

            $person = User::query()->with('roles')->find($by->id);
            if ($person === null || ! $person->hasRole(...Permissions::GATES['manage-conference'])) {
                throw new AbstractFromSubmissionRefused;
            }

            $rows = $locked->filter(fn (Submission $row) => $row->status === Submission::ACCEPTED
                && $row->conference_abstract_id === null
                && $row->abstract_made_at === null
                && ! SubmissionConflicts::isOwn($person, $row)
                && $row->decisions()->where('result', SubmissionDecision::ACCEPT)->whereNotNull('sent_at')->exists())
                ->sort(fn (Submission $a, Submission $b) => strnatcmp((string) $a->reference, (string) $b->reference))->values();
            if ($rows->isEmpty()) {
                return $result;
            }

            // The database unique key ignores case and trailing spaces: compare the same way, in code, on both sides.
            $existing = ConferenceAbstract::query()->where('conference_id', $conference->id)->whereNotNull('ref')->pluck('ref')
                ->map(fn ($ref) => mb_strtolower(trim((string) $ref)))->all();
            $next = (int) ConferenceAbstract::query()->where('conference_id', $conference->id)->max('position') + 1;

            foreach ($rows as $row) {
                if (in_array(mb_strtolower(trim((string) $row->reference)), $existing, true)) {
                    $result['existing']++;

                    continue;
                }
                $attributes = self::attributes($row);
                if ($attributes === null) {
                    $result['unfit']++;

                    continue;
                }

                $abstract = new ConferenceAbstract;
                $abstract->conference()->associate($conference);
                $abstract->fill($attributes);
                $abstract->forceFill(['status' => ConferenceAbstract::DRAFT, 'position' => $next++]);
                $abstract->save();
                ContentLog::write(ContentLog::KIND_ABSTRACT, ContentLog::CREATED, $person->id, $abstract->id);

                $row->forceFill(['conference_abstract_id' => $abstract->id, 'abstract_made_at' => now()])->save();
                ContentLog::write(ContentLog::KIND_SUBMISSION, ContentLog::COPIED, $person->id, $row->id);
                $result['created']++;
            }

            return $result;
        });
    }
}
