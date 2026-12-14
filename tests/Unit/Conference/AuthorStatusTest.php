<?php

namespace Tests\Unit\Conference;

use App\Conference\AuthorStatus;
use App\Models\Submission;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** R5-05: the one place for the state of a submitted abstract that its author may see. It reads `status` and nothing else. */
class AuthorStatusTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function states(): array
    {
        return [
            'submitted' => [Submission::SUBMITTED, 'review', 'In review'],
            'revising' => [Submission::REVISING, 'revise', 'Revisions requested'],
            'revised' => [Submission::REVISED, 'revised', 'Revision received'],
            'accepted' => [Submission::ACCEPTED, 'accepted', 'Accepted'],
            'rejected' => [Submission::REJECTED, 'rejected', 'Not accepted'],
        ];
    }

    #[DataProvider('states')]
    public function test_author_status_maps_every_status(string $status, string $state, string $label): void
    {
        $submission = (new Submission)->forceFill(['status' => $status]);

        $this->assertSame($state, AuthorStatus::of($submission));
        $this->assertSame($label, AuthorStatus::label($state));
    }

    public function test_author_status_refuses_a_draft(): void
    {
        $this->expectException(InvalidArgumentException::class);

        AuthorStatus::of((new Submission)->forceFill(['status' => Submission::DRAFT]));
    }

    public function test_every_submitted_status_has_a_label(): void
    {
        $this->assertCount(count(Submission::STATUSES) - 1, AuthorStatus::LABELS);
    }
}
