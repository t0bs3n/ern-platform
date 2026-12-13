<?php

namespace Tests\Unit\Conference;

use App\Conference\ReviewStatus;
use App\Models\Submission;
use PHPUnit\Framework\TestCase;

/** R5-07: the review status is worked out from the reviews, never chosen. */
class ReviewStatusTest extends TestCase
{
    public function test_no_reviewer_is_received(): void
    {
        $this->assertSame(ReviewStatus::RECEIVED, ReviewStatus::of(0, 0));
    }

    public function test_an_open_review_is_in_review(): void
    {
        $this->assertSame(ReviewStatus::IN_REVIEW, ReviewStatus::of(1, 0));
        $this->assertSame(ReviewStatus::IN_REVIEW, ReviewStatus::of(2, 0));
    }

    public function test_one_done_one_open_is_in_review(): void
    {
        $this->assertSame(ReviewStatus::IN_REVIEW, ReviewStatus::of(1, 1));
    }

    public function test_all_done_is_reviews_complete(): void
    {
        $this->assertSame(ReviewStatus::COMPLETE, ReviewStatus::of(0, 1));
        $this->assertSame(ReviewStatus::COMPLETE, ReviewStatus::of(0, 2));
    }

    public function test_the_labels(): void
    {
        $this->assertSame(['Received', 'In review', 'Reviews complete'], array_values(ReviewStatus::LABELS));
    }

    public function test_reviewers_text(): void
    {
        $this->assertSame('None yet', ReviewStatus::reviewersText(0, 0));
        $this->assertSame('0 of 1 done', ReviewStatus::reviewersText(1, 0));
        $this->assertSame('1 of 2 done', ReviewStatus::reviewersText(1, 1));
        $this->assertSame('2 of 2 done', ReviewStatus::reviewersText(0, 2));
    }

    public function test_a_submission_without_the_counts_is_received(): void
    {
        $submission = new Submission;
        $this->assertSame(ReviewStatus::RECEIVED, ReviewStatus::forSubmission($submission));
        $submission->setAttribute('open_reviews_count', 1);
        $submission->setAttribute('done_reviews_count', 1);
        $this->assertSame(ReviewStatus::IN_REVIEW, ReviewStatus::forSubmission($submission));
        $this->assertSame('1 of 2 done', ReviewStatus::reviewersOf($submission));
    }
}
