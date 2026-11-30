<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\ReviewerPrompt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewerPrompt::class)]
final class ReviewerPromptChecksTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function instructionsOfEachLane(): iterable
    {
        yield 'code' => [ReviewerPrompt::INSTRUCTIONS];
        yield 'docs' => [ReviewerPrompt::TECHNICAL_WRITER_INSTRUCTIONS];
    }

    #[DataProvider('instructionsOfEachLane')]
    public function testTheReviewerIsToldNotToRunTheWholeCheckOrTestRunner(string $instructions): void
    {
        self::assertStringContainsString('Intakt runs the whole check on the head itself', $instructions);
        self::assertStringContainsString('never run the whole check or the whole test runner', $instructions);
    }

    #[DataProvider('instructionsOfEachLane')]
    public function testTheReviewerMayRunAProbeOrASingleTestFileToProveAFinding(string $instructions): void
    {
        self::assertStringContainsString('To prove a finding you may run a probe you wrote or a single test file', $instructions);
    }

    #[DataProvider('instructionsOfEachLane')]
    public function testTheReviewerIsToldToReadTheReportAndNotToPipeOrRepeatACheck(string $instructions): void
    {
        self::assertStringContainsString('When a check names a report file, read that file', $instructions);
        self::assertStringContainsString('never pipe a check through tail, head or grep', $instructions);
        self::assertStringContainsString('never run a check again only because of a commit', $instructions);
    }

    public function testTheCodeReviewersAnswerRulesStillCloseItsInstructions(): void
    {
        self::assertStringEndsWith('Answer "approve" only when you found nothing that must change.', ReviewerPrompt::INSTRUCTIONS);
    }
}
