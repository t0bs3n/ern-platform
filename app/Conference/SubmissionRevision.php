<?php

namespace App\Conference;

use App\Models\Submission;
use App\Models\SubmissionDecision;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one revision of an abstract by its author, through the private link (R5-12). Like SubmissionDraft it needs no token and no
 * user, so that the member's page (R5-16) uses the same code and the same lock.
 *
 * What it guarantees:
 * - Only a `revising` row whose due date has not passed is revised, once. The row is read again under a lock on the submission row
 *   (and on nothing else: no number is taken, so there is no deadlock with SubmissionDraft::submit, which locks the conference first).
 * - `before_revision` is written only while it is null, from the locked row and never from the posted text.
 * - The address, the name, the user, the conference, the token, the reference and the times of the submission are never changed.
 */
final class SubmissionRevision
{
    /**
     * The last day an author may revise: the later of the date stored on the sent round-1 decision (the date the author was told) and
     * the conference's date of today, so that nobody is refused before the date they were told and a later date helps everyone.
     * Null when neither exists (then nothing can be revised). A day, with no time.
     */
    public static function dueOn(Submission $submission): ?CarbonImmutable
    {
        $stored = SubmissionDecision::query()->where('submission_id', $submission->id)->where('round', 1)
            ->where('result', SubmissionDecision::REVISE)->whereNotNull('sent_at')->first(['id', 'revisions_due_on']);
        $days = array_filter([
            $stored?->revisions_due_on?->format('Y-m-d'),
            $submission->conference?->revisions_due_on?->format('Y-m-d'),
        ]);
        if ($days === []) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d', max($days))->startOfDay();
    }

    /** `revising`, and today in the conference's zone is on or before the due day. It does not depend on the submission switch or deadline. */
    public static function isOpen(Submission $submission): bool
    {
        if ($submission->status !== Submission::REVISING) {
            return false;
        }
        $due = self::dueOn($submission);

        return $due !== null && $due->format('Y-m-d') >= CarbonImmutable::now((string) $submission->conference->timezone)->format('Y-m-d');
    }

    /**
     * "Submit the revision": one transaction. The result is `revised`, `already` (a second click or tab: nothing was changed, the row is
     * the one stored), `closed` (the date passed or the row is not waiting for a revision: nothing was changed) or `gone` (deleted).
     *
     * @param  array<string, mixed>  $typed  checked in full, with the word limit; the name and address in it are the stored ones
     * @return array{result: string, submission: ?Submission}
     */
    public static function submit(Submission $submission, array $typed): array
    {
        return DB::transaction(function () use ($submission, $typed): array {
            $row = Submission::query()->whereKey($submission->id)->lockForUpdate()->first();
            if ($row === null) {
                return ['result' => 'gone', 'submission' => null];
            }
            if ($row->status === Submission::REVISED) {
                return ['result' => 'already', 'submission' => $row];
            }
            // Fresh data under the lock: the conference's date and the sent decision may have changed since the page was read.
            if ($row->before_revision !== null || ! self::isOpen($row)) {
                return ['result' => 'closed', 'submission' => $row];
            }

            $before = self::snapshot($row);
            SubmissionForm::writeText($row, $typed, false);
            // The stored name stays whatever was typed.
            $row->forceFill([
                'author_name' => $before['author_name'],
                'before_revision' => $before['data'],
                'revised_at' => now(),
                'status' => Submission::REVISED,
                'registration_promised' => true,
                'coauthors_agreed' => true,
            ])->save();

            return ['result' => 'revised', 'submission' => $row];
        });
    }

    /**
     * What was first submitted, as stored in `before_revision`: title, format, strand, affiliation, coauthors, sections (heading and
     * text), reference_list, keywords and unavailable_days. Every key is always there (null when empty), so that a missing key means
     * a snapshot from before these parts were kept. The name and address are not parts of the revision and are not kept.
     *
     * @return array{author_name: ?string, data: array<string, mixed>}
     */
    public static function snapshot(Submission $row): array
    {
        $sections = [];
        foreach ((array) $row->sections as $section) {
            if (is_array($section)) {
                $sections[] = ['heading' => (string) ($section['heading'] ?? ''), 'text' => (string) ($section['text'] ?? '')];
            }
        }

        return [
            'author_name' => $row->author_name,
            'data' => [
                'title' => $row->title,
                'format' => $row->format,
                'strand' => $row->strand,
                'affiliation' => $row->affiliation,
                'coauthors' => $row->coauthors,
                'sections' => $sections,
                'reference_list' => $row->reference_list,
                'keywords' => $row->keywords,
                'unavailable_days' => $row->unavailable_days === null ? null : array_values((array) $row->unavailable_days),
            ],
        ];
    }

    /**
     * The parts that differ from the first version, in the order of the form: "Title", "Format", "Strand", "University or
     * organization", "Co-authors", the six headings, "References", "Keywords", "Days on which the authors cannot present". Empty when
     * there is no first version or nothing changed. Parts that an older snapshot did not keep are not compared.
     *
     * @return list<string>
     */
    public static function changedParts(Submission $submission): array
    {
        $first = $submission->firstVersion();
        if ($first === null) {
            return [];
        }
        $same = fn (?string $a, ?string $b): bool => self::norm($a) === self::norm($b);
        $changed = [];
        $note = function (string $label, bool $equal) use (&$changed): void {
            if (! $equal) {
                $changed[] = $label;
            }
        };

        $note('Title', $same($first['title'], $submission->title));
        if ($first['extended']) {
            $note('Format', $same($first['format'], $submission->format));
            $note('Strand', $same($first['strand'], $submission->strand));
            $note('University or organization', $same($first['affiliation'], $submission->affiliation));
            $note('Co-authors', $same($first['coauthors'], $submission->coauthors));
        }
        $before = [];
        foreach ($first['sections'] as $row) {
            $before[$row['heading']] = $row['text'];
        }
        foreach (SubmissionWindow::HEADINGS as $heading) {
            $note($heading, $same($before[$heading] ?? '', $submission->sectionText($heading)));
        }
        $note('References', $same($first['reference_list'], $submission->reference_list));
        $note('Keywords', $same($first['keywords'], $submission->keywords));
        if ($first['extended']) {
            $days = fn ($list) => implode(',', collect((array) $list)->filter(fn ($d) => is_string($d))->sort()->values()->all());
            $note('Days on which the authors cannot present', $days($first['unavailable_days']) === $days($submission->unavailable_days));
        }

        return $changed;
    }

    /** Text compared without the edges and with one kind of line break, so that a browser's "\r\n" is no change. */
    private static function norm(?string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", (string) $text));
    }
}
