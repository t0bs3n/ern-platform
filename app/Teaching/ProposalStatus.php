<?php

namespace App\Teaching;

use App\Models\LectureProposal;

/**
 * What "My lectures" says about the state of a proposal (R3-15, mockup `OUTMSG` and `DUE`). A presenter: it reads
 * and never writes. The texts of the outcomes are kept here so that the later tasks use the same words.
 */
final class ProposalStatus
{
    public const OUTCOME_LABELS = [
        'needs_changes' => 'Needs changes',
        'declined' => 'Declined',
        'deferred' => 'Deferred to next autumn',
        'withdrawn' => 'Withdrawn',
        'canceled' => 'Canceled',
    ];

    public const OUTCOME_MESSAGES = [
        'needs_changes' => 'The lecture team asks you to revise the proposal. See the feedback below, then send it again.',
        'declined' => 'The proposal was not selected for this autumn. Thank you for offering it. The feedback below says why.',
        'deferred' => 'The lecture team would like the lecture in the next autumn series. You do not need to propose it again.',
        'withdrawn' => 'You withdrew this proposal.',
        'canceled' => 'The lecture was canceled. The lecture team will be in touch about a new date.',
    ];

    public static function outcome(LectureProposal $proposal): ?string
    {
        $outcome = $proposal->outcome;

        return is_string($outcome) && isset(self::OUTCOME_LABELS[$outcome]) ? $outcome : null;
    }

    /** The outcome label, or the label of the step. */
    public static function label(LectureProposal $proposal): string
    {
        $outcome = self::outcome($proposal);

        return $outcome !== null
            ? self::OUTCOME_LABELS[$outcome]
            : (LectureProposal::STEPS[(int) $proposal->step] ?? LectureProposal::STEPS[0]);
    }

    /** The sentence after the label: the outcome's, or the step's with the series' dates when there are any. */
    public static function sentence(LectureProposal $proposal): string
    {
        $outcome = self::outcome($proposal);
        if ($outcome !== null) {
            return self::OUTCOME_MESSAGES[$outcome];
        }

        $series = $proposal->series;

        return match ((int) $proposal->step) {
            0 => $series?->call_closes_on !== null
                ? 'Proposals are collected until '.$series->call_closes_on->format('j F Y').'.'
                : 'Proposals are collected.',
            1 => self::selectionSentence($proposal),
            2 => filled($series?->dates_agreed_by)
                ? 'We agree a date with you by '.$series->dates_agreed_by.'.'
                : 'We agree a date with you.',
            3, 4 => 'Your slides are due two weeks before the lecture.',
            5 => 'The stream test is in the week before the lecture.',
            6 => 'Please check the recording and the transcript within two weeks.',
            default => 'Your unit is in the library. You can send updates at any time.',
        };
    }

    private static function selectionSentence(LectureProposal $proposal): string
    {
        $series = $proposal->series;
        $parts = [];
        if (filled($series?->selection_period)) {
            $parts[] = 'Selection is in '.$series->selection_period.'.';
        }
        if ($series?->answer_by !== null) {
            $parts[] = 'You get an answer by '.$series->answer_by->format('j F Y').'.';
        }

        return $parts === [] ? 'You get an answer by e-mail.' : implode(' ', $parts);
    }

    /** "Your date: Wednesday 8 September 2027, 16:00 (Oslo time)." from step 3 without an outcome, or null. */
    public static function dateLine(LectureProposal $proposal): ?string
    {
        if (self::outcome($proposal) !== null || (int) $proposal->step < 3) {
            return null;
        }
        $lecture = $proposal->seriesLecture;
        $series = $lecture?->series;
        if ($lecture === null || $series === null) {
            return null;
        }
        $public = $series->isPublished() && (int) $lecture->public_proposal_id === (int) $proposal->id;

        return 'Your date: '.$lecture->whenText().($public ? '.' : ', not public yet.');
    }

    /** Below "Scheduled" and without an outcome. */
    public static function canWithdraw(LectureProposal $proposal): bool
    {
        return self::outcome($proposal) === null && (int) $proposal->step <= 2;
    }

    public static function canRevise(LectureProposal $proposal): bool
    {
        return $proposal->outcome === 'needs_changes';
    }

    /** "Uploads open once your lecture is scheduled." only below "Scheduled" and without an outcome (as in the mockup). */
    public static function showsUploadsNote(LectureProposal $proposal): bool
    {
        return self::outcome($proposal) === null && (int) $proposal->step < 3;
    }
}
